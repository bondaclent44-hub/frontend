<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$authUser = require_auth_role(['Staff', 'Administrator']);
$pdo = db();
$staffId = (int) $authUser['user_id'];

$activeTab = trim((string) ($_GET['tab'] ?? 'queue'));
if (!in_array($activeTab, ['queue', 'batches', 'assist', 'help'], true)) {
    $activeTab = 'queue';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        set_flash('error', 'Your session expired. Please try again.');
        redirect_to(app_url('staff.php', ['tab' => $activeTab]));
    }

    $action = (string) ($_POST['staff_action'] ?? '');
    $now = date('Y-m-d H:i:s');

    if ($action === 'recompute_rf') {
        $activeRows = $pdo->query("SELECT * FROM assistance_request WHERE status NOT IN ('Delivered', 'Cancelled')")->fetchAll();
        $recomputed = 0;
        $updMl = $pdo->prepare("
            UPDATE ml_prediction_anomaly
            SET priority_class = ?, confidence_score = ?, contributing_factors = ?
            WHERE request_id = ? AND review_status != 'Reviewed'
        ");
        foreach ($activeRows as $ar) {
            $features = RandomForestPriority::extractFeaturesFromDb($pdo, $ar);
            $pred = RandomForestPriority::predict($features);
            $updMl->execute([$pred['priority_class'], $pred['confidence_score'], $pred['contributing_factors'], (int) $ar['request_id']]);
            $recomputed++;
        }
        $log = $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details, created_at) VALUES (?, ?, ?, NULL, ?, ?)');
        $log->execute([$staffId, 'Recompute RF', 'Queue', "Recomputed live Random Forest priorities for {$recomputed} active requests.", $now]);
        set_flash('success', "Refreshed live Random Forest priorities for {$recomputed} active request(s).");
    } elseif ($action === 'update_status') {
        $reqId = (int) ($_POST['request_id'] ?? 0);
        $newStatus = (string) ($_POST['new_status'] ?? '');
        $cancelReason = trim((string) ($_POST['cancellation_reason'] ?? ''));
        $allowed = ['Pending', 'Assigned', 'In Retrieval', 'En Route to Customer', 'Delivered', 'Cancelled'];

        if ($reqId > 0 && in_array($newStatus, $allowed, true)) {
            if ($newStatus === 'Cancelled' && $cancelReason === '') {
                set_flash('error', 'Please enter a reason when cancelling a request.');
            } else {
                $prevStmt = $pdo->prepare('SELECT status FROM assistance_request WHERE request_id = ?');
                $prevStmt->execute([$reqId]);
                $prevStatus = (string) $prevStmt->fetchColumn();

                $stIdStmt = $pdo->prepare('SELECT id FROM request_statuses WHERE LOWER(label) = LOWER(?) LIMIT 1');
                $stIdStmt->execute([$newStatus]);
                $newStatusId = $stIdStmt->fetchColumn() ?: null;

                $deliveredAt = $newStatus === 'Delivered' ? $now : null;
                $stmt = $pdo->prepare("
                    UPDATE assistance_request
                    SET status = ?,
                        status_id = COALESCE(?, status_id),
                        assigned_staff_id = COALESCE(assigned_staff_id, ?),
                        cancellation_reason = CASE WHEN ? = 'Cancelled' THEN ? ELSE cancellation_reason END,
                        delivered_at = COALESCE(?, delivered_at),
                        updated_at = ?
                    WHERE request_id = ?
                ");
                $stmt->execute([$newStatus, $newStatusId, $staffId, $newStatus, $cancelReason !== '' ? $cancelReason : null, $deliveredAt, $now, $reqId]);

                // Restore stock if transitioning into Cancelled
                if ($newStatus === 'Cancelled' && $prevStatus !== 'Cancelled') {
                    $riRows = $pdo->prepare('SELECT product_id, quantity FROM request_item WHERE request_id = ?');
                    $riRows->execute([$reqId]);
                    $restoreStmt = $pdo->prepare("
                        UPDATE product_location
                        SET stock_quantity = stock_quantity + ?,
                            availability_status = CASE
                                WHEN (stock_quantity + ?) <= 0 THEN 'Out of Stock'
                                WHEN (stock_quantity + ?) <= low_stock_threshold THEN 'Low Stock'
                                ELSE 'Available'
                            END
                        WHERE product_id = ?
                    ");
                    foreach ($riRows->fetchAll() as $ri) {
                        $q = (int) $ri['quantity'];
                        $restoreStmt->execute([$q, $q, $q, (int) $ri['product_id']]);
                    }
                }

                $log = $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details, created_at) VALUES (?, ?, ?, ?, ?, ?)');
                $log->execute([$staffId, 'Update Status', 'Request', $reqId, "{$authUser['full_name']} changed status to {$newStatus}" . ($cancelReason !== '' ? " (Reason: {$cancelReason})" : ''), $now]);

                set_flash('success', "Request #{$reqId} updated to {$newStatus}.");
            }
        }
    } elseif ($action === 'override_priority') {
        $reqId = (int) ($_POST['request_id'] ?? 0);
        $newPriority = (string) ($_POST['priority_class'] ?? '');
        if ($reqId > 0 && in_array($newPriority, ['High', 'Normal', 'Low'], true)) {
            $stmt = db_driver() === 'sqlite'
                ? $pdo->prepare("UPDATE ml_prediction_anomaly SET priority_class = ?, reviewed_by = ?, review_status = 'Reviewed', contributing_factors = COALESCE(contributing_factors, '') || ' | Staff override by ' || ? WHERE request_id = ?")
                : $pdo->prepare("UPDATE ml_prediction_anomaly SET priority_class = ?, reviewed_by = ?, review_status = 'Reviewed', contributing_factors = CONCAT(COALESCE(contributing_factors, ''), ' | Staff override by ', ?) WHERE request_id = ?");
            $stmt->execute([$newPriority, $staffId, $authUser['full_name'], $reqId]);

            $log = $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details, created_at) VALUES (?, ?, ?, ?, ?, ?)');
            $log->execute([$staffId, 'Override Priority', 'Request', $reqId, "{$authUser['full_name']} overrode priority to {$newPriority}.", $now]);

            set_flash('success', "Priority updated to {$newPriority}.");
        }
    } elseif ($action === 'create_batch') {
        $reqIds = array_map('intval', explode(',', (string) ($_POST['request_ids'] ?? '')));
        try {
            $batchId = BatchingEngine::createBatch($pdo, $reqIds, $staffId);
            set_flash('success', "Created Retrieval Batch #{$batchId} for " . count($reqIds) . ' requests.');
        } catch (Throwable $e) {
            set_flash('error', $e->getMessage());
        }
    } elseif ($action === 'complete_batch') {
        $batchId = (int) ($_POST['batch_id'] ?? 0);
        if ($batchId > 0) {
            $pdo->prepare("UPDATE retrieval_batch SET batch_status = 'Completed', completed_at = ? WHERE batch_id = ?")->execute([$now, $batchId]);
            $log = $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details, created_at) VALUES (?, ?, ?, ?, ?, ?)');
            $log->execute([$staffId, 'Complete Batch', 'Batch', $batchId, "{$authUser['full_name']} completed Retrieval Batch #{$batchId}.", $now]);
            set_flash('success', "Retrieval Batch #{$batchId} marked Completed.");
        }
    } elseif ($action === 'staff_assisted_submit') {
        $productId = (int) ($_POST['product_id'] ?? 0);
        $qty = max(1, min(10, (int) ($_POST['quantity'] ?? 1)));
        $servicePointId = (int) ($_POST['service_point_id'] ?? 1);
        $customerName = trim((string) ($_POST['customer_name'] ?? ''));
        $customerNote = trim((string) ($_POST['customer_note'] ?? 'Staff-assisted request'));

        if ($productId > 0) {
            $prevBasket = $_SESSION['sa_basket'] ?? [];
            $_SESSION['sa_basket'] = [$productId => $qty];
            $res = repo_submit_request(
                'staff-' . $staffId . '-' . bin2hex(random_bytes(3)),
                $servicePointId,
                'staff-tok-' . bin2hex(random_bytes(6)),
                $customerName !== '' ? $customerName : 'Walk-in Assisted Customer',
                $customerNote,
                $staffId
            );
            $_SESSION['sa_basket'] = $prevBasket;
            if (!empty($res['ok'])) {
                set_flash('success', "Staff-assisted request {$res['request_code']} submitted.");
                $activeTab = 'queue';
            } else {
                set_flash('error', (string) ($res['message'] ?? 'Could not submit assisted request.'));
            }
        }
    }

    redirect_to(app_url('staff.php', ['tab' => $activeTab]));
}

$rawActive = $pdo->query("
    SELECT * FROM assistance_request
    WHERE status NOT IN ('Delivered', 'Cancelled')
    ORDER BY submitted_at ASC
")->fetchAll();
$activeRequests = store_hydrate_requests_batch($rawActive);

$prioOrder = ['High' => 0, 'Needs Review' => 1, 'Normal' => 2, 'Low' => 3];
usort($activeRequests, static function (array $a, array $b) use ($prioOrder): int {
    $pa = $prioOrder[$a['priority_class']] ?? 2;
    $pb = $prioOrder[$b['priority_class']] ?? 2;
    return ($pa <=> $pb) ?: strcmp((string) $a['created_at'], (string) $b['created_at']);
});

// Full Queue Filters
$qSearch   = trim((string) ($_GET['q'] ?? ''));
$qPrio     = trim((string) ($_GET['priority'] ?? 'all'));
$qStatus   = trim((string) ($_GET['status'] ?? 'all'));
$qFloor    = trim((string) ($_GET['floor'] ?? 'all'));
$qHandover = trim((string) ($_GET['handover'] ?? 'all'));

$filteredRequests = array_values(array_filter($activeRequests, static function (array $r) use ($qSearch, $qPrio, $qStatus, $qFloor, $qHandover): bool {
    if ($qPrio !== 'all' && $r['priority_class'] !== $qPrio) return false;
    if ($qStatus !== 'all' && $r['status'] !== $qStatus) return false;
    if ($qHandover !== 'all' && $r['service_point_name'] !== $qHandover) return false;
    if ($qFloor !== 'all') {
        $matchFloor = false;
        foreach ($r['items'] as $it) {
            if (str_contains((string) ($it['floor_label'] ?? ''), $qFloor)) {
                $matchFloor = true;
                break;
            }
        }
        if (!$matchFloor) return false;
    }
    if ($qSearch !== '') {
        $hay = strtolower($r['request_code'] . ' ' . ($r['customer_name'] ?? '') . ' ' . $r['service_point_name'] . ' ' . implode(' ', array_column($r['items'], 'product_name_snapshot')));
        if (!str_contains($hay, strtolower($qSearch))) return false;
    }
    return true;
}));

$batchSuggestions = BatchingEngine::suggestBatches($pdo);
$activeBatches = $pdo->query("
    SELECT rb.*, ua.full_name AS staff_name
    FROM retrieval_batch rb
    LEFT JOIN user_account ua ON ua.user_id = rb.assigned_staff_id
    WHERE rb.batch_status != 'Completed'
    ORDER BY rb.created_at DESC
")->fetchAll();

$products = repo_query_products(['availability' => 'in_stock'], 50, 0)['items'];
$servicePoints = repo_get_service_points();
$helpCalls = repo_get_recent_help_calls('staff', 10);

$nextStepMap = [
    'Pending'              => ['label' => 'Assign to Me',       'next' => 'Assigned'],
    'Assigned'             => ['label' => 'Start Retrieval',    'next' => 'In Retrieval'],
    'In Retrieval'         => ['label' => 'En Route to Client', 'next' => 'En Route to Customer'],
    'En Route to Customer' => ['label' => 'Mark Delivered',     'next' => 'Delivered'],
];

$pageTitle = 'Staff Portal';
include __DIR__ . '/includes/components/head.php';
include __DIR__ . '/includes/components/topbar.php';
?>
<main class="sa-page-wrap sa-page-wrap--wide" role="main">
    <?php include __DIR__ . '/includes/components/alerts.php'; ?>

    <div class="sa-admin-layout">
        <!-- Staff Sidebar -->
        <aside class="sa-sidebar" aria-label="Staff navigation">
            <div class="sa-sidebar__head">
                <p class="sa-eyebrow" style="margin:0;">STAFF PORTAL</p>
                <strong style="color:var(--sa-text-heading);"><?= e($authUser['full_name']) ?></strong>
                <span class="sa-muted-sm"><?= e($authUser['role']) ?></span>
            </div>

            <nav class="sa-sidebar__nav">
                <a href="<?= e(app_url('staff.php', ['tab' => 'queue'])) ?>" class="sa-sidebar__link<?= $activeTab === 'queue' ? ' is-active' : '' ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>
                    <span>Active Queue</span>
                    <span class="sa-badge"><?= count($activeRequests) ?></span>
                </a>
                <a href="<?= e(app_url('staff.php', ['tab' => 'batches'])) ?>" class="sa-sidebar__link<?= $activeTab === 'batches' ? ' is-active' : '' ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/></svg>
                    <span>Retrieval Batches</span>
                    <?php if (count($batchSuggestions) > 0): ?><span class="sa-badge"><?= count($batchSuggestions) ?></span><?php endif; ?>
                </a>
                <a href="<?= e(app_url('staff.php', ['tab' => 'assist'])) ?>" class="sa-sidebar__link<?= $activeTab === 'assist' ? ' is-active' : '' ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>
                    <span>Assisted Request</span>
                </a>
                <a href="<?= e(app_url('staff.php', ['tab' => 'help'])) ?>" class="sa-sidebar__link<?= $activeTab === 'help' ? ' is-active' : '' ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    <span>Help Calls</span>
                    <?php if (count($helpCalls) > 0): ?><span class="sa-badge"><?= count($helpCalls) ?></span><?php endif; ?>
                </a>
                <hr style="border:0;border-top:1px solid var(--sa-border);margin:0.4rem 0;">
                <form method="post" action="staff.php?tab=<?= e($activeTab) ?>" style="margin:0;">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="staff_action" value="recompute_rf">
                    <button type="submit" class="sa-sidebar__link" style="width:100%;border:0;background:transparent;cursor:pointer;text-align:left;">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
                        <span>Refresh RF Priorities</span>
                    </button>
                </form>
                <a href="<?= e(app_url('logout.php')) ?>" class="sa-sidebar__link">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                    <span>Sign out</span>
                </a>
            </nav>
        </aside>

        <!-- Main Content -->
        <div class="sa-admin-main">
            <?php if ($activeTab === 'queue'): ?>
                <div class="sa-portal-header" style="margin-bottom:1rem;">
                    <div>
                        <h1 class="sa-title" style="margin:0;">Active Assistance Queue (<?= count($filteredRequests) ?>)</h1>
                        <p class="sa-subtitle">Ordered by Random Forest priority and waiting time. Click the primary green button to advance each step.</p>
                    </div>
                </div>

                <!-- Full Queue Filter Bar -->
                <section class="sa-card" style="margin-bottom:1.25rem;" aria-label="Queue filters">
                    <form method="get" action="staff.php" class="sa-filter-bar">
                        <input type="hidden" name="tab" value="queue">
                        <div class="sa-field">
                            <label class="sa-label" for="sq">Search</label>
                            <input id="sq" name="q" type="text" class="sa-input sa-input--sm" placeholder="Code, name, item..." value="<?= e($qSearch) ?>">
                        </div>
                        <div class="sa-field">
                            <label class="sa-label" for="sp">Priority</label>
                            <select id="sp" name="priority" class="sa-select sa-select--sm">
                                <option value="all">All Priorities</option>
                                <option value="High" <?= $qPrio === 'High' ? 'selected' : '' ?>>High</option>
                                <option value="Normal" <?= $qPrio === 'Normal' ? 'selected' : '' ?>>Normal</option>
                                <option value="Low" <?= $qPrio === 'Low' ? 'selected' : '' ?>>Low</option>
                            </select>
                        </div>
                        <div class="sa-field">
                            <label class="sa-label" for="ss">Status</label>
                            <select id="ss" name="status" class="sa-select sa-select--sm">
                                <option value="all">All Active</option>
                                <?php foreach (['Pending', 'Assigned', 'In Retrieval', 'En Route to Customer'] as $stOpt): ?>
                                    <option value="<?= e($stOpt) ?>" <?= $qStatus === $stOpt ? 'selected' : '' ?>><?= e($stOpt) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="sa-field">
                            <label class="sa-label" for="sf">Floor</label>
                            <select id="sf" name="floor" class="sa-select sa-select--sm">
                                <option value="all">All Floors</option>
                                <option value="Floor 1" <?= $qFloor === 'Floor 1' ? 'selected' : '' ?>>Floor 1</option>
                                <option value="Floor 2" <?= $qFloor === 'Floor 2' ? 'selected' : '' ?>>Floor 2</option>
                                <option value="Floor 3" <?= $qFloor === 'Floor 3' ? 'selected' : '' ?>>Floor 3</option>
                            </select>
                        </div>
                        <div class="sa-field">
                            <label class="sa-label" for="sh">Handover Point</label>
                            <select id="sh" name="handover" class="sa-select sa-select--sm">
                                <option value="all">All Points</option>
                                <?php foreach ($servicePoints as $sp): ?>
                                    <option value="<?= e($sp['name']) ?>" <?= $qHandover === $sp['name'] ? 'selected' : '' ?>><?= e($sp['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="sa-filter-bar__actions">
                            <button type="submit" class="sa-btn sa-btn--green sa-btn--sm">Filter</button>
                            <a href="<?= e(app_url('staff.php', ['tab' => 'queue'])) ?>" class="sa-btn sa-btn--outline sa-btn--sm">Reset</a>
                        </div>
                    </form>
                </section>

                <!-- Queue List -->
                <section class="sa-queue-list" aria-label="Active retrieval requests">
                    <?php if (empty($filteredRequests)): ?>
                        <div class="sa-empty-state">
                            <h2 class="sa-empty-state__title">No matching active requests</h2>
                            <p class="sa-empty-state__desc">Try resetting your filters or check the Retrieval Batches tab.</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($filteredRequests as $req):
                            $waitMin = max(0, (int) floor((time() - strtotime((string) $req['created_at'])) / 60));
                            $prio = $req['priority_class'];
                            $prioClass = $prio === 'High' ? 'sa-prio--high' : ($prio === 'Low' ? 'sa-prio--low' : 'sa-prio--normal');
                            $nextAction = $nextStepMap[$req['status']] ?? null;
                            $ttsSummary = "Request {$req['request_code']}, {$prio} priority, waiting {$waitMin} minutes, deliver to {$req['service_point_name']}.";
                        ?>
                            <article class="sa-card sa-queue-card">
                                <div class="sa-queue-card__top">
                                    <div style="display:flex;align-items:center;flex-wrap:wrap;gap:0.4rem;">
                                        <span class="sa-code-pill"><?= e($req['request_code']) ?></span>
                                        <span class="sa-prio-pill <?= $prioClass ?>"><?= e($prio) ?> (<?= number_format($req['confidence_score'] * 100, 0) ?>%)</span>
                                        <span class="sa-badge"><?= e($req['status_label']) ?></span>
                                        <?php if ($req['batch_id']): ?>
                                            <span class="sa-badge sa-badge--info">Batch #<?= (int) $req['batch_id'] ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="sa-inline-form">
                                        <span class="sa-muted-sm">Wait: <strong><?= $waitMin ?> min</strong> &bull; Meet at: <strong><?= e($req['service_point_name']) ?></strong></span>
                                        <button type="button" class="sa-btn sa-btn--outline sa-btn--sm" data-tts-toggle data-tts-text="<?= e($ttsSummary) ?>">&#128266; Listen</button>
                                    </div>
                                </div>

                                <?php if (!empty($req['contributing_factors'])): ?>
                                    <p class="sa-rf-factors"><strong>Why <?= e($prio) ?>:</strong> <?= e($req['contributing_factors']) ?></p>
                                <?php endif; ?>

                                <?php if ($req['customer_name'] || $req['customer_note']): ?>
                                    <p class="sa-muted-sm" style="margin:0.35rem 0;">
                                        <strong>Customer:</strong> <?= e((string) ($req['customer_name'] ?? 'Guest')) ?>
                                        <?= $req['customer_note'] ? ' — ' . e($req['customer_note']) : '' ?>
                                    </p>
                                <?php endif; ?>

                                <div style="display:grid;gap:0.45rem;margin:0.7rem 0;">
                                    <?php foreach ($req['items'] as $it): ?>
                                        <div style="padding:0.55rem 0.75rem;background:var(--sa-surface-soft);border:1px solid var(--sa-border);border-radius:8px;display:flex;justify-content:space-between;flex-wrap:wrap;gap:0.5rem;">
                                            <strong><?= (int) $it['quantity'] ?>&times; <?= e($it['product_name_snapshot']) ?></strong>
                                            <span class="sa-muted-sm">
                                                <strong><?= e($it['floor_label']) ?></strong> &middot; <?= e($it['section']) ?> &middot; <?= e($it['aisle']) ?> &middot; <?= e($it['shelf_height']) ?> &middot; Bin <code><?= e($it['bin_location']) ?></code>
                                            </span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>

                                <div class="sa-queue-card__controls" style="justify-content:space-between;">
                                    <div class="sa-inline-form">
                                        <?php if ($nextAction !== null): ?>
                                            <form method="post" action="staff.php?tab=queue" class="sa-inline-form">
                                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                                <input type="hidden" name="staff_action" value="update_status">
                                                <input type="hidden" name="request_id" value="<?= (int) $req['request_id'] ?>">
                                                <input type="hidden" name="new_status" value="<?= e($nextAction['next']) ?>">
                                                <button type="submit" class="sa-btn sa-btn--green sa-btn--sm"><?= e($nextAction['label']) ?> &rarr;</button>
                                            </form>
                                        <?php endif; ?>

                                        <form method="post" action="staff.php?tab=queue" class="sa-inline-form">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="staff_action" value="override_priority">
                                            <input type="hidden" name="request_id" value="<?= (int) $req['request_id'] ?>">
                                            <select name="priority_class" class="sa-select sa-select--sm" aria-label="Override priority">
                                                <?php foreach (['High', 'Normal', 'Low'] as $pOpt): ?>
                                                    <option value="<?= e($pOpt) ?>" <?= $prio === $pOpt ? 'selected' : '' ?>><?= e($pOpt) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="sa-btn sa-btn--outline sa-btn--sm">Override</button>
                                        </form>
                                    </div>

                                    <form method="post" action="staff.php?tab=queue" class="sa-inline-form">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="staff_action" value="update_status">
                                        <input type="hidden" name="request_id" value="<?= (int) $req['request_id'] ?>">
                                        <input type="hidden" name="new_status" value="Cancelled">
                                        <input type="text" name="cancellation_reason" class="sa-input sa-input--sm" placeholder="Cancel reason..." required style="width:150px;">
                                        <button type="submit" class="sa-btn sa-btn--danger sa-btn--sm">Cancel</button>
                                    </form>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </section>

            <?php elseif ($activeTab === 'batches'): ?>
                <h1 class="sa-title" style="margin:0 0 0.35rem;">Retrieval Batches</h1>
                <p class="sa-subtitle" style="margin-bottom:1.25rem;">Rule-based suggestions group unbatched requests on the same floor and handover point into one trip.</p>

                <section class="sa-card sa-batch-panel">
                    <h2 class="sa-section-title">Suggested Retrieval Batches (<?= count($batchSuggestions) ?>)</h2>
                    <?php if (empty($batchSuggestions)): ?>
                        <p class="sa-muted-sm">No compatible multi-request batches available right now.</p>
                    <?php else: ?>
                        <div class="sa-batch-grid">
                            <?php foreach ($batchSuggestions as $bs): ?>
                                <div class="sa-batch-card">
                                    <div>
                                        <strong>Floor <?= (int) $bs['floor_number'] ?> &rarr; <?= e($bs['handover_location']) ?></strong>
                                        <div class="sa-muted-sm">Sections: <?= e($bs['section_summary']) ?> &bull; <?= count($bs['request_ids']) ?> requests (<?= (int) $bs['total_items'] ?> items)</div>
                                        <div class="sa-muted-sm">Codes: <strong><?= e(implode(', ', $bs['request_codes'])) ?></strong></div>
                                    </div>
                                    <form method="post" action="staff.php?tab=batches">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="staff_action" value="create_batch">
                                        <input type="hidden" name="request_ids" value="<?= e(implode(',', $bs['request_ids'])) ?>">
                                        <button type="submit" class="sa-btn sa-btn--green sa-btn--sm">Create Batch</button>
                                    </form>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>

                <section class="sa-card">
                    <h2 class="sa-section-title">Active Retrieval Batches (<?= count($activeBatches) ?>)</h2>
                    <?php if (empty($activeBatches)): ?>
                        <p class="sa-muted-sm">No active batches in progress.</p>
                    <?php else: ?>
                        <div class="sa-batch-grid">
                            <?php foreach ($activeBatches as $ab): ?>
                                <div class="sa-batch-card">
                                    <div>
                                        <strong>Batch #<?= (int) $ab['batch_id'] ?> &middot; Floor <?= (int) $ab['floor_number'] ?></strong>
                                        <span class="sa-badge sa-badge--info"><?= e($ab['batch_status']) ?></span>
                                        <div class="sa-muted-sm"><?= e((string) $ab['section_summary']) ?> &rarr; <?= e((string) $ab['handover_location']) ?> (<?= (int) $ab['total_requests'] ?> requests, Staff: <?= e((string) ($ab['staff_name'] ?? 'Unassigned')) ?>)</div>
                                    </div>
                                    <form method="post" action="staff.php?tab=batches">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="staff_action" value="complete_batch">
                                        <input type="hidden" name="batch_id" value="<?= (int) $ab['batch_id'] ?>">
                                        <button type="submit" class="sa-btn sa-btn--outline sa-btn--sm">Complete Batch</button>
                                    </form>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>

            <?php elseif ($activeTab === 'assist'): ?>
                <h1 class="sa-title" style="margin:0 0 0.35rem;">Submit Staff-Assisted Request</h1>
                <p class="sa-subtitle" style="margin-bottom:1.25rem;">Use this form when helping a customer who prefers human assistance or cannot use the kiosk independently.</p>
                <section class="sa-card" style="max-width:640px;">
                    <form method="post" action="staff.php?tab=assist" style="display:grid;gap:0.85rem;">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="staff_action" value="staff_assisted_submit">
                        <div class="sa-field">
                            <label class="sa-label" for="sa-assist-prod">Product</label>
                            <select id="sa-assist-prod" name="product_id" class="sa-select" required>
                                <?php foreach ($products as $prod): ?>
                                    <option value="<?= (int) $prod['id'] ?>"><?= e($prod['name']) ?> (<?= e($prod['floor_label']) ?> - <?= (int) $prod['stock_quantity'] ?> left)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div style="display:grid;grid-template-columns:1fr 2fr;gap:0.75rem;">
                            <div class="sa-field">
                                <label class="sa-label" for="sa-assist-qty">Quantity</label>
                                <input id="sa-assist-qty" name="quantity" type="number" min="1" max="10" value="1" class="sa-input">
                            </div>
                            <div class="sa-field">
                                <label class="sa-label" for="sa-assist-sp">Handover Point</label>
                                <select id="sa-assist-sp" name="service_point_id" class="sa-select">
                                    <?php foreach ($servicePoints as $sp): ?>
                                        <option value="<?= (int) $sp['id'] ?>"><?= e($sp['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="sa-field">
                            <label class="sa-label" for="sa-assist-name">Customer Name / Description</label>
                            <input id="sa-assist-name" name="customer_name" type="text" class="sa-input" placeholder="e.g., Senior in blue shirt at Service Desk">
                        </div>
                        <button type="submit" class="sa-btn sa-btn--yellow">Submit Assisted Request</button>
                    </form>
                </section>

            <?php elseif ($activeTab === 'help'): ?>
                <h1 class="sa-title" style="margin:0 0 0.35rem;">Customer Help Calls</h1>
                <p class="sa-subtitle" style="margin-bottom:1.25rem;">Recent in-person assistance calls logged from the kiosk Help page.</p>
                <section class="sa-card">
                    <?php if (empty($helpCalls)): ?>
                        <p class="sa-muted-sm">No recent help calls.</p>
                    <?php else: ?>
                        <div style="display:grid;gap:0.75rem;">
                            <?php foreach ($helpCalls as $hc): ?>
                                <div class="sa-batch-card">
                                    <div>
                                        <strong><?= e($hc['help_code']) ?></strong> &middot; <?= e($hc['service_point_name']) ?>
                                        <div class="sa-muted-sm"><?= e($hc['topic']) ?><?= $hc['customer_note'] ? ' — ' . e($hc['customer_note']) : '' ?></div>
                                    </div>
                                    <span class="sa-badge"><?= e($hc['created_at']) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
        </div>
    </div>
</main>
<?php include __DIR__ . '/includes/components/footer_scripts.php'; ?>
