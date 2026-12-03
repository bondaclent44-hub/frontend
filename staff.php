<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$authUser = require_auth_role(['Staff', 'Administrator']);
$pdo = db();
$staffId = (int) $authUser['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        set_flash('error', 'Your session expired. Please try again.');
        redirect_to(app_url('staff.php'));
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
        set_flash('success', "Recomputed live Random Forest priorities for {$recomputed} active request(s).");
    } elseif ($action === 'update_status') {
        $reqId = (int) ($_POST['request_id'] ?? 0);
        $newStatus = (string) ($_POST['new_status'] ?? '');
        $cancelReason = trim((string) ($_POST['cancellation_reason'] ?? ''));
        $allowed = ['Pending', 'Assigned', 'In Retrieval', 'En Route to Customer', 'Delivered', 'Cancelled'];

        if ($reqId > 0 && in_array($newStatus, $allowed, true)) {
            if ($newStatus === 'Cancelled' && $cancelReason === '') {
                set_flash('error', 'Please enter a reason when cancelling a request.');
            } else {
                $deliveredAt = $newStatus === 'Delivered' ? $now : null;
                $stmt = $pdo->prepare("
                    UPDATE assistance_request
                    SET status = ?,
                        assigned_staff_id = COALESCE(assigned_staff_id, ?),
                        cancellation_reason = CASE WHEN ? = 'Cancelled' THEN ? ELSE cancellation_reason END,
                        delivered_at = COALESCE(?, delivered_at),
                        updated_at = ?
                    WHERE request_id = ?
                ");
                $stmt->execute([$newStatus, $staffId, $newStatus, $cancelReason !== '' ? $cancelReason : null, $deliveredAt, $now, $reqId]);

                $log = $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details, created_at) VALUES (?, ?, ?, ?, ?, ?)');
                $log->execute([$staffId, 'Update Status', 'Request', $reqId, "{$authUser['full_name']} changed status to {$newStatus}" . ($cancelReason !== '' ? " (Reason: {$cancelReason})" : ''), $now]);

                set_flash('success', "Request #{$reqId} updated to {$newStatus}.");
            }
        }
    } elseif ($action === 'override_priority') {
        $reqId = (int) ($_POST['request_id'] ?? 0);
        $newPriority = (string) ($_POST['priority_class'] ?? '');
        if ($reqId > 0 && in_array($newPriority, ['High', 'Normal', 'Low'], true)) {
            $stmt = $pdo->prepare("
                UPDATE ml_prediction_anomaly
                SET priority_class = ?,
                    reviewed_by = ?,
                    review_status = 'Reviewed',
                    contributing_factors = CONCAT(COALESCE(contributing_factors, ''), ' | Staff override by ', ?)
                WHERE request_id = ?
            ");
            if (db_driver() === 'sqlite') {
                $stmt = $pdo->prepare("
                    UPDATE ml_prediction_anomaly
                    SET priority_class = ?,
                        reviewed_by = ?,
                        review_status = 'Reviewed',
                        contributing_factors = COALESCE(contributing_factors, '') || ' | Staff override by ' || ?
                    WHERE request_id = ?
                ");
            }
            $stmt->execute([$newPriority, $staffId, $authUser['full_name'], $reqId]);

            $log = $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details, created_at) VALUES (?, ?, ?, ?, ?, ?)');
            $log->execute([$staffId, 'Override Priority', 'Request', $reqId, "{$authUser['full_name']} overrode priority to {$newPriority}.", $now]);

            set_flash('success', "Priority updated to {$newPriority} (override logged).");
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
            } else {
                set_flash('error', (string) ($res['message'] ?? 'Could not submit assisted request.'));
            }
        }
    }

    redirect_to(app_url('staff.php'));
}

// Fetch active queue sorted by priority rank & wait time
$rawActive = $pdo->query("
    SELECT * FROM assistance_request
    WHERE status NOT IN ('Delivered', 'Cancelled')
    ORDER BY submitted_at ASC
")->fetchAll();
$activeRequests = array_map('store_hydrate_request_row', $rawActive);

$prioOrder = ['High' => 0, 'Needs Review' => 1, 'Normal' => 2, 'Low' => 3];
usort($activeRequests, static function (array $a, array $b) use ($prioOrder): int {
    $pa = $prioOrder[$a['priority_class']] ?? 2;
    $pb = $prioOrder[$b['priority_class']] ?? 2;
    return ($pa <=> $pb) ?: strcmp((string) $a['created_at'], (string) $b['created_at']);
});

// Full Queue Filters
$qSearch = trim((string) ($_GET['q'] ?? ''));
$qPrio   = trim((string) ($_GET['priority'] ?? 'all'));
$qStatus = trim((string) ($_GET['status'] ?? 'all'));
$qFloor  = trim((string) ($_GET['floor'] ?? 'all'));

$filteredRequests = array_values(array_filter($activeRequests, static function (array $r) use ($qSearch, $qPrio, $qStatus, $qFloor): bool {
    if ($qPrio !== 'all' && $r['priority_class'] !== $qPrio) {
        return false;
    }
    if ($qStatus !== 'all' && $r['status'] !== $qStatus) {
        return false;
    }
    if ($qFloor !== 'all') {
        $matchFloor = false;
        foreach ($r['items'] as $it) {
            if (str_contains((string) ($it['floor_label'] ?? ''), $qFloor)) {
                $matchFloor = true;
                break;
            }
        }
        if (!$matchFloor) {
            return false;
        }
    }
    if ($qSearch !== '') {
        $hay = strtolower($r['request_code'] . ' ' . ($r['customer_name'] ?? '') . ' ' . $r['service_point_name'] . ' ' . implode(' ', array_column($r['items'], 'product_name_snapshot')));
        if (!str_contains($hay, strtolower($qSearch))) {
            return false;
        }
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
$helpCalls = repo_get_recent_help_calls('staff', 5);

$pageTitle = 'Staff Dashboard';
include __DIR__ . '/includes/components/head.php';
include __DIR__ . '/includes/components/topbar.php';
?>
<main class="sa-page-wrap" role="main">
    <?php include __DIR__ . '/includes/components/alerts.php'; ?>

    <div class="sa-portal-header">
        <div>
            <p class="sa-eyebrow">STAFF RETRIEVAL DASHBOARD</p>
            <h1 class="sa-title">Active Assistance Queue (<?= count($activeRequests) ?>)</h1>
            <p class="sa-subtitle">Signed in as <strong><?= e($authUser['full_name']) ?></strong> (<?= e($authUser['role']) ?>). Priority recommendations are advisory; you may override any item.</p>
        </div>
        <div class="sa-portal-actions">
            <form method="post" action="staff.php" style="margin:0;">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="staff_action" value="recompute_rf">
                <button type="submit" class="sa-btn sa-btn--yellow sa-btn--sm">&#9881; Refresh RF Priorities</button>
            </form>
            <?php if ($authUser['role'] === 'Administrator'): ?>
                <a href="<?= e(app_url('admin.php')) ?>" class="sa-btn sa-btn--outline sa-btn--sm">Admin &amp; Reports</a>
            <?php endif; ?>
            <a href="<?= e(app_url('logout.php')) ?>" class="sa-btn sa-btn--outline sa-btn--sm">Sign out</a>
        </div>
    </div>

    <section class="sa-card" style="margin-bottom:1.25rem;" aria-label="Queue filters">
        <form method="get" action="staff.php" class="sa-filter-bar">
            <div class="sa-field">
                <label class="sa-label" for="sq">Search</label>
                <input id="sq" name="q" type="text" class="sa-input sa-input--sm" placeholder="Code, customer, item..." value="<?= e($qSearch) ?>">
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
            <div class="sa-filter-bar__actions">
                <button type="submit" class="sa-btn sa-btn--green sa-btn--sm">Filter Queue</button>
                <a href="<?= e(app_url('staff.php')) ?>" class="sa-btn sa-btn--outline sa-btn--sm">Reset</a>
            </div>
        </form>
    </section>

    <?php if (!empty($batchSuggestions)): ?>
        <section class="sa-card sa-batch-panel" aria-label="Rule-based batching suggestions">
            <h2 class="sa-section-title">Suggested Retrieval Batches (Rule-Based)</h2>
            <p class="sa-muted-sm">Group compatible requests on the same floor and handover point into one trip.</p>
            <div class="sa-batch-grid">
                <?php foreach ($batchSuggestions as $bs): ?>
                    <div class="sa-batch-card">
                        <div>
                            <strong>Floor <?= (int) $bs['floor_number'] ?> &rarr; <?= e($bs['handover_location']) ?></strong>
                            <div class="sa-muted-sm">
                                Sections: <?= e($bs['section_summary']) ?> &bull; <?= count($bs['request_ids']) ?> requests (<?= (int) $bs['total_items'] ?> items)
                            </div>
                            <div class="sa-muted-sm">Codes: <strong><?= e(implode(', ', $bs['request_codes'])) ?></strong></div>
                        </div>
                        <form method="post" action="staff.php">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="staff_action" value="create_batch">
                            <input type="hidden" name="request_ids" value="<?= e(implode(',', $bs['request_ids'])) ?>">
                            <button type="submit" class="sa-btn sa-btn--green sa-btn--sm">Create Batch</button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if (!empty($activeBatches)): ?>
        <section class="sa-card" style="margin-bottom:1.25rem;">
            <h2 class="sa-section-title">Active Retrieval Batches</h2>
            <div class="sa-batch-grid">
                <?php foreach ($activeBatches as $ab): ?>
                    <div class="sa-batch-card">
                        <div>
                            <strong>Batch #<?= (int) $ab['batch_id'] ?> &middot; Floor <?= (int) $ab['floor_number'] ?></strong>
                            <span class="sa-badge sa-badge--info"><?= e($ab['batch_status']) ?></span>
                            <div class="sa-muted-sm">
                                <?= e((string) $ab['section_summary']) ?> &rarr; <?= e((string) $ab['handover_location']) ?> (<?= (int) $ab['total_requests'] ?> requests, Staff: <?= e((string) ($ab['staff_name'] ?? 'Unassigned')) ?>)
                            </div>
                        </div>
                        <form method="post" action="staff.php">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="staff_action" value="complete_batch">
                            <input type="hidden" name="batch_id" value="<?= (int) $ab['batch_id'] ?>">
                            <button type="submit" class="sa-btn sa-btn--outline sa-btn--sm">Complete Batch</button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <section class="sa-queue-list" aria-label="Active retrieval requests">
        <?php if (empty($filteredRequests)): ?>
            <div class="sa-empty-state">
                <h2 class="sa-empty-state__title">No matching active requests</h2>
                <p class="sa-empty-state__desc">Try clearing the queue filters or check back when new requests arrive.</p>
            </div>
        <?php else: ?>
            <?php foreach ($filteredRequests as $req):
                $waitMin = max(0, (int) floor((time() - strtotime((string) $req['created_at'])) / 60));
                $prio = $req['priority_class'];
                $prioClass = $prio === 'High' ? 'sa-prio--high' : ($prio === 'Low' ? 'sa-prio--low' : 'sa-prio--normal');
                $ttsSummary = "Request {$req['request_code']}, {$prio} priority, waiting {$waitMin} minutes, handover at {$req['service_point_name']}.";
            ?>
                <article class="sa-card sa-queue-card">
                    <div class="sa-queue-card__top">
                        <div>
                            <span class="sa-code-pill"><?= e($req['request_code']) ?></span>
                            <span class="sa-prio-pill <?= $prioClass ?>">
                                <?= e($prio) ?> Priority (<?= number_format($req['confidence_score'] * 100, 0) ?>%)
                            </span>
                            <span class="sa-badge"><?= e($req['status_label']) ?></span>
                            <?php if ($req['batch_id']): ?>
                                <span class="sa-badge sa-badge--info">Batch #<?= (int) $req['batch_id'] ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="sa-inline-form">
                            <span class="sa-muted-sm">
                                Waiting: <strong><?= $waitMin ?> min</strong> &bull; Handover: <strong><?= e($req['service_point_name']) ?></strong>
                            </span>
                            <button type="button" class="sa-btn sa-btn--outline sa-btn--sm" data-tts-toggle data-tts-text="<?= e($ttsSummary) ?>">&#128266; Listen</button>
                        </div>
                    </div>

                    <?php if (!empty($req['contributing_factors'])): ?>
                        <p class="sa-rf-factors">
                            <strong>RF Factors:</strong> <?= e($req['contributing_factors']) ?>
                        </p>
                    <?php endif; ?>

                    <?php if ($req['customer_name'] || $req['customer_note']): ?>
                        <p class="sa-muted-sm" style="margin:0.35rem 0;">
                            <strong>Customer:</strong> <?= e((string) ($req['customer_name'] ?? 'Guest')) ?>
                            <?php if ($req['customer_note']): ?> &mdash; <?= e($req['customer_note']) ?><?php endif; ?>
                        </p>
                    <?php endif; ?>

                    <ul class="sa-item-loc-list">
                        <?php foreach ($req['items'] as $it): ?>
                            <li>
                                <strong><?= (int) $it['quantity'] ?>&times; <?= e($it['product_name_snapshot']) ?></strong>
                                <span class="sa-muted-sm">
                                    [<?= e($it['floor_label']) ?> &middot; <?= e($it['section']) ?> &middot; <?= e($it['aisle']) ?> &middot; <?= e($it['shelf_height']) ?> &middot; Bin <?= e($it['bin_location']) ?>]
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>

                    <div class="sa-queue-card__controls">
                        <form method="post" action="staff.php" class="sa-inline-form">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="staff_action" value="update_status">
                            <input type="hidden" name="request_id" value="<?= (int) $req['request_id'] ?>">
                            <label class="sa-sr-only" for="st-<?= (int) $req['request_id'] ?>">Status</label>
                            <select id="st-<?= (int) $req['request_id'] ?>" name="new_status" class="sa-select sa-select--sm">
                                <?php foreach (['Pending', 'Assigned', 'In Retrieval', 'En Route to Customer', 'Delivered'] as $opt): ?>
                                    <option value="<?= e($opt) ?>" <?= $req['status'] === $opt ? 'selected' : '' ?>><?= e($opt) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="sa-btn sa-btn--green sa-btn--sm">Update Status</button>
                        </form>

                        <form method="post" action="staff.php" class="sa-inline-form">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="staff_action" value="override_priority">
                            <input type="hidden" name="request_id" value="<?= (int) $req['request_id'] ?>">
                            <label class="sa-sr-only" for="pr-<?= (int) $req['request_id'] ?>">Override Priority</label>
                            <select id="pr-<?= (int) $req['request_id'] ?>" name="priority_class" class="sa-select sa-select--sm">
                                <?php foreach (['High', 'Normal', 'Low'] as $pOpt): ?>
                                    <option value="<?= e($pOpt) ?>" <?= $prio === $pOpt ? 'selected' : '' ?>><?= e($pOpt) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="sa-btn sa-btn--outline sa-btn--sm">Override Priority</button>
                        </form>

                        <form method="post" action="staff.php" class="sa-inline-form">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="staff_action" value="update_status">
                            <input type="hidden" name="request_id" value="<?= (int) $req['request_id'] ?>">
                            <input type="hidden" name="new_status" value="Cancelled">
                            <input type="text" name="cancellation_reason" class="sa-input sa-input--sm" placeholder="Cancel reason..." required>
                            <button type="submit" class="sa-btn sa-btn--danger sa-btn--sm">Cancel</button>
                        </form>
                    </div>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>

    <div class="sa-two-col" style="margin-top:1.5rem;">
        <section class="sa-card">
            <h2 class="sa-section-title">Submit Staff-Assisted Request</h2>
            <p class="sa-muted-sm">For customers who prefer human assistance or fall outside the self-service kiosk target group.</p>
            <form method="post" action="staff.php" style="display:grid;gap:0.75rem;">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="staff_action" value="staff_assisted_submit">
                <div class="sa-field">
                    <label class="sa-label" for="sa-assist-prod">Product</label>
                    <select id="sa-assist-prod" name="product_id" class="sa-select" required>
                        <?php foreach ($products as $prod): ?>
                            <option value="<?= (int) $prod['id'] ?>"><?= e($prod['name']) ?> (<?= e($prod['floor_label']) ?> - <?= e($prod['stock_quantity']) ?> left)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="display:grid;grid-template-columns:1fr 2fr;gap:0.75rem;">
                    <div class="sa-field">
                        <label class="sa-label" for="sa-assist-qty">Qty</label>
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
                    <input id="sa-assist-name" name="customer_name" type="text" class="sa-input" placeholder="e.g., Senior in blue shirt at Bench 1">
                </div>
                <button type="submit" class="sa-btn sa-btn--yellow">Submit Assisted Request</button>
            </form>
        </section>

        <section class="sa-card">
            <h2 class="sa-section-title">Recent Help Calls</h2>
            <?php if (empty($helpCalls)): ?>
                <p class="sa-muted-sm">No recent help calls.</p>
            <?php else: ?>
                <ul class="sa-item-loc-list">
                    <?php foreach ($helpCalls as $hc): ?>
                        <li>
                            <strong><?= e($hc['help_code']) ?></strong> &middot; <?= e($hc['service_point_name']) ?>
                            <div class="sa-muted-sm"><?= e($hc['topic']) ?><?= $hc['customer_note'] ? ' — ' . e($hc['customer_note']) : '' ?></div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>
</main>
<?php include __DIR__ . '/includes/components/footer_scripts.php'; ?>
