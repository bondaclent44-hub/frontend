<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$authUser = require_auth_role(['Administrator']);
$pdo = db();
$adminId = (int) $authUser['user_id'];

$dateFrom = trim((string) ($_GET['from'] ?? date('Y-m-d', strtotime('-7 days'))));
$dateTo   = trim((string) ($_GET['to'] ?? date('Y-m-d')));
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
        WHERE date(ar.submitted_at) BETWEEN ? AND ?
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
    redirect_to(app_url('admin.php', ['from' => $dateFrom, 'to' => $dateTo]));
}

// Operational Metrics
$kpiStmt = $pdo->prepare("
    SELECT COUNT(*) AS total_requests,
           SUM(CASE WHEN status = 'Delivered' THEN 1 ELSE 0 END) AS delivered_count,
           SUM(CASE WHEN status = 'Cancelled' THEN 1 ELSE 0 END) AS cancelled_count,
           SUM(CASE WHEN batch_id IS NOT NULL THEN 1 ELSE 0 END) AS batched_count,
           ROUND(AVG(CASE WHEN delivered_at IS NOT NULL THEN (julianday(delivered_at) - julianday(submitted_at)) * 1440.0 END), 1) AS avg_completion_min
    FROM assistance_request
    WHERE date(submitted_at) BETWEEN ? AND ?
");
$kpiStmt->execute([$dateFrom, $dateTo]);
$kpis = $kpiStmt->fetch() ?: [];

$floorStats = $pdo->prepare('
    SELECT pl.floor_label, COUNT(*) AS req_count
    FROM assistance_request ar
    JOIN product_location pl ON pl.product_id = ar.product_id
    WHERE date(ar.submitted_at) BETWEEN ? AND ?
    GROUP BY pl.floor_label
    ORDER BY pl.floor_number ASC
');
$floorStats->execute([$dateFrom, $dateTo]);
$byFloor = $floorStats->fetchAll();

$staffWorkload = $pdo->prepare("
    SELECT COALESCE(ua.full_name, 'Unassigned') AS staff_name, COUNT(*) AS handled
    FROM assistance_request ar
    LEFT JOIN user_account ua ON ua.user_id = ar.assigned_staff_id
    WHERE date(ar.submitted_at) BETWEEN ? AND ?
    GROUP BY ua.user_id
    ORDER BY handled DESC
");
$staffWorkload->execute([$dateFrom, $dateTo]);
$workload = $staffWorkload->fetchAll();

$mlEval = RandomForestPriority::evaluateAgainstBaseline();
$allProducts = $pdo->query('SELECT * FROM product_location ORDER BY product_id ASC')->fetchAll();
$auditLogs = $pdo->query('
    SELECT al.*, ua.full_name
    FROM audit_log al
    LEFT JOIN user_account ua ON ua.user_id = al.user_id
    ORDER BY al.log_id DESC
    LIMIT 15
')->fetchAll();

$pageTitle = 'Admin & Operational Reports';
include __DIR__ . '/includes/components/head.php';
include __DIR__ . '/includes/components/topbar.php';
?>
<main class="sa-page-wrap" role="main">
    <?php include __DIR__ . '/includes/components/alerts.php'; ?>

    <div class="sa-portal-header">
        <div>
            <p class="sa-eyebrow">ADMINISTRATOR PORTAL</p>
            <h1 class="sa-title">Operational Reports &amp; Governance</h1>
            <p class="sa-subtitle">Signed in as <strong><?= e($authUser['full_name']) ?></strong>.</p>
        </div>
        <div class="sa-portal-actions">
            <a href="<?= e(app_url('staff.php')) ?>" class="sa-btn sa-btn--outline sa-btn--sm">Staff Queue</a>
            <a href="<?= e(app_url('logout.php')) ?>" class="sa-btn sa-btn--outline sa-btn--sm">Sign out</a>
        </div>
    </div>

    <section class="sa-card" style="margin-bottom:1.25rem;">
        <form method="get" action="admin.php" class="sa-inline-form" style="justify-content:space-between;flex-wrap:wrap;">
            <div class="sa-inline-form">
                <label class="sa-label" for="from">From</label>
                <input id="from" name="from" type="date" class="sa-input sa-input--sm" value="<?= e($dateFrom) ?>">
                <label class="sa-label" for="to">To</label>
                <input id="to" name="to" type="date" class="sa-input sa-input--sm" value="<?= e($dateTo) ?>">
                <button type="submit" class="sa-btn sa-btn--green sa-btn--sm">Filter</button>
            </div>
            <a href="<?= e(app_url('admin.php', ['from' => $dateFrom, 'to' => $dateTo, 'export' => 'csv'])) ?>" class="sa-btn sa-btn--yellow sa-btn--sm">Export CSV Report</a>
        </form>

        <div class="sa-kpi-grid">
            <div class="sa-kpi-box">
                <span class="sa-kpi-label">Total Requests</span>
                <strong class="sa-kpi-value"><?= (int) ($kpis['total_requests'] ?? 0) ?></strong>
            </div>
            <div class="sa-kpi-box">
                <span class="sa-kpi-label">Delivered</span>
                <strong class="sa-kpi-value"><?= (int) ($kpis['delivered_count'] ?? 0) ?></strong>
            </div>
            <div class="sa-kpi-box">
                <span class="sa-kpi-label">Batched Requests</span>
                <strong class="sa-kpi-value"><?= (int) ($kpis['batched_count'] ?? 0) ?></strong>
            </div>
            <div class="sa-kpi-box">
                <span class="sa-kpi-label">Avg Completion</span>
                <strong class="sa-kpi-value"><?= $kpis['avg_completion_min'] !== null ? e((string) $kpis['avg_completion_min']) . ' min' : 'N/A' ?></strong>
            </div>
            <div class="sa-kpi-box">
                <span class="sa-kpi-label">Cancelled</span>
                <strong class="sa-kpi-value"><?= (int) ($kpis['cancelled_count'] ?? 0) ?></strong>
            </div>
        </div>
    </section>

    <div class="sa-two-col" style="margin-bottom:1.25rem;">
        <section class="sa-card">
            <h2 class="sa-section-title">Requests by Floor</h2>
            <ul class="sa-item-loc-list">
                <?php foreach ($byFloor as $bf): ?>
                    <li><strong><?= e($bf['floor_label']) ?>:</strong> <?= (int) $bf['req_count'] ?> request(s)</li>
                <?php endforeach; ?>
            </ul>
        </section>
        <section class="sa-card">
            <h2 class="sa-section-title">Staff Workload</h2>
            <ul class="sa-item-loc-list">
                <?php foreach ($workload as $wl): ?>
                    <li><strong><?= e($wl['staff_name']) ?>:</strong> <?= (int) $wl['handled'] ?> request(s)</li>
                <?php endforeach; ?>
            </ul>
        </section>
    </div>

    <section class="sa-card" style="margin-bottom:1.25rem;">
        <h2 class="sa-section-title">Random Forest Priority Model Evaluation (Held-Out Set, n=<?= (int) $mlEval['sample_count'] ?>)</h2>
        <p class="sa-muted-sm">Operational features only (personal attributes excluded). Compared against majority-class baseline (<?= e($mlEval['baseline_class']) ?>).</p>
        <div class="sa-kpi-grid">
            <div class="sa-kpi-box">
                <span class="sa-kpi-label">RF Accuracy</span>
                <strong class="sa-kpi-value"><?= number_format($mlEval['rf_accuracy'] * 100, 1) ?>%</strong>
            </div>
            <div class="sa-kpi-box">
                <span class="sa-kpi-label">Baseline Accuracy</span>
                <strong class="sa-kpi-value"><?= number_format($mlEval['baseline_accuracy'] * 100, 1) ?>%</strong>
            </div>
            <div class="sa-kpi-box">
                <span class="sa-kpi-label">Gain Over Baseline</span>
                <strong class="sa-kpi-value">+<?= number_format($mlEval['accuracy_gain'] * 100, 1) ?>%</strong>
            </div>
            <div class="sa-kpi-box">
                <span class="sa-kpi-label">Macro F1-Score</span>
                <strong class="sa-kpi-value"><?= number_format($mlEval['macro_f1'], 3) ?></strong>
            </div>
            <div class="sa-kpi-box">
                <span class="sa-kpi-label">High-as-Low Errors</span>
                <strong class="sa-kpi-value"><?= (int) $mlEval['high_as_low_errors'] ?></strong>
            </div>
        </div>
    </section>

    <section class="sa-card" style="margin-bottom:1.25rem;">
        <h2 class="sa-section-title">Catalog &amp; Location Manager</h2>
        <div style="overflow-x:auto;">
            <table class="sa-table">
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Stock</th>
                        <th>Floor</th>
                        <th>Aisle</th>
                        <th>Shelf</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (array_slice($allProducts, 0, 10) as $prod): ?>
                        <tr>
                            <form method="post" action="admin.php?from=<?= e($dateFrom) ?>&to=<?= e($dateTo) ?>">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="admin_action" value="update_product">
                                <input type="hidden" name="product_id" value="<?= (int) $prod['product_id'] ?>">
                                <td><strong><?= e($prod['product_name']) ?></strong><br><span class="sa-muted-sm"><?= e($prod['availability_status']) ?></span></td>
                                <td><input type="number" name="stock_quantity" min="0" value="<?= (int) $prod['stock_quantity'] ?>" class="sa-input sa-input--sm" style="width:70px;"></td>
                                <td><input type="number" name="floor_number" min="1" max="5" value="<?= (int) $prod['floor_number'] ?>" class="sa-input sa-input--sm" style="width:60px;"></td>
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
                <thead>
                    <tr><th>Time</th><th>Actor</th><th>Action</th><th>Details</th></tr>
                </thead>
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
