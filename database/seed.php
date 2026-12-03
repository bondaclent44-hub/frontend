<?php
declare(strict_types=1);

/**
 * SmartAssist Database Seeder (MySQL smartassist_db + SQLite smartassist.sqlite)
 * Populates all 8 ERD tables + lookup tables with realistic multi-day operational data.
 */

function seed_populate_pdo(PDO $pdo): void
{
    $legacyData = require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'products.php';
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $ignore = $driver === 'mysql' ? 'INSERT IGNORE INTO' : 'INSERT OR IGNORE INTO';

    $pdo->beginTransaction();
    try {
        // 1. Categories
        $catStmt = $pdo->prepare("{$ignore} categories (id, slug, name, sort_order) VALUES (?, ?, ?, ?)");
        $catNameBySlug = [];
        foreach ($legacyData['categories'] as $c) {
            $catStmt->execute([(int) $c['id'], $c['slug'], $c['name'], (int) $c['sort_order']]);
            $catNameBySlug[$c['slug']] = $c['name'];
        }

        // 2. Service Points
        $spStmt = $pdo->prepare("{$ignore} service_points (id, code, name, floor_label, description, sort_order) VALUES (?, ?, ?, ?, ?, ?)");
        $spById = [];
        foreach ($legacyData['service_points'] as $sp) {
            $spStmt->execute([(int) $sp['id'], $sp['code'], $sp['name'], $sp['floor_label'], $sp['description'], (int) $sp['sort_order']]);
            $spById[(int) $sp['id']] = $sp;
        }

        // 3. Request Statuses
        $stStmt = $pdo->prepare("{$ignore} request_statuses (id, code, label, badge_description, stage_order, is_terminal) VALUES (?, ?, ?, ?, ?, ?)");
        foreach ($legacyData['request_statuses'] as $st) {
            $stStmt->execute([(int) $st['id'], $st['code'], $st['label'], $st['badge_description'], (int) $st['stage_order'], (int) $st['is_terminal']]);
        }

        // 4. D1: USER_ACCOUNT
        $users = [
            [1, 'admin',  password_hash('Admin@2026', PASSWORD_DEFAULT), 'Clarissa Mendoza', 'admin@smartassist.local', '09171234501', 'Administrator', 1],
            [2, 'marco',  password_hash('Staff@2026', PASSWORD_DEFAULT), 'Marco Santos',     'marco@smartassist.local', '09171234502', 'Staff',         1],
            [3, 'elena',  password_hash('Staff@2026', PASSWORD_DEFAULT), 'Elena Cruz',       'elena@smartassist.local', '09171234503', 'Staff',         1],
            [4, 'carlo',  password_hash('Staff@2026', PASSWORD_DEFAULT), 'Carlo Reyes',      'carlo@smartassist.local', '09171234504', 'Staff',         1],
        ];
        $uStmt = $pdo->prepare("{$ignore} user_account (user_id, username, password_hash, full_name, email, contact_number, role, is_active, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($users as $u) {
            $uStmt->execute([$u[0], $u[1], $u[2], $u[3], $u[4], $u[5], $u[6], $u[7], '2026-11-20 08:00:00']);
        }

        // 5. D2: PRODUCT_LOCATION
        $statusMap = ['available' => 'Available', 'low_stock' => 'Low Stock', 'out_of_stock' => 'Out of Stock'];
        $pStmt = $pdo->prepare("
            {$ignore} product_location (
                product_id, sku, product_name, category, category_slug, brand, description,
                price, stock_quantity, low_stock_threshold, availability_status,
                floor_number, floor_label, section, aisle, shelf_height, bin_location, location_note, image_path, is_active
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        foreach ($legacyData['products'] as $p) {
            preg_match('/(\d+)/', (string) $p['floor_label'], $m);
            $floorNum = isset($m[1]) ? (int) $m[1] : 1;
            $avail = $statusMap[$p['availability_status']] ?? 'Available';
            $bin = sprintf('F%d-%s-%02d', $floorNum, strtoupper(substr((string) preg_replace('/[^A-Za-z]/', '', (string) $p['section_label']), 0, 3)), (int) $p['id']);

            $pStmt->execute([
                (int) $p['id'], $p['sku'], $p['name'], $catNameBySlug[$p['category_slug']] ?? 'General',
                $p['category_slug'], $p['brand'], $p['description'], (float) $p['price'],
                (int) $p['stock_quantity'], (int) $p['low_stock_threshold'], $avail, $floorNum,
                $p['floor_label'], $p['section_label'], $p['aisle_label'], $p['shelf_label'], $bin,
                $p['location_note'], $p['image_path'], (int) $p['is_active'],
            ]);
        }

        // 6. D4: RETRIEVAL_BATCH
        $bStmt = $pdo->prepare("{$ignore} retrieval_batch (batch_id, assigned_staff_id, floor_number, section_summary, handover_location, batch_status, total_requests, created_at, completed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $bStmt->execute([1, 4, 2, 'Appliances & Home', 'Assistance Counter', 'Completed', 2, date('Y-m-d H:i:s', strtotime('-1 day -2 hours')), date('Y-m-d H:i:s', strtotime('-1 day -1 hour -50 minutes'))]);
        $bStmt->execute([2, 2, 2, 'Kitchen Appliances & Household', 'Main Entrance Waiting Area', 'In Progress', 1, date('Y-m-d H:i:s', strtotime('-10 minutes')), null]);
        $bStmt->execute([3, 3, 3, 'Home & Hardware', 'Service Desk', 'Completed', 2, date('Y-m-d H:i:s', strtotime('-2 days -3 hours')), date('Y-m-d H:i:s', strtotime('-2 days -2 hours -48 minutes'))]);

        // 7. D3: ASSISTANCE_REQUEST + D3A: REQUEST_ITEM + D5: ML_PREDICTION_ANOMALY
        $rStmt = $pdo->prepare("
            {$ignore} assistance_request (
                request_id, request_code, kiosk_id, customer_name, customer_note, submitted_by_staff_id,
                product_id, assigned_staff_id, batch_id, quantity, handover_location, service_point_id,
                status, validation_result, cancellation_reason, submitted_at, updated_at, delivered_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $riStmt = $pdo->prepare("{$ignore} request_item (request_id, product_id, product_name_snapshot, unit_price, quantity, subtotal) VALUES (?, ?, ?, ?, ?, ?)");
        $mlStmt = $pdo->prepare("
            {$ignore} ml_prediction_anomaly (
                request_id, reviewed_by, model_version, priority_class, confidence_score,
                contributing_factors, anomaly_score, anomaly_flag, review_status, cluster_label, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $samples = [
            ['id' => 101, 'code' => 'SA-H4WK', 'kiosk_id' => 'kiosk-01', 'customer_name' => 'Lola Rosa', 'customer_note' => 'Seated near front desk', 'sub_staff' => null, 'assign_staff' => null, 'batch_id' => null, 'sp_id' => 1, 'status' => 'Pending', 'cancel' => null, 'sub' => '-16 minutes', 'upd' => '-16 minutes', 'del' => null, 'items' => [[5, 'Baby Diapers Large 44s', 449.00, 2], [6, 'Baby Lotion 500ml', 215.00, 3]], 'ml' => ['High', 0.9333, 'Wait-time safety rule (16 min >= 15 min); 5 items; Floor 2 retrieval']],
            ['id' => 102, 'code' => 'SA-M8RT', 'kiosk_id' => 'kiosk-02', 'customer_name' => 'Mang Tomas', 'customer_note' => 'Using wheelchair', 'sub_staff' => null, 'assign_staff' => 2, 'batch_id' => 2, 'sp_id' => 2, 'status' => 'In Retrieval', 'cancel' => null, 'sub' => '-11 minutes', 'upd' => '-4 minutes', 'del' => null, 'items' => [[3, 'Air Fryer 4L', 3299.00, 1], [11, 'Dishwashing Liquid 1L', 118.00, 2]], 'ml' => ['High', 0.8667, 'Waiting time (11 min); Floor 2 retrieval; 3 items']],
            ['id' => 103, 'code' => 'SA-R2EN', 'kiosk_id' => 'kiosk-01', 'customer_name' => null, 'customer_note' => null, 'sub_staff' => null, 'assign_staff' => 3, 'batch_id' => null, 'sp_id' => 1, 'status' => 'En Route to Customer', 'cancel' => null, 'sub' => '-9 minutes', 'upd' => '-2 minutes', 'del' => null, 'items' => [[15, 'Jasmine Rice 5kg', 295.00, 1], [13, 'Electric Kettle 1.7L', 799.00, 1]], 'ml' => ['Normal', 0.8000, 'Upper floor (Floor 3); 2 items; 9 min wait']],
            ['id' => 104, 'code' => 'SA-D3LV', 'kiosk_id' => 'kiosk-02', 'customer_name' => 'Nanay Belen', 'customer_note' => null, 'sub_staff' => 4, 'assign_staff' => 4, 'batch_id' => 1, 'sp_id' => 3, 'status' => 'Delivered', 'cancel' => null, 'sub' => '-1 day -35 minutes', 'upd' => '-1 day -25 minutes', 'del' => '-1 day -25 minutes', 'items' => [[8, 'Desk Fan 10-Inch', 749.00, 1]], 'ml' => ['Low', 0.8667, 'Single item; short initial wait']],
            ['id' => 105, 'code' => 'SA-F3GR', 'kiosk_id' => 'kiosk-01', 'customer_name' => 'Tatay Ruben', 'customer_note' => 'Heavy hose', 'sub_staff' => null, 'assign_staff' => null, 'batch_id' => null, 'sp_id' => 1, 'status' => 'Pending', 'cancel' => null, 'sub' => '-6 minutes', 'upd' => '-6 minutes', 'del' => null, 'items' => [[16, 'Garden Hose 15m with Nozzle', 549.00, 1]], 'ml' => ['Normal', 0.7333, 'Upper floor (Floor 3); 6 min wait']],
            ['id' => 106, 'code' => 'SA-F3B2', 'kiosk_id' => 'kiosk-02', 'customer_name' => 'Ate Luz', 'customer_note' => null, 'sub_staff' => null, 'assign_staff' => null, 'batch_id' => null, 'sp_id' => 1, 'status' => 'Pending', 'cancel' => null, 'sub' => '-4 minutes', 'upd' => '-4 minutes', 'del' => null, 'items' => [[4, 'Aluminum Step Ladder 4-Step', 1899.00, 1]], 'ml' => ['Normal', 0.7333, 'Upper floor (Floor 3); 4 min wait']],
            ['id' => 107, 'code' => 'SA-K9PL', 'kiosk_id' => 'kiosk-01', 'customer_name' => 'G. Villanueva', 'customer_note' => null, 'sub_staff' => null, 'assign_staff' => 4, 'batch_id' => 1, 'sp_id' => 3, 'status' => 'Delivered', 'cancel' => null, 'sub' => '-1 day -40 minutes', 'upd' => '-1 day -28 minutes', 'del' => '-1 day -28 minutes', 'items' => [[9, 'Desktop Organizer 5-Tier', 499.00, 2]], 'ml' => ['Normal', 0.8000, 'Floor 2 retrieval; 2 items']],
            ['id' => 108, 'code' => 'SA-T4WM', 'kiosk_id' => 'kiosk-02', 'customer_name' => 'Lolo Ernesto', 'customer_note' => null, 'sub_staff' => 3, 'assign_staff' => 3, 'batch_id' => 3, 'sp_id' => 1, 'status' => 'Delivered', 'cancel' => null, 'sub' => '-2 days -3 hours', 'upd' => '-2 days -2 hours -48 minutes', 'del' => '-2 days -2 hours -48 minutes', 'items' => [[7, 'Cotton Bedsheet Queen Set', 899.00, 1]], 'ml' => ['High', 0.8667, 'Upper floor (Floor 3); staff-assisted']],
            ['id' => 109, 'code' => 'SA-Q7ZX', 'kiosk_id' => 'kiosk-01', 'customer_name' => null, 'customer_note' => null, 'sub_staff' => null, 'assign_staff' => 3, 'batch_id' => 3, 'sp_id' => 1, 'status' => 'Delivered', 'cancel' => null, 'sub' => '-2 days -3 hours', 'upd' => '-2 days -2 hours -48 minutes', 'del' => '-2 days -2 hours -48 minutes', 'items' => [[12, 'Doll House Set', 1299.00, 1]], 'ml' => ['Normal', 0.8000, 'Upper floor (Floor 3); batched trip']],
            ['id' => 110, 'code' => 'SA-C2NV', 'kiosk_id' => 'kiosk-02', 'customer_name' => 'M. Bautista', 'customer_note' => null, 'sub_staff' => null, 'assign_staff' => 2, 'batch_id' => null, 'sp_id' => 2, 'status' => 'Cancelled', 'cancel' => 'Customer found similar item on ground floor', 'sub' => '-3 days -1 hour', 'upd' => '-3 days -55 minutes', 'del' => null, 'items' => [[14, 'Electrical Wire 20m', 420.00, 1]], 'ml' => ['Low', 0.8667, 'Single item; Floor 1']],
            ['id' => 111, 'code' => 'SA-P5JR', 'kiosk_id' => 'kiosk-01', 'customer_name' => 'Tita Celia', 'customer_note' => null, 'sub_staff' => null, 'assign_staff' => 2, 'batch_id' => null, 'sp_id' => 1, 'status' => 'Delivered', 'cancel' => null, 'sub' => '-4 days -2 hours', 'upd' => '-4 days -1 hour -51 minutes', 'del' => '-4 days -1 hour -51 minutes', 'items' => [[2, 'Adult Dog Food 5kg', 699.00, 1], [15, 'Jasmine Rice 5kg', 295.00, 1]], 'ml' => ['Normal', 0.7333, 'Heavy Floor 1 items; 2 items']],
            ['id' => 112, 'code' => 'SA-B8KT', 'kiosk_id' => 'kiosk-01', 'customer_name' => 'Kuya Ben', 'customer_note' => null, 'sub_staff' => null, 'assign_staff' => 4, 'batch_id' => null, 'sp_id' => 2, 'status' => 'Assigned', 'cancel' => null, 'sub' => '-7 minutes', 'upd' => '-3 minutes', 'del' => null, 'items' => [[10, 'Dinosaur Figure 12-Piece', 349.00, 2]], 'ml' => ['Normal', 0.8000, 'Floor 2 retrieval; 7 min wait']],
        ];

        foreach ($samples as $s) {
            $firstProductId = (int) $s['items'][0][0];
            $totalQty = 0;
            foreach ($s['items'] as $it) {
                $totalQty += (int) $it[3];
            }
            $handover = $spById[$s['sp_id']]['name'] ?? 'Service Desk';
            $subAt = date('Y-m-d H:i:s', strtotime($s['sub']));
            $updAt = date('Y-m-d H:i:s', strtotime($s['upd']));
            $delAt = $s['del'] ? date('Y-m-d H:i:s', strtotime($s['del'])) : null;

            $rStmt->execute([
                $s['id'], $s['code'], $s['kiosk_id'], $s['customer_name'], $s['customer_note'], $s['sub_staff'],
                $firstProductId, $s['assign_staff'], $s['batch_id'], $totalQty, $handover, $s['sp_id'],
                $s['status'], 'Valid', $s['cancel'], $subAt, $updAt, $delAt,
            ]);

            foreach ($s['items'] as $it) {
                $riStmt->execute([$s['id'], (int) $it[0], $it[1], (float) $it[2], (int) $it[3], round((float) $it[2] * (int) $it[3], 2)]);
            }

            $ml = $s['ml'];
            $mlStmt->execute([$s['id'], null, 'rf-v1.0', $ml[0], $ml[1], $ml[2], 0.1100, 'Normal', 'Not Required', 'Standard', $subAt]);
        }

        // 8. D6: AUDIT_LOG
        $aStmt = $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details, created_at) VALUES (?, ?, ?, ?, ?, ?)');
        if ((int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === 0) {
            $aStmt->execute([null, 'Submit Request', 'Request', 101, 'Kiosk request SA-H4WK submitted (5 items) for Service Desk.', date('Y-m-d H:i:s', strtotime('-16 minutes'))]);
            $aStmt->execute([2,    'Update Status',  'Request', 102, 'Marco Santos moved SA-M8RT to In Retrieval (Batch #2).', date('Y-m-d H:i:s', strtotime('-4 minutes'))]);
            $aStmt->execute([3,    'Update Status',  'Request', 103, 'Elena Cruz moved SA-R2EN to En Route to Customer.', date('Y-m-d H:i:s', strtotime('-2 minutes'))]);
            $aStmt->execute([4,    'Complete Request', 'Request', 104, 'Carlo Reyes marked SA-D3LV as Delivered at Assistance Counter.', date('Y-m-d H:i:s', strtotime('-1 day -25 minutes'))]);
        }

        // 9. D7: REPORT
        if ((int) $pdo->query('SELECT COUNT(*) FROM report')->fetchColumn() === 0) {
            $repStmt = $pdo->prepare('INSERT INTO report (generated_by, report_type, date_from, date_to, export_format, report_data, generated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $repStmt->execute([1, 'Operational Summary', date('Y-m-d', strtotime('-7 days')), date('Y-m-d'), 'CSV', json_encode(['total_requests' => 12, 'delivered' => 5]), date('Y-m-d H:i:s', strtotime('-1 hour'))]);
        }

        // 10. Staff Help Call
        $hcStmt = $pdo->prepare("{$ignore} staff_help_call (help_code, kiosk_id, service_point_id, topic, customer_note, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $hcStmt->execute(['HL-9K2M', 'kiosk-01', 1, 'Need help finding an item', 'Looking for sugar-free oatmeal on Floor 1', 'open', date('Y-m-d H:i:s', strtotime('-8 minutes'))]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function seed_smartassist_mysql(PDO $mysql): void
{
    $schemaSql = file_get_contents(__DIR__ . DIRECTORY_SEPARATOR . 'schema_mysql.sql');
    $schemaSql = preg_replace('/^\s*--.*$/m', '', $schemaSql);
    foreach (array_filter(array_map('trim', explode(';', (string) $schemaSql))) as $stmt) {
        if ($stmt !== '') {
            $mysql->exec($stmt);
        }
    }
    seed_populate_pdo($mysql);
}

function seed_smartassist_database(?string $targetPath = null): void
{
    $dbFile = $targetPath ?? (dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'smartassist.sqlite');
    $schemaFile = __DIR__ . DIRECTORY_SEPARATOR . 'schema.sql';

    $dir = dirname($dbFile);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    if (file_exists($dbFile)) {
        unlink($dbFile);
    }

    $pdo = new PDO('sqlite:' . $dbFile, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON;');
    $pdo->exec(file_get_contents($schemaFile));
    seed_populate_pdo($pdo);
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    seed_smartassist_database();
    echo "Seeded SQLite at " . __DIR__ . DIRECTORY_SEPARATOR . "smartassist.sqlite\n";
    try {
        $mysql = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $mysql->exec('CREATE DATABASE IF NOT EXISTS `smartassist_db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $mysql->exec('USE `smartassist_db`');
        seed_smartassist_mysql($mysql);
        echo "Seeded MySQL smartassist_db on 127.0.0.1:3306\n";
    } catch (Throwable $e) {
        echo "MySQL seed skipped: " . $e->getMessage() . "\n";
    }
}
