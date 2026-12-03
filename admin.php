<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$authUser = require_auth_role(['Administrator']);
$pdo = db();
$adminId = (int) $authUser['user_id'];
$driverName = db_driver() === 'mysql' ? 'MySQL (' . DB_HOST . ':' . DB_PORT . ')' : 'SQLite (Local File)';

$dateFrom = trim((string) ($_GET['from'] ?? date('Y-m-d', strtotime('-7 days'))));
$dateTo   = trim((string) ($_GET['to'] ?? date('Y-m-d')));
$fStatus  = trim((string) ($_GET['status'] ?? 'all'));
$fFloor   = trim((string) ($_GET['floor'] ?? 'all'));
$fPrio    = trim((string) ($_GET['priority'] ?? 'all'));
$fProdQ   = trim((string) ($_GET['pq'] ?? ''));

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $dateFrom = date('Y-m-d', strtotime('-7 days'));
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $dateTo = date('Y-m-d');
}

// CSV Export (Objective 6)
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $stmt = $pdo->prepare("
        SELECT ar.request_code, ar.status, ar.handover_location, ar.quantity,
               pl.product_name, pl.floor_label, pl.section,
               COALESCE(ml.priority_class, 'Normal') AS priority_class,
               COALESCE(ml.confidence_score, 0) AS confidence_score,
               ar.batch_id, ar.submitted_at, ar.delivered_at, ar.cancellation_reason
        FROM assistance_request ar
        JOIN product_location pl ON pl.product_id = ar.product_id
        LEFT JOIN ml_prediction_anomaly ml ON ml.request_id = ar.request_id
        WHERE DATE(ar.submitted_at) BETWEEN ? AND ?
        ORDER BY ar.submitted_at DESC
    ");
    $stmt->execute([$dateFrom, $dateTo]);
    $rows = $stmt->fetchAll();

    $repStmt = $pdo->prepare('INSERT INTO report (generated_by, report_type, date_from, date_to, export_format, report_data) VALUES (?, ?, ?, ?, ?, ?)');
    $repStmt->execute([$adminId, 'Operational Export', $dateFrom, $dateTo, 'CSV', json_encode(['row_count' => count($rows)])]);

    $log = $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details) VALUES (?, ?, ?, ?, ?)');
    $log->execute([$adminId, 'Export Report', 'Report', (int) $pdo->lastInsertId(), "Exported CSV operational report ({$dateFrom} to {$dateTo})."]);

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="smartassist-report-' . $dateFrom . '-to-' . $dateTo . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Request Code', 'Status', 'Handover Location', 'Quantity', 'Primary Product', 'Floor', 'Section', 'RF Priority', 'Confidence', 'Batch ID', 'Submitted At', 'Delivered At', 'Cancellation Reason']);
    foreach ($rows as $r) {
        fputcsv($out, array_values($r));
    }
    fclose($out);
    exit;
}

// Product Stock & Location Update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['admin_action'] ?? '') === 'update_product') {
    if (verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $pid = (int) ($_POST['product_id'] ?? 0);
        $stock = max(0, (int) ($_POST['stock_quantity'] ?? 0));
        $floorNum = max(1, min(5, (int) ($_POST['floor_number'] ?? 1)));
        $aisle = trim((string) ($_POST['aisle'] ?? ''));
        $shelf = trim((string) ($_POST['shelf_height'] ?? ''));

        if ($pid > 0) {
            $avail = $stock <= 0 ? 'Out of Stock' : ($stock <= 5 ? 'Low Stock' : 'Available');
            $upd = $pdo->prepare('
                UPDATE product_location
                SET stock_quantity = ?, availability_status = ?, floor_number = ?, floor_label = ?, aisle = ?, shelf_height = ?
                WHERE product_id = ?
            ');
            $upd->execute([$stock, $avail, $floorNum, 'Floor ' . $floorNum, $aisle, $shelf, $pid]);

            $log = $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details) VALUES (?, ?, ?, ?, ?)');
            $log->execute([$adminId, 'Update Product', 'Product', $pid, "Updated product #{$pid}: stock={$stock} ({$avail}), Floor {$floorNum}, {$aisle}, {$shelf}."]);
            set_flash('success', "Product #{$pid} updated.");
        }
    }
    redirect_to(app_url('admin.php', ['from' => $dateFrom, 'to' => $dateTo, 'status' => $fStatus, 'floor' => $fFloor, 'priority' => $fPrio]));
}

// Fetch filtered operational requests in PHP (works identically on MySQL & SQLite)
$reqStmt = $pdo->prepare("
    SELECT ar.*, pl.floor_number, pl.floor_label, pl.section, pl.product_name,
           ua.full_name AS assigned_staff_name,
           COALESCE(ml.priority_class, 'Normal') AS priority_class,
           COALESCE(ml.review_status, 'Not Required') AS review_status
    FROM assistance_request ar
    JOIN product_location pl ON pl.product_id = ar.product_id
    LEFT JOIN user_account ua ON ua.user_id = ar.assigned_staff_id
    LEFT JOIN ml_prediction_anomaly ml ON ml.request_id = ar.request_id
    WHERE DATE(ar.submitted_at) BETWEEN ? AND ?
    ORDER BY ar.submitted_at DESC
");
$reqStmt->execute([$dateFrom, $dateTo]);
$allPeriodRows = $reqStmt->fetchAll();

$filteredRows = array_values(array_filter($allPeriodRows, static function (array $r) use ($fStatus, $fFloor, $fPrio): bool {
    if ($fStatus !== 'all' && $r['status'] !== $fStatus) {
        return false;
    }
    if ($fFloor !== 'all' && (string) $r['floor_number'] !== $fFloor) {
        return false;
    }
    if ($fPrio !== 'all' && $r['priority_class'] !== $fPrio) {
        return false;
    }
    return true;
}));

// Compute informative KPIs & chart aggregations
$totalReq = count($filteredRows);
$deliveredCount = 0;
$activeCount = 0;
$cancelledCount = 0;
$batchedCount = 0;
$overrideCount = 0;
$completionMins = [];

$statusCounts = ['Pending' => 0, 'Assigned' => 0, 'In Retrieval' => 0, 'En Route to Customer' => 0, 'Delivered' => 0, 'Cancelled' => 0];
$floorCounts = ['Floor 1' => 0, 'Floor 2' => 0, 'Floor 3' => 0];
$prioCounts = ['High' => 0, 'Normal' => 0, 'Low' => 0];
$staffCounts = [];
$dailyCounts = [];

foreach ($filteredRows as $r) {
    $st = (string) $r['status'];
    $statusCounts[$st] = ($statusCounts[$st] ?? 0) + 1;

    if ($st === 'Delivered') {
        $deliveredCount++;
        if (!empty($r['delivered_at'])) {
            $mins = (strtotime((string) $r['delivered_at']) - strtotime((string) $r['submitted_at'])) / 60.0;
            if ($mins >= 0) {
                $completionMins[] = $mins;
            }
        }
    } elseif ($st === 'Cancelled') {
        $cancelledCount++;
    } else {
        $activeCount++;
    }

    if (!empty($r['batch_id'])) {
        $batchedCount++;
    }
    if (($r['review_status'] ?? '') === 'Reviewed') {
        $overrideCount++;
    }

    $fl = (string) $r['floor_label'];
    $floorCounts[$fl] = ($floorCounts[$fl] ?? 0) + 1;

    $pr = (string) $r['priority_class'];
    if (isset($prioCounts[$pr])) {
        $prioCounts[$pr]++;
    }

    $sname = (string) ($r['assigned_staff_name'] ?: 'Unassigned');
    $staffCounts[$sname] = ($staffCounts[$sname] ?? 0) + 1;

    $dayKey = substr((string) $r['submitted_at'], 0, 10);
    $dailyCounts[$dayKey] = ($dailyCounts[$dayKey] ?? 0) + 1;
}

ksort($dailyCounts);
arsort($staffCounts);

$avgCompMin = !empty($completionMins) ? round(array_sum($completionMins) / count($completionMins), 1) : null;
$batchRate = $totalReq > 0 ? round(($batchedCount / $totalReq) * 100, 1) : 0.0;
$overrideRate = $totalReq > 0 ? round(($overrideCount / $totalReq) * 100, 1) : 0.0;

$lowStockCount = (int) $pdo->query("SELECT COUNT(*) FROM product_location WHERE availability_status IN ('Low Stock', 'Out of Stock') AND is_active = 1")->fetchColumn();
$mlEval = RandomForestPriority::evaluateAgainstBaseline();

$allProducts = $pdo->query('SELECT * FROM product_location ORDER BY product_id ASC')->fetchAll();
if ($fProdQ !== '') {
    $qLower = strtolower($fProdQ);
    $allProducts = array_values(array_filter($allProducts, static function (array $p) use ($qLower): bool {
        return str_contains(strtolower($p['product_name'] . ' ' . $p['section'] . ' ' . $p['floor_label']), $qLower);
    }));
}

$auditLogs = $pdo->query('
    SELECT al.*, ua.full_name
    FROM audit_log al
    LEFT JOIN user_account ua ON ua.user_id = al.user_id
    ORDER BY al.log_id DESC
    LIMIT 12
')->fetchAll();

// Donut chart math for Priority Distribution
$prioTotal = max(1, array_sum($prioCounts));
$circ = 2 * M_PI * 42;
$highDash = ($prioCounts['High'] / $prioTotal) * $circ;
$normDash = ($prioCounts['Normal'] / $prioTotal) * $circ;
$lowDash  = ($prioCounts['Low'] / $prioTotal) * $circ;

$pageTitle = 'Admin Analytics & Reports';
include __DIR__ . '/includes/components/head.php';
include __DIR__ . '/includes/components/topbar.php';
?>
<main class="sa-page-wrap" role="main">
    <?php include __DIR__ . '/includes/components/alerts.php'; ?>

    <div class="sa-portal-header">
        <div>
            <p class="sa-eyebrow">ADMINISTRATOR ANALYTICS &amp; GOVERNANCE</p>
            <h1 class="sa-title">Operational Analytics Dashboard</h1>
            <p class="sa-subtitle">
                Signed in as <strong><?= e($authUser['full_name']) ?></strong> &bull; Database: <span class="sa-badge sa-badge--info"><?= e($driverName) ?></span>
            </p>
        </div>
        <div class="sa-portal-actions">
            <a href="<?= e(app_url('staff.php')) ?>" class="sa-btn sa-btn--outline sa-btn--sm">Staff Queue</a>
            <a href="<?= e(app_url('logout.php')) ?>" class="sa-btn sa-btn--outline sa-btn--sm">Sign out</a>
        </div>
    </div>

    <!-- Full Filter Bar -->
    <section class="sa-card" style="margin-bottom:1.25rem;" aria-label="Analytics filters">
        <form method="get" action="admin.php" class="sa-filter-bar">
            <div class="sa-field">
                <label class="sa-label" for="from">From Date</label>
                <input id="from" name="from" type="date" class="sa-input sa-input--sm" value="<?= e($dateFrom) ?>">
            </div>
            <div class="sa-field">
                <label class="sa-label" for="to">To Date</label>
                <input id="to" name="to" type="date" class="sa-input sa-input--sm" value="<?= e($dateTo) ?>">
            </div>
            <div class="sa-field">
                <label class="sa-label" for="f-status">Status</label>
                <select id="f-status" name="status" class="sa-select sa-select--sm">
                    <option value="all">All Statuses</option>
                    <?php foreach (array_keys($statusCounts) as $stOpt): ?>
                        <option value="<?= e($stOpt) ?>" <?= $fStatus === $stOpt ? 'selected' : '' ?>><?= e($stOpt) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="sa-field">
                <label class="sa-label" for="f-floor">Floor</label>
                <select id="f-floor" name="floor" class="sa-select sa-select--sm">
                    <option value="all">All Floors</option>
                    <option value="1" <?= $fFloor === '1' ? 'selected' : '' ?>>Floor 1</option>
                    <option value="2" <?= $fFloor === '2' ? 'selected' : '' ?>>Floor 2</option>
                    <option value="3" <?= $fFloor === '3' ? 'selected' : '' ?>>Floor 3</option>
                </select>
            </div>
            <div class="sa-field">
                <label class="sa-label" for="f-prio">RF Priority</label>
                <select id="f-prio" name="priority" class="sa-select sa-select--sm">
                    <option value="all">All Priorities</option>
                    <option value="High" <?= $fPrio === 'High' ? 'selected' : '' ?>>High</option>
                    <option value="Normal" <?= $fPrio === 'Normal' ? 'selected' : '' ?>>Normal</option>
                    <option value="Low" <?= $fPrio === 'Low' ? 'selected' : '' ?>>Low</option>
                </select>
            </div>
            <div class="sa-filter-bar__actions">
                <button type="submit" class="sa-btn sa-btn--green sa-btn--sm">Apply Filters</button>
                <a href="<?= e(app_url('admin.php')) ?>" class="sa-btn sa-btn--outline sa-btn--sm">Reset</a>
                <a href="<?= e(app_url('admin.php', ['from' => $dateFrom, 'to' => $dateTo, 'export' => 'csv'])) ?>" class="sa-btn sa-btn--yellow sa-btn--sm">Export CSV</a>
            </div>
        </form>

        <!-- Informative KPI Cards with Icons -->
        <div class="sa-kpi-grid">
            <div class="sa-kpi-box">
                <div class="sa-kpi-head">
                    <span class="sa-kpi-icon" aria-hidden="true">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/></svg>
                    </span>
                    <span class="sa-kpi-label">Filtered Requests</span>
                </div>
                <strong class="sa-kpi-value"><?= $totalReq ?></strong>
                <span class="sa-muted-sm"><?= $activeCount ?> active &bull; <?= $deliveredCount ?> delivered</span>
            </div>

            <div class="sa-kpi-box">
                <div class="sa-kpi-head">
                    <span class="sa-kpi-icon" aria-hidden="true">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15 14"/></svg>
                    </span>
                    <span class="sa-kpi-label">Avg Completion</span>
                </div>
                <strong class="sa-kpi-value"><?= $avgCompMin !== null ? e((string) $avgCompMin) . ' min' : '—' ?></strong>
                <span class="sa-muted-sm">From submit to handover</span>
            </div>

            <div class="sa-kpi-box">
                <div class="sa-kpi-head">
                    <span class="sa-kpi-icon" aria-hidden="true">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/></svg>
                    </span>
                    <span class="sa-kpi-label">Batch Adoption</span>
                </div>
                <strong class="sa-kpi-value"><?= $batchRate ?>%</strong>
                <span class="sa-muted-sm"><?= $batchedCount ?> of <?= $totalReq ?> batched</span>
            </div>

            <div class="sa-kpi-box">
                <div class="sa-kpi-head">
                    <span class="sa-kpi-icon" aria-hidden="true">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
                    </span>
                    <span class="sa-kpi-label">Staff Overrides</span>
                </div>
                <strong class="sa-kpi-value"><?= $overrideRate ?>%</strong>
                <span class="sa-muted-sm"><?= $overrideCount ?> manual priority edits</span>
            </div>

            <div class="sa-kpi-box">
                <div class="sa-kpi-head">
                    <span class="sa-kpi-icon" aria-hidden="true">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    </span>
                    <span class="sa-kpi-label">Stock Alerts</span>
                </div>
                <strong class="sa-kpi-value"><?= $lowStockCount ?></strong>
                <span class="sa-muted-sm">Low or out-of-stock SKUs</span>
            </div>
        </div>
    </section>

    <!-- Visual Analytics Graphs -->
    <div class="sa-charts-grid" style="margin-bottom:1.25rem;">
        <!-- Chart 1: Requests by Status -->
        <section class="sa-card">
            <h2 class="sa-section-title">Requests by Status</h2>
            <p class="sa-muted-sm" style="margin-bottom:0.85rem;">Live workflow distribution across stages</p>
            <div class="sa-bar-chart">
                <?php $maxSt = max(1, max($statusCounts));
                foreach ($statusCounts as $stLabel => $cnt):
                    $pct = round(($cnt / $maxSt) * 100);
                ?>
                    <div class="sa-bar-row">
                        <span class="sa-bar-label"><?= e($stLabel) ?></span>
                        <div class="sa-bar-track">
                            <div class="sa-bar-fill sa-bar-fill--primary" style="width:<?= $pct ?>%"></div>
                        </div>
                        <strong class="sa-bar-val"><?= $cnt ?></strong>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- Chart 2: RF Priority Distribution Donut -->
        <section class="sa-card">
            <h2 class="sa-section-title">Random Forest Priority Mix</h2>
            <p class="sa-muted-sm" style="margin-bottom:0.85rem;">Operational-only priority recommendations</p>
            <div class="sa-donut-wrap">
                <svg width="120" height="120" viewBox="0 0 120 120" role="img" aria-label="Priority distribution donut chart">
                    <circle cx="60" cy="60" r="42" fill="none" stroke="var(--sa-border)" stroke-width="18"/>
                    <circle cx="60" cy="60" r="42" fill="none" stroke="var(--sa-red)" stroke-width="18"
                            stroke-dasharray="<?= number_format($highDash, 2, '.', '') ?> <?= number_format($circ, 2, '.', '') ?>"
                            transform="rotate(-90 60 60)"/>
                    <circle cx="60" cy="60" r="42" fill="none" stroke="var(--sa-yellow)" stroke-width="18"
                            stroke-dasharray="<?= number_format($normDash, 2, '.', '') ?> <?= number_format($circ, 2, '.', '') ?>"
                            stroke-dashoffset="-<?= number_format($highDash, 2, '.', '') ?>"
                            transform="rotate(-90 60 60)"/>
                    <circle cx="60" cy="60" r="42" fill="none" stroke="var(--sa-green)" stroke-width="18"
                            stroke-dasharray="<?= number_format($lowDash, 2, '.', '') ?> <?= number_format($circ, 2, '.', '') ?>"
                            stroke-dashoffset="-<?= number_format($highDash + $normDash, 2, '.', '') ?>"
                            transform="rotate(-90 60 60)"/>
                    <text x="60" y="64" text-anchor="middle" font-size="16" font-weight="800" fill="var(--sa-text-heading)"><?= $totalReq ?></text>
                </svg>
                <div class="sa-donut-legend">
                    <div><span class="sa-dot sa-dot--high"></span> High: <strong><?= $prioCounts['High'] ?></strong></div>
                    <div><span class="sa-dot sa-dot--normal"></span> Normal: <strong><?= $prioCounts['Normal'] ?></strong></div>
                    <div><span class="sa-dot sa-dot--low"></span> Low: <strong><?= $prioCounts['Low'] ?></strong></div>
                </div>
            </div>
        </section>

        <!-- Chart 3: Requests by Floor -->
        <section class="sa-card">
            <h2 class="sa-section-title">Demand by Store Floor</h2>
            <p class="sa-muted-sm" style="margin-bottom:0.85rem;">Helps position retrieval staff on busy floors</p>
            <div class="sa-bar-chart">
                <?php $maxFl = max(1, max($floorCounts));
                foreach ($floorCounts as $flLabel => $cnt):
                    $pct = round(($cnt / $maxFl) * 100);
                ?>
                    <div class="sa-bar-row">
                        <span class="sa-bar-label"><?= e($flLabel) ?></span>
                        <div class="sa-bar-track">
                            <div class="sa-bar-fill sa-bar-fill--accent" style="width:<?= $pct ?>%"></div>
                        </div>
                        <strong class="sa-bar-val"><?= $cnt ?></strong>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- Chart 4: Daily Volume Trend -->
        <section class="sa-card">
            <h2 class="sa-section-title">Daily Request Volume</h2>
            <p class="sa-muted-sm" style="margin-bottom:0.85rem;">Requests submitted per day in selected range</p>
            <?php if (empty($dailyCounts)): ?>
                <p class="sa-muted-sm">No requests in selected date range.</p>
            <?php else: ?>
                <div class="sa-col-chart">
                    <?php $maxDay = max(1, max($dailyCounts));
                    foreach ($dailyCounts as $day => $cnt):
                        $hPct = max(10, round(($cnt / $maxDay) * 100));
                    ?>
                        <div class="sa-col-item">
                            <strong class="sa-col-val"><?= $cnt ?></strong>
                            <div class="sa-col-bar" style="height:<?= $hPct ?>%"></div>
                            <span class="sa-col-lbl"><?= e(substr($day, 5)) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>

    <!-- Staff Workload + ML Evaluation -->
    <div class="sa-two-col" style="margin-bottom:1.25rem;">
        <section class="sa-card">
            <h2 class="sa-section-title">Staff Workload Distribution</h2>
            <div class="sa-bar-chart" style="margin-top:0.75rem;">
                <?php $maxStaff = !empty($staffCounts) ? max(1, max($staffCounts)) : 1;
                foreach ($staffCounts as $sName => $cnt):
                    $pct = round(($cnt / $maxStaff) * 100);
                ?>
                    <div class="sa-bar-row">
                        <span class="sa-bar-label"><?= e($sName) ?></span>
                        <div class="sa-bar-track">
                            <div class="sa-bar-fill sa-bar-fill--primary" style="width:<?= $pct ?>%"></div>
                        </div>
                        <strong class="sa-bar-val"><?= $cnt ?></strong>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

        <section class="sa-card">
            <h2 class="sa-section-title">Random Forest Model Evaluation (n=<?= (int) $mlEval['sample_count'] ?>)</h2>
            <p class="sa-muted-sm">Operational features only &bull; Baseline (<?= e($mlEval['baseline_class']) ?>): <?= number_format($mlEval['baseline_accuracy'] * 100, 1) ?>%</p>
            <div class="sa-kpi-grid" style="margin-top:0.75rem;">
                <div class="sa-kpi-box">
                    <span class="sa-kpi-label">RF Accuracy</span>
                    <strong class="sa-kpi-value"><?= number_format($mlEval['rf_accuracy'] * 100, 1) ?>%</strong>
                </div>
                <div class="sa-kpi-box">
                    <span class="sa-kpi-label">Gain</span>
                    <strong class="sa-kpi-value">+<?= number_format($mlEval['accuracy_gain'] * 100, 1) ?>%</strong>
                </div>
                <div class="sa-kpi-box">
                    <span class="sa-kpi-label">Macro F1</span>
                    <strong class="sa-kpi-value"><?= number_format($mlEval['macro_f1'], 3) ?></strong>
                </div>
                <div class="sa-kpi-box">
                    <span class="sa-kpi-label">High-as-Low</span>
                    <strong class="sa-kpi-value"><?= (int) $mlEval['high_as_low_errors'] ?></strong>
                </div>
            </div>
            <div class="sa-bar-chart" style="margin-top:0.85rem;">
                <?php foreach ($mlEval['feature_importance'] as $feat => $imp): ?>
                    <div class="sa-bar-row">
                        <span class="sa-bar-label"><?= e($feat) ?></span>
                        <div class="sa-bar-track">
                            <div class="sa-bar-fill sa-bar-fill--accent" style="width:<?= round($imp * 100) ?>%"></div>
                        </div>
                        <strong class="sa-bar-val"><?= round($imp * 100) ?>%</strong>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    </div>

    <!-- Catalog & Location Manager with Search Filter -->
    <section class="sa-card" style="margin-bottom:1.25rem;">
        <div class="sa-portal-header" style="margin-bottom:0.75rem;">
            <div>
                <h2 class="sa-section-title">Catalog &amp; Location Manager</h2>
                <p class="sa-muted-sm">Showing <?= count($allProducts) ?> product(s). Edits sync directly to <?= e($driverName) ?> and log to Audit Log.</p>
            </div>
            <form method="get" action="admin.php" class="sa-inline-form">
                <input type="hidden" name="from" value="<?= e($dateFrom) ?>">
                <input type="hidden" name="to" value="<?= e($dateTo) ?>">
                <input type="text" name="pq" value="<?= e($fProdQ) ?>" class="sa-input sa-input--sm" placeholder="Filter products...">
                <button type="submit" class="sa-btn sa-btn--outline sa-btn--sm">Filter</button>
            </form>
        </div>
        <div style="overflow-x:auto;">
            <table class="sa-table">
                <thead>
                    <tr><th>Product</th><th>Stock</th><th>Floor</th><th>Aisle</th><th>Shelf</th><th>Action</th></tr>
                </thead>
                <tbody>
                    <?php foreach (array_slice($allProducts, 0, 10) as $prod): ?>
                        <tr>
                            <form method="post" action="admin.php?from=<?= e($dateFrom) ?>&to=<?= e($dateTo) ?>">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="admin_action" value="update_product">
                                <input type="hidden" name="product_id" value="<?= (int) $prod['product_id'] ?>">
                                <td><strong><?= e($prod['product_name']) ?></strong><br><span class="sa-badge"><?= e($prod['availability_status']) ?></span></td>
                                <td><input type="number" name="stock_quantity" min="0" value="<?= (int) $prod['stock_quantity'] ?>" class="sa-input sa-input--sm" style="width:72px;"></td>
                                <td><input type="number" name="floor_number" min="1" max="5" value="<?= (int) $prod['floor_number'] ?>" class="sa-input sa-input--sm" style="width:62px;"></td>
                                <td><input type="text" name="aisle" value="<?= e((string) $prod['aisle']) ?>" class="sa-input sa-input--sm" style="width:95px;"></td>
                                <td><input type="text" name="shelf_height" value="<?= e((string) $prod['shelf_height']) ?>" class="sa-input sa-input--sm" style="width:110px;"></td>
                                <td><button type="submit" class="sa-btn sa-btn--green sa-btn--sm">Save</button></td>
                            </form>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="sa-card">
        <h2 class="sa-section-title">Recent Audit Log (D6)</h2>
        <div style="overflow-x:auto;">
            <table class="sa-table">
                <thead><tr><th>Time</th><th>Actor</th><th>Action</th><th>Details</th></tr></thead>
                <tbody>
                    <?php foreach ($auditLogs as $al): ?>
                        <tr>
                            <td class="sa-muted-sm"><?= e($al['created_at']) ?></td>
                            <td><?= e((string) ($al['full_name'] ?? 'Kiosk Customer')) ?></td>
                            <td><strong><?= e($al['action']) ?></strong></td>
                            <td><?= e((string) $al['details']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>
<?php include __DIR__ . '/includes/components/footer_scripts.php'; ?>
