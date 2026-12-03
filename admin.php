<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$authUser = require_auth_role(['Administrator']);
$pdo = db();
$adminId = (int) $authUser['user_id'];
$driverName = db_driver() === 'mysql' ? 'MySQL (' . DB_HOST . ':' . DB_PORT . ')' : 'SQLite (Local File)';

$activeTab = trim((string) ($_GET['tab'] ?? 'analytics'));
if (!in_array($activeTab, ['analytics', 'model', 'catalog', 'staff', 'audit'], true)) {
    $activeTab = 'analytics';
}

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
    fputcsv($out, ['Request Code', 'Status', 'Handover Location', 'Quantity', 'Primary Product', 'Floor', 'Section', 'Priority', 'Confidence', 'Batch ID', 'Submitted At', 'Delivered At', 'Cancellation Reason']);
    foreach ($rows as $r) {
        fputcsv($out, array_values($r));
    }
    fclose($out);
    exit;
}

// Product & Staff Management POST Handlers
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_action'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        set_flash('error', 'Session expired. Please try again.');
        redirect_to(app_url('admin.php', ['tab' => $activeTab]));
    }

    $adminAction = (string) $_POST['admin_action'];

    if ($adminAction === 'update_product') {
        $pid = (int) ($_POST['product_id'] ?? 0);
        $stock = max(0, (int) ($_POST['stock_quantity'] ?? 0));
        $addStock = max(0, (int) ($_POST['add_stock'] ?? 0));
        $newStock = $stock + $addStock;
        $floorNum = max(1, min(5, (int) ($_POST['floor_number'] ?? 1)));
        $aisle = trim((string) ($_POST['aisle'] ?? ''));
        $shelf = trim((string) ($_POST['shelf_height'] ?? ''));

        if ($pid > 0) {
            $avail = $newStock <= 0 ? 'Out of Stock' : ($newStock <= 5 ? 'Low Stock' : 'Available');
            $upd = $pdo->prepare('
                UPDATE product_location
                SET stock_quantity = ?, availability_status = ?, floor_number = ?, floor_label = ?, aisle = ?, shelf_height = ?
                WHERE product_id = ?
            ');
            $upd->execute([$newStock, $avail, $floorNum, 'Floor ' . $floorNum, $aisle, $shelf, $pid]);

            $log = $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details) VALUES (?, ?, ?, ?, ?)');
            $log->execute([$adminId, 'Update Product', 'Product', $pid, "Updated product #{$pid}: stock={$newStock} ({$avail}), Floor {$floorNum}, {$aisle}, {$shelf}."]);
            set_flash('success', "Product #{$pid} saved (Stock: {$newStock}).");
        }
        redirect_to(app_url('admin.php', ['tab' => 'catalog', 'pq' => $fProdQ]));
    } elseif ($adminAction === 'add_product') {
        $sku = strtoupper(trim((string) ($_POST['sku'] ?? '')));
        $name = trim((string) ($_POST['product_name'] ?? ''));
        $catSlug = trim((string) ($_POST['category_slug'] ?? 'pantry'));
        $brand = trim((string) ($_POST['brand'] ?? ''));
        $price = max(1.0, (float) ($_POST['price'] ?? 0));
        $stock = max(0, (int) ($_POST['stock_quantity'] ?? 0));
        $floorNum = max(1, min(5, (int) ($_POST['floor_number'] ?? 1)));
        $section = trim((string) ($_POST['section'] ?? 'General'));
        $aisle = trim((string) ($_POST['aisle'] ?? 'Aisle 1'));
        $shelf = trim((string) ($_POST['shelf_height'] ?? 'Mid shelf'));
        $desc = trim((string) ($_POST['description'] ?? ''));

        if ($sku === '' || $name === '') {
            set_flash('error', 'SKU and Product Name are required.');
        } else {
            $catStmt = $pdo->prepare('SELECT id, name FROM categories WHERE slug = ? LIMIT 1');
            $catStmt->execute([$catSlug]);
            $catRow = $catStmt->fetch();
            $catId = $catRow ? (int) $catRow['id'] : null;
            $catName = $catRow ? (string) $catRow['name'] : 'General';
            $avail = $stock <= 0 ? 'Out of Stock' : ($stock <= 5 ? 'Low Stock' : 'Available');
            $bin = sprintf('F%d-%s-%02d', $floorNum, strtoupper(substr((string) preg_replace('/[^A-Za-z]/', '', $section), 0, 3) ?: 'GEN'), random_int(10, 99));

            try {
                $ins = $pdo->prepare('
                    INSERT INTO product_location (
                        sku, product_name, category, category_slug, category_id, brand, description, price,
                        stock_quantity, low_stock_threshold, availability_status,
                        floor_number, floor_label, section, aisle, shelf_height, bin_location, is_active
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 5, ?, ?, ?, ?, ?, ?, ?, 1)
                ');
                $ins->execute([$sku, $name, $catName, $catSlug, $catId, $brand !== '' ? $brand : null, $desc !== '' ? $desc : null, $price, $stock, $avail, $floorNum, 'Floor ' . $floorNum, $section, $aisle, $shelf, $bin]);
                $newPid = (int) $pdo->lastInsertId();

                $log = $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details) VALUES (?, ?, ?, ?, ?)');
                $log->execute([$adminId, 'Add Product', 'Product', $newPid, "Added product {$name} ({$sku}), Floor {$floorNum}, Stock {$stock}."]);
                set_flash('success', "Added product '{$name}' to Floor {$floorNum}.");
            } catch (Throwable $e) {
                set_flash('error', 'Could not add product (SKU may already exist).');
            }
        }
        redirect_to(app_url('admin.php', ['tab' => 'catalog']));
    } elseif ($adminAction === 'add_staff') {
        $uname = trim((string) ($_POST['username'] ?? ''));
        $fname = trim((string) ($_POST['full_name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $phone = trim((string) ($_POST['contact_number'] ?? ''));
        $role  = in_array($_POST['role'] ?? 'Staff', ['Staff', 'Administrator'], true) ? (string) $_POST['role'] : 'Staff';
        $pass  = (string) ($_POST['password'] ?? '');

        if ($uname === '' || $fname === '' || strlen($pass) < 6) {
            set_flash('error', 'Username, Full Name, and Password (min 6 chars) are required.');
        } else {
            try {
                $ins = $pdo->prepare('INSERT INTO user_account (username, password_hash, full_name, email, contact_number, role, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)');
                $ins->execute([$uname, password_hash($pass, PASSWORD_DEFAULT), $fname, $email !== '' ? $email : null, $phone !== '' ? $phone : null, $role]);
                $newUid = (int) $pdo->lastInsertId();

                $log = $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details) VALUES (?, ?, ?, ?, ?)');
                $log->execute([$adminId, 'Add Staff', 'User', $newUid, "Created {$role} account '{$uname}' ({$fname})."]);
                set_flash('success', "Created {$role} account for {$fname}.");
            } catch (Throwable $e) {
                set_flash('error', 'Could not create account (username or email may already exist).');
            }
        }
        redirect_to(app_url('admin.php', ['tab' => 'staff']));
    } elseif ($adminAction === 'toggle_staff') {
        $uid = (int) ($_POST['user_id'] ?? 0);
        if ($uid > 0 && $uid !== $adminId) {
            $pdo->prepare('UPDATE user_account SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END WHERE user_id = ?')->execute([$uid]);
            $log = $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details) VALUES (?, ?, ?, ?, ?)');
            $log->execute([$adminId, 'Toggle Staff Status', 'User', $uid, "Toggled active status for user #{$uid}."]);
            set_flash('success', "Updated account status for user #{$uid}.");
        }
        redirect_to(app_url('admin.php', ['tab' => 'staff']));
    }
}

// Data queries per tab
$lowStockCount = (int) $pdo->query("SELECT COUNT(*) FROM product_location WHERE availability_status IN ('Low Stock', 'Out of Stock') AND is_active = 1")->fetchColumn();

if ($activeTab === 'analytics') {
    $reqStmt = $pdo->prepare("
        SELECT ar.*, pl.floor_number, pl.floor_label, pl.section, pl.product_name,
               ua.full_name AS assigned_staff_name,
               COALESCE((
                   SELECT ml.priority_class FROM ml_prediction_anomaly ml
                   WHERE ml.request_id = ar.request_id ORDER BY ml.ml_record_id DESC LIMIT 1
               ), 'Normal') AS priority_class,
               COALESCE((
                   SELECT ml2.review_status FROM ml_prediction_anomaly ml2
                   WHERE ml2.request_id = ar.request_id ORDER BY ml2.ml_record_id DESC LIMIT 1
               ), 'Not Required') AS review_status
        FROM assistance_request ar
        JOIN product_location pl ON pl.product_id = ar.product_id
        LEFT JOIN user_account ua ON ua.user_id = ar.assigned_staff_id
        WHERE DATE(ar.submitted_at) BETWEEN ? AND ?
        ORDER BY ar.submitted_at DESC
    ");
    $reqStmt->execute([$dateFrom, $dateTo]);
    $allPeriodRows = $reqStmt->fetchAll();

    $trendStmt = $pdo->prepare("
        SELECT ri.product_name_snapshot AS product_name,
               pl.floor_label,
               SUM(ri.quantity) AS total_units,
               COUNT(DISTINCT ri.request_id) AS req_count
        FROM request_item ri
        JOIN assistance_request ar ON ar.request_id = ri.request_id
        LEFT JOIN product_location pl ON pl.product_id = ri.product_id
        WHERE DATE(ar.submitted_at) BETWEEN ? AND ?
          AND ar.status != 'Cancelled'
        GROUP BY ri.product_id, ri.product_name_snapshot, pl.floor_label
        ORDER BY total_units DESC, req_count DESC
        LIMIT 5
    ");
    $trendStmt->execute([$dateFrom, $dateTo]);
    $trendingProducts = $trendStmt->fetchAll();

    $filteredRows = array_values(array_filter($allPeriodRows, static function (array $r) use ($fStatus, $fFloor, $fPrio): bool {
        if ($fStatus !== 'all' && $r['status'] !== $fStatus) return false;
        if ($fFloor !== 'all' && (string) $r['floor_number'] !== $fFloor) return false;
        if ($fPrio !== 'all' && $r['priority_class'] !== $fPrio) return false;
        return true;
    }));

    $totalReq = count($filteredRows);
    $deliveredCount = 0;
    $activeCount = 0;
    $batchedCount = 0;
    $overrideCount = 0;
    $completionMins = [];

    $statusCounts = ['Pending' => 0, 'Assigned' => 0, 'In Retrieval' => 0, 'En Route to Customer' => 0, 'Delivered' => 0, 'Cancelled' => 0];
    $floorCounts  = ['Floor 1' => 0, 'Floor 2' => 0, 'Floor 3' => 0];
    $prioCounts   = ['High' => 0, 'Normal' => 0, 'Low' => 0];
    $floorPrioHeatmap = [
        'Floor 1' => ['High' => 0, 'Normal' => 0, 'Low' => 0],
        'Floor 2' => ['High' => 0, 'Normal' => 0, 'Low' => 0],
        'Floor 3' => ['High' => 0, 'Normal' => 0, 'Low' => 0],
    ];
    $hourBuckets = ['08-10' => 0, '10-12' => 0, '12-14' => 0, '14-16' => 0, '16-18' => 0, '18-22' => 0];
    $staffCounts = [];
    $dailyCounts = [];

    foreach ($filteredRows as $r) {
        $st = (string) $r['status'];
        $statusCounts[$st] = ($statusCounts[$st] ?? 0) + 1;

        if ($st === 'Delivered') {
            $deliveredCount++;
            if (!empty($r['delivered_at'])) {
                $mins = (strtotime((string) $r['delivered_at']) - strtotime((string) $r['submitted_at'])) / 60.0;
                if ($mins >= 0) $completionMins[] = $mins;
            }
        } elseif ($st !== 'Cancelled') {
            $activeCount++;
        }

        if (!empty($r['batch_id'])) $batchedCount++;
        if (($r['review_status'] ?? '') === 'Reviewed') $overrideCount++;

        $fl = (string) $r['floor_label'];
        $floorCounts[$fl] = ($floorCounts[$fl] ?? 0) + 1;

        $pr = (string) $r['priority_class'];
        if (isset($prioCounts[$pr])) {
            $prioCounts[$pr]++;
            if (isset($floorPrioHeatmap[$fl][$pr])) $floorPrioHeatmap[$fl][$pr]++;
        }

        $hr = (int) date('G', strtotime((string) $r['submitted_at']));
        if ($hr < 10) $hourBuckets['08-10']++;
        elseif ($hr < 12) $hourBuckets['10-12']++;
        elseif ($hr < 14) $hourBuckets['12-14']++;
        elseif ($hr < 16) $hourBuckets['14-16']++;
        elseif ($hr < 18) $hourBuckets['16-18']++;
        else $hourBuckets['18-22']++;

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

    $prioTotal = max(1, array_sum($prioCounts));
    $circ = 2 * M_PI * 42;
    $highDash = ($prioCounts['High'] / $prioTotal) * $circ;
    $normDash = ($prioCounts['Normal'] / $prioTotal) * $circ;
    $lowDash  = ($prioCounts['Low'] / $prioTotal) * $circ;
} elseif ($activeTab === 'model') {
    $mlEval = RandomForestPriority::evaluateAgainstBaseline();
} elseif ($activeTab === 'catalog') {
    $categoriesList = repo_get_categories();
    $allProducts = $pdo->query('SELECT * FROM product_location ORDER BY product_id ASC')->fetchAll();
    if ($fProdQ !== '') {
        $qLower = strtolower($fProdQ);
        $allProducts = array_values(array_filter($allProducts, static fn (array $p): bool =>
            str_contains(strtolower($p['product_name'] . ' ' . $p['section'] . ' ' . $p['floor_label'] . ' ' . $p['sku']), $qLower)
        ));
    }
} elseif ($activeTab === 'staff') {
    $staffUsers = $pdo->query('SELECT user_id, username, full_name, email, contact_number, role, is_active, created_at FROM user_account ORDER BY role ASC, user_id ASC')->fetchAll();
} elseif ($activeTab === 'audit') {
    $auditLogs = $pdo->query('
        SELECT al.*, ua.full_name
        FROM audit_log al
        LEFT JOIN user_account ua ON ua.user_id = al.user_id
        ORDER BY al.log_id DESC
        LIMIT 30
    ')->fetchAll();
}

$heatClass = static function (int $val): string {
    if ($val <= 0) return 'sa-heat-0';
    if ($val === 1) return 'sa-heat-1';
    if ($val === 2) return 'sa-heat-2';
    return 'sa-heat-3';
};

$pageTitle = 'Admin Dashboard';
include __DIR__ . '/includes/components/head.php';
include __DIR__ . '/includes/components/topbar.php';
?>
<main class="sa-page-wrap sa-page-wrap--wide" role="main">
    <?php include __DIR__ . '/includes/components/alerts.php'; ?>

    <div class="sa-admin-layout">
        <!-- Admin Sidebar -->
        <aside class="sa-sidebar" aria-label="Administrator navigation">
            <div class="sa-sidebar__head">
                <p class="sa-eyebrow" style="margin:0;">ADMIN PORTAL</p>
                <strong style="color:var(--sa-text-heading);"><?= e($authUser['full_name']) ?></strong>
                <span class="sa-badge sa-badge--info" style="margin:0.35rem 0 0;"><?= e($driverName) ?></span>
            </div>

            <nav class="sa-sidebar__nav">
                <a href="<?= e(app_url('admin.php', ['tab' => 'analytics'])) ?>" class="sa-sidebar__link<?= $activeTab === 'analytics' ? ' is-active' : '' ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 3v18h18"/><rect x="7" y="10" width="3" height="7"/><rect x="12" y="6" width="3" height="11"/><rect x="17" y="13" width="3" height="4"/></svg>
                    <span>Analytics Overview</span>
                </a>
                <a href="<?= e(app_url('admin.php', ['tab' => 'model'])) ?>" class="sa-sidebar__link<?= $activeTab === 'model' ? ' is-active' : '' ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c.26.6.85 1 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                    <span>Priority Model &amp; Metrics</span>
                </a>
                <a href="<?= e(app_url('admin.php', ['tab' => 'catalog'])) ?>" class="sa-sidebar__link<?= $activeTab === 'catalog' ? ' is-active' : '' ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>
                    <span>Catalog &amp; Stock</span>
                    <?php if ($lowStockCount > 0): ?><span class="sa-badge"><?= $lowStockCount ?></span><?php endif; ?>
                </a>
                <a href="<?= e(app_url('admin.php', ['tab' => 'staff'])) ?>" class="sa-sidebar__link<?= $activeTab === 'staff' ? ' is-active' : '' ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                    <span>Staff Accounts</span>
                </a>
                <a href="<?= e(app_url('admin.php', ['tab' => 'audit'])) ?>" class="sa-sidebar__link<?= $activeTab === 'audit' ? ' is-active' : '' ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                    <span>Audit Log</span>
                </a>
                <hr style="border:0;border-top:1px solid var(--sa-border);margin:0.4rem 0;">
                <a href="<?= e(app_url('admin.php', ['from' => $dateFrom, 'to' => $dateTo, 'export' => 'csv'])) ?>" class="sa-sidebar__link">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    <span>Export CSV Report</span>
                </a>
                <a href="<?= e(app_url('logout.php')) ?>" class="sa-sidebar__link">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                    <span>Sign out</span>
                </a>
            </nav>
        </aside>

        <!-- Main Content Area -->
        <div class="sa-admin-main">
            <?php if ($activeTab === 'analytics'): ?>
                <div class="sa-portal-header" style="margin-bottom:1rem;">
                    <div>
                        <h1 class="sa-title" style="margin:0;">Operational Analytics</h1>
                        <p class="sa-subtitle">Live visual overview of queue performance, floor demand, and priority distribution.</p>
                    </div>
                </div>

                <!-- Filter Bar -->
                <section class="sa-card" style="margin-bottom:1.25rem;" aria-label="Analytics filters">
                    <form method="get" action="admin.php" class="sa-filter-bar">
                        <input type="hidden" name="tab" value="analytics">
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
                            <label class="sa-label" for="f-prio">Priority</label>
                            <select id="f-prio" name="priority" class="sa-select sa-select--sm">
                                <option value="all">All Priorities</option>
                                <option value="High" <?= $fPrio === 'High' ? 'selected' : '' ?>>High</option>
                                <option value="Normal" <?= $fPrio === 'Normal' ? 'selected' : '' ?>>Normal</option>
                                <option value="Low" <?= $fPrio === 'Low' ? 'selected' : '' ?>>Low</option>
                            </select>
                        </div>
                        <div class="sa-filter-bar__actions">
                            <button type="submit" class="sa-btn sa-btn--green sa-btn--sm">Apply</button>
                            <a href="<?= e(app_url('admin.php', ['tab' => 'analytics'])) ?>" class="sa-btn sa-btn--outline sa-btn--sm">Reset</a>
                        </div>
                    </form>
                </section>

                <!-- KPI Strip -->
                <div class="sa-kpi-grid" style="margin-bottom:1.25rem;margin-top:0;">
                    <div class="sa-kpi-box">
                        <div class="sa-kpi-head">
                            <span class="sa-kpi-icon" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/></svg></span>
                            <span class="sa-kpi-label">Requests</span>
                        </div>
                        <strong class="sa-kpi-value"><?= $totalReq ?></strong>
                        <span class="sa-muted-sm"><?= $activeCount ?> active &bull; <?= $deliveredCount ?> delivered</span>
                    </div>
                    <div class="sa-kpi-box">
                        <div class="sa-kpi-head">
                            <span class="sa-kpi-icon" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15 14"/></svg></span>
                            <span class="sa-kpi-label">Avg Completion</span>
                        </div>
                        <strong class="sa-kpi-value"><?= $avgCompMin !== null ? e((string) $avgCompMin) . ' min' : '—' ?></strong>
                        <span class="sa-muted-sm">Submit to handover</span>
                    </div>
                    <div class="sa-kpi-box">
                        <div class="sa-kpi-head">
                            <span class="sa-kpi-icon" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/></svg></span>
                            <span class="sa-kpi-label">Batch Adoption</span>
                        </div>
                        <strong class="sa-kpi-value"><?= $batchRate ?>%</strong>
                        <span class="sa-muted-sm"><?= $batchedCount ?> of <?= $totalReq ?> batched</span>
                    </div>
                    <div class="sa-kpi-box">
                        <div class="sa-kpi-head">
                            <span class="sa-kpi-icon" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg></span>
                            <span class="sa-kpi-label">Overrides</span>
                        </div>
                        <strong class="sa-kpi-value"><?= $overrideRate ?>%</strong>
                        <span class="sa-muted-sm"><?= $overrideCount ?> manual edits</span>
                    </div>
                </div>

                <!-- Charts & Heatmaps Grid -->
                <div class="sa-charts-grid">
                    <section class="sa-card">
                        <h2 class="sa-section-title">Priority Matrix</h2>
                        <p class="sa-muted-sm" style="margin-bottom:0.85rem;">Distribution of High, Normal, and Low priority requests</p>
                        <div class="sa-donut-wrap">
                            <svg width="120" height="120" viewBox="0 0 120 120" role="img" aria-label="Priority Matrix donut chart">
                                <circle cx="60" cy="60" r="42" fill="none" stroke="var(--sa-border)" stroke-width="18"/>
                                <circle cx="60" cy="60" r="42" fill="none" stroke="var(--sa-red)" stroke-width="18" stroke-dasharray="<?= number_format($highDash, 2, '.', '') ?> <?= number_format($circ, 2, '.', '') ?>" transform="rotate(-90 60 60)"/>
                                <circle cx="60" cy="60" r="42" fill="none" stroke="var(--sa-yellow)" stroke-width="18" stroke-dasharray="<?= number_format($normDash, 2, '.', '') ?> <?= number_format($circ, 2, '.', '') ?>" stroke-dashoffset="-<?= number_format($highDash, 2, '.', '') ?>" transform="rotate(-90 60 60)"/>
                                <circle cx="60" cy="60" r="42" fill="none" stroke="var(--sa-green)" stroke-width="18" stroke-dasharray="<?= number_format($lowDash, 2, '.', '') ?> <?= number_format($circ, 2, '.', '') ?>" stroke-dashoffset="-<?= number_format($highDash + $normDash, 2, '.', '') ?>" transform="rotate(-90 60 60)"/>
                                <text x="60" y="64" text-anchor="middle" font-size="16" font-weight="800" fill="var(--sa-text-heading)"><?= $totalReq ?></text>
                            </svg>
                            <div class="sa-donut-legend">
                                <div><span class="sa-dot sa-dot--high"></span> High: <strong><?= $prioCounts['High'] ?></strong></div>
                                <div><span class="sa-dot sa-dot--normal"></span> Normal: <strong><?= $prioCounts['Normal'] ?></strong></div>
                                <div><span class="sa-dot sa-dot--low"></span> Low: <strong><?= $prioCounts['Low'] ?></strong></div>
                            </div>
                        </div>
                    </section>

                    <section class="sa-card">
                        <h2 class="sa-section-title">Floor &times; Priority Heatmap</h2>
                        <p class="sa-muted-sm" style="margin-bottom:0.5rem;">Hotspot density across floors and urgency levels</p>
                        <table class="sa-heatmap-table">
                            <thead><tr><th>Floor</th><th>High</th><th>Normal</th><th>Low</th></tr></thead>
                            <tbody>
                                <?php foreach ($floorPrioHeatmap as $flName => $cols): ?>
                                    <tr>
                                        <th><?= e($flName) ?></th>
                                        <td class="sa-heat-cell <?= $heatClass($cols['High']) ?>"><?= $cols['High'] ?></td>
                                        <td class="sa-heat-cell <?= $heatClass($cols['Normal']) ?>"><?= $cols['Normal'] ?></td>
                                        <td class="sa-heat-cell <?= $heatClass($cols['Low']) ?>"><?= $cols['Low'] ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </section>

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
                                    <div class="sa-bar-track"><div class="sa-bar-fill sa-bar-fill--primary" style="width:<?= $pct ?>%"></div></div>
                                    <strong class="sa-bar-val"><?= $cnt ?></strong>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>

                    <section class="sa-card">
                        <h2 class="sa-section-title">Daily Volume &amp; Peak Hours Heatmap</h2>
                        <p class="sa-muted-sm" style="margin-bottom:0.5rem;">Requests per day and time-of-day activity</p>
                        <?php if (!empty($dailyCounts)): ?>
                            <div class="sa-col-chart" style="margin-bottom:0.85rem;">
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
                        <div class="sa-hour-grid" aria-label="Hourly activity heatmap">
                            <?php foreach ($hourBuckets as $slot => $hCnt): ?>
                                <div class="sa-hour-cell <?= $heatClass($hCnt) ?>">
                                    <span><?= e($slot) ?></span>
                                    <strong><?= $hCnt ?></strong>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>

                    <section class="sa-card">
                        <h2 class="sa-section-title">Demand by Store Floor</h2>
                        <p class="sa-muted-sm" style="margin-bottom:0.85rem;">Total requests per floor (most active highlighted)</p>
                        <div class="sa-bar-chart">
                            <?php $maxFl = max(1, max($floorCounts));
                            arsort($floorCounts);
                            foreach ($floorCounts as $flLabel => $cnt):
                                $pct = round(($cnt / $maxFl) * 100);
                            ?>
                                <div class="sa-bar-row">
                                    <span class="sa-bar-label"><?= e($flLabel) ?></span>
                                    <div class="sa-bar-track"><div class="sa-bar-fill sa-bar-fill--accent" style="width:<?= $pct ?>%"></div></div>
                                    <strong class="sa-bar-val"><?= $cnt ?></strong>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>

                    <section class="sa-card">
                        <h2 class="sa-section-title">Most Trending Products</h2>
                        <p class="sa-muted-sm" style="margin-bottom:0.85rem;">Top requested items by units in selected period</p>
                        <?php if (empty($trendingProducts)): ?>
                            <p class="sa-muted-sm">No product requests in selected range.</p>
                        <?php else: ?>
                            <div class="sa-bar-chart">
                                <?php $maxTrend = max(1, (int) ($trendingProducts[0]['total_units'] ?? 1));
                                foreach ($trendingProducts as $tp):
                                    $pct = round(((int) $tp['total_units'] / $maxTrend) * 100);
                                ?>
                                    <div class="sa-bar-row">
                                        <span class="sa-bar-label" title="<?= e($tp['product_name']) ?>"><?= e($tp['product_name']) ?></span>
                                        <div class="sa-bar-track"><div class="sa-bar-fill sa-bar-fill--primary" style="width:<?= $pct ?>%"></div></div>
                                        <strong class="sa-bar-val"><?= (int) $tp['total_units'] ?></strong>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </section>

                    <section class="sa-card">
                        <h2 class="sa-section-title">Staff Workload</h2>
                        <p class="sa-muted-sm" style="margin-bottom:0.85rem;">Assigned requests per staff member</p>
                        <div class="sa-bar-chart">
                            <?php $maxStaff = !empty($staffCounts) ? max(1, max($staffCounts)) : 1;
                            foreach ($staffCounts as $sName => $cnt):
                                $pct = round(($cnt / $maxStaff) * 100);
                            ?>
                                <div class="sa-bar-row">
                                    <span class="sa-bar-label"><?= e($sName) ?></span>
                                    <div class="sa-bar-track"><div class="sa-bar-fill sa-bar-fill--primary" style="width:<?= $pct ?>%"></div></div>
                                    <strong class="sa-bar-val"><?= $cnt ?></strong>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>
                </div>

            <?php elseif ($activeTab === 'model'): ?>
                <h1 class="sa-title" style="margin:0 0 0.35rem;">Priority Model &amp; Evaluation</h1>
                <p class="sa-subtitle" style="margin-bottom:1.25rem;">Random Forest Classifier evaluated on held-out simulated store scenarios (n=<?= (int) $mlEval['sample_count'] ?>) using operational features only.</p>

                <div class="sa-kpi-grid" style="margin-bottom:1.25rem;">
                    <div class="sa-kpi-box"><span class="sa-kpi-label">RF Accuracy</span><strong class="sa-kpi-value"><?= number_format($mlEval['rf_accuracy'] * 100, 1) ?>%</strong></div>
                    <div class="sa-kpi-box"><span class="sa-kpi-label">Baseline (<?= e($mlEval['baseline_class']) ?>)</span><strong class="sa-kpi-value"><?= number_format($mlEval['baseline_accuracy'] * 100, 1) ?>%</strong></div>
                    <div class="sa-kpi-box"><span class="sa-kpi-label">Gain Over Baseline</span><strong class="sa-kpi-value">+<?= number_format($mlEval['accuracy_gain'] * 100, 1) ?>%</strong></div>
                    <div class="sa-kpi-box"><span class="sa-kpi-label">Macro F1</span><strong class="sa-kpi-value"><?= number_format($mlEval['macro_f1'], 3) ?></strong></div>
                    <div class="sa-kpi-box"><span class="sa-kpi-label">High-as-Low Errors</span><strong class="sa-kpi-value"><?= (int) $mlEval['high_as_low_errors'] ?></strong></div>
                </div>

                <div class="sa-two-col">
                    <section class="sa-card">
                        <h2 class="sa-section-title">Confusion Matrix</h2>
                        <table class="sa-heatmap-table" style="margin-top:0.65rem;">
                            <thead><tr><th>Actual \ Pred</th><th>High</th><th>Normal</th><th>Low</th></tr></thead>
                            <tbody>
                                <?php foreach (['High', 'Normal', 'Low'] as $act): ?>
                                    <tr>
                                        <th><?= e($act) ?></th>
                                        <?php foreach (['High', 'Normal', 'Low'] as $prd):
                                            $cVal = (int) $mlEval['confusion_matrix'][$act][$prd];
                                        ?>
                                            <td class="sa-heat-cell <?= $act === $prd ? 'sa-heat-1' : ($cVal > 0 ? 'sa-heat-3' : 'sa-heat-0') ?>"><?= $cVal ?></td>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </section>
                    <section class="sa-card">
                        <h2 class="sa-section-title">Operational Feature Importance</h2>
                        <div class="sa-bar-chart" style="margin-top:0.75rem;">
                            <?php foreach ($mlEval['feature_importance'] as $feat => $imp): ?>
                                <div class="sa-bar-row">
                                    <span class="sa-bar-label"><?= e($feat) ?></span>
                                    <div class="sa-bar-track"><div class="sa-bar-fill sa-bar-fill--accent" style="width:<?= round($imp * 100) ?>%"></div></div>
                                    <strong class="sa-bar-val"><?= round($imp * 100) ?>%</strong>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>
                </div>

            <?php elseif ($activeTab === 'catalog'): ?>
                <div class="sa-portal-header" style="margin-bottom:1rem;">
                    <div>
                        <h1 class="sa-title" style="margin:0;">Catalog &amp; Stock Manager</h1>
                        <p class="sa-subtitle">Showing <?= count($allProducts) ?> product(s). Add new products, restock items, or update shelf coordinates.</p>
                    </div>
                    <form method="get" action="admin.php" class="sa-inline-form">
                        <input type="hidden" name="tab" value="catalog">
                        <input type="text" name="pq" value="<?= e($fProdQ) ?>" class="sa-input sa-input--sm" placeholder="Filter products...">
                        <button type="submit" class="sa-btn sa-btn--outline sa-btn--sm">Filter</button>
                    </form>
                </div>

                <section class="sa-card" style="margin-bottom:1.25rem;">
                    <h2 class="sa-section-title">Add New Product</h2>
                    <form method="post" action="admin.php?tab=catalog" class="sa-filter-bar" style="margin-top:0.65rem;">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="admin_action" value="add_product">
                        <div class="sa-field"><label class="sa-label" for="np-sku">SKU</label><input id="np-sku" name="sku" type="text" class="sa-input sa-input--sm" placeholder="SA-NEW-01" required></div>
                        <div class="sa-field"><label class="sa-label" for="np-name">Product Name</label><input id="np-name" name="product_name" type="text" class="sa-input sa-input--sm" required></div>
                        <div class="sa-field">
                            <label class="sa-label" for="np-cat">Category</label>
                            <select id="np-cat" name="category_slug" class="sa-select sa-select--sm">
                                <?php foreach ($categoriesList as $cat): ?>
                                    <option value="<?= e($cat['slug']) ?>"><?= e($cat['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="sa-field"><label class="sa-label" for="np-brand">Brand</label><input id="np-brand" name="brand" type="text" class="sa-input sa-input--sm" placeholder="Optional"></div>
                        <div class="sa-field"><label class="sa-label" for="np-price">Price (₱)</label><input id="np-price" name="price" type="number" step="0.01" min="1" value="199.00" class="sa-input sa-input--sm" required></div>
                        <div class="sa-field"><label class="sa-label" for="np-stock">Initial Stock</label><input id="np-stock" name="stock_quantity" type="number" min="0" value="10" class="sa-input sa-input--sm" required></div>
                        <div class="sa-field"><label class="sa-label" for="np-floor">Floor</label><input id="np-floor" name="floor_number" type="number" min="1" max="5" value="2" class="sa-input sa-input--sm" required></div>
                        <div class="sa-field"><label class="sa-label" for="np-sec">Section</label><input id="np-sec" name="section" type="text" class="sa-input sa-input--sm" value="General" required></div>
                        <div class="sa-field"><label class="sa-label" for="np-aisle">Aisle</label><input id="np-aisle" name="aisle" type="text" class="sa-input sa-input--sm" value="Aisle 1"></div>
                        <div class="sa-field"><label class="sa-label" for="np-shelf">Shelf Height</label><input id="np-shelf" name="shelf_height" type="text" class="sa-input sa-input--sm" value="Upper shelf"></div>
                        <div class="sa-filter-bar__actions"><button type="submit" class="sa-btn sa-btn--green sa-btn--sm">+ Add Product</button></div>
                    </form>
                </section>

                <section class="sa-card">
                    <div style="overflow-x:auto;">
                        <table class="sa-table">
                            <thead><tr><th>Product</th><th>Stock</th><th>+ Add Stock</th><th>Floor</th><th>Aisle</th><th>Shelf</th><th>Action</th></tr></thead>
                            <tbody>
                                <?php foreach ($allProducts as $prod): ?>
                                    <tr>
                                        <form method="post" action="admin.php?tab=catalog&pq=<?= e($fProdQ) ?>">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="admin_action" value="update_product">
                                            <input type="hidden" name="product_id" value="<?= (int) $prod['product_id'] ?>">
                                            <td><strong><?= e($prod['product_name']) ?></strong><br><span class="sa-badge"><?= e($prod['availability_status']) ?></span></td>
                                            <td><input type="number" name="stock_quantity" min="0" value="<?= (int) $prod['stock_quantity'] ?>" class="sa-input sa-input--sm" style="width:72px;"></td>
                                            <td><input type="number" name="add_stock" min="0" value="0" class="sa-input sa-input--sm" style="width:72px;" title="Units to add"></td>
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

            <?php elseif ($activeTab === 'staff'): ?>
                <h1 class="sa-title" style="margin:0 0 0.35rem;">Staff &amp; Administrator Accounts</h1>
                <p class="sa-subtitle" style="margin-bottom:1.25rem;">Create new staff accounts or manage active access.</p>

                <section class="sa-card" style="margin-bottom:1.25rem;">
                    <h2 class="sa-section-title">Add Staff Account</h2>
                    <form method="post" action="admin.php?tab=staff" class="sa-filter-bar" style="margin-top:0.65rem;">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="admin_action" value="add_staff">
                        <div class="sa-field"><label class="sa-label" for="ns-user">Username</label><input id="ns-user" name="username" type="text" class="sa-input sa-input--sm" required></div>
                        <div class="sa-field"><label class="sa-label" for="ns-name">Full Name</label><input id="ns-name" name="full_name" type="text" class="sa-input sa-input--sm" required></div>
                        <div class="sa-field"><label class="sa-label" for="ns-email">Email</label><input id="ns-email" name="email" type="email" class="sa-input sa-input--sm"></div>
                        <div class="sa-field"><label class="sa-label" for="ns-phone">Contact #</label><input id="ns-phone" name="contact_number" type="text" class="sa-input sa-input--sm"></div>
                        <div class="sa-field">
                            <label class="sa-label" for="ns-role">Role</label>
                            <select id="ns-role" name="role" class="sa-select sa-select--sm">
                                <option value="Staff">Staff</option>
                                <option value="Administrator">Administrator</option>
                            </select>
                        </div>
                        <div class="sa-field"><label class="sa-label" for="ns-pass">Password (min 6)</label><input id="ns-pass" name="password" type="password" minlength="6" class="sa-input sa-input--sm" required></div>
                        <div class="sa-filter-bar__actions"><button type="submit" class="sa-btn sa-btn--green sa-btn--sm">+ Create Account</button></div>
                    </form>
                </section>

                <section class="sa-card">
                    <div style="overflow-x:auto;">
                        <table class="sa-table">
                            <thead><tr><th>Username</th><th>Full Name</th><th>Role</th><th>Email</th><th>Status</th><th>Action</th></tr></thead>
                            <tbody>
                                <?php foreach ($staffUsers as $su): ?>
                                    <tr>
                                        <td><code><?= e($su['username']) ?></code></td>
                                        <td><strong><?= e($su['full_name']) ?></strong></td>
                                        <td><span class="sa-badge sa-badge--info"><?= e($su['role']) ?></span></td>
                                        <td class="sa-muted-sm"><?= e((string) ($su['email'] ?? '—')) ?></td>
                                        <td><span class="sa-badge"><?= (int) $su['is_active'] === 1 ? 'Active' : 'Inactive' ?></span></td>
                                        <td>
                                            <?php if ((int) $su['user_id'] !== $adminId): ?>
                                                <form method="post" action="admin.php?tab=staff" style="margin:0;">
                                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                                    <input type="hidden" name="admin_action" value="toggle_staff">
                                                    <input type="hidden" name="user_id" value="<?= (int) $su['user_id'] ?>">
                                                    <button type="submit" class="sa-btn sa-btn--outline sa-btn--sm"><?= (int) $su['is_active'] === 1 ? 'Deactivate' : 'Activate' ?></button>
                                                </form>
                                            <?php else: ?>
                                                <span class="sa-muted-sm">Current</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

            <?php elseif ($activeTab === 'audit'): ?>
                <h1 class="sa-title" style="margin:0 0 0.35rem;">System Audit Log</h1>
                <p class="sa-subtitle" style="margin-bottom:1.25rem;">Accountability trail of logins, request submissions, priority overrides, batches, and catalog updates.</p>
                <section class="sa-card">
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
            <?php endif; ?>
        </div>
    </div>
</main>
<?php include __DIR__ . '/includes/components/footer_scripts.php'; ?>
