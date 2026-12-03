<?php
declare(strict_types=1);

/**
 * SmartAssist Database Seeder
 * Creates database/smartassist.sqlite from database/schema.sql and populates all 8 ERD tables.
 */

function seed_smartassist_database(?string $targetPath = null): void
{
    $dbFile = $targetPath ?? (dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'smartassist.sqlite');
    $schemaFile = __DIR__ . DIRECTORY_SEPARATOR . 'schema.sql';
    $legacyData = require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'products.php';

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

    $schemaSql = file_get_contents($schemaFile);
    $pdo->exec($schemaSql);

    $pdo->beginTransaction();
    try {
        // 1. Categories
        $catStmt = $pdo->prepare('INSERT INTO categories (id, slug, name, sort_order) VALUES (?, ?, ?, ?)');
        $catNameBySlug = [];
        foreach ($legacyData['categories'] as $c) {
            $catStmt->execute([(int) $c['id'], $c['slug'], $c['name'], (int) $c['sort_order']]);
            $catNameBySlug[$c['slug']] = $c['name'];
        }

        // 2. Service Points
        $spStmt = $pdo->prepare('INSERT INTO service_points (id, code, name, floor_label, description, sort_order) VALUES (?, ?, ?, ?, ?, ?)');
        $spById = [];
        foreach ($legacyData['service_points'] as $sp) {
            $spStmt->execute([(int) $sp['id'], $sp['code'], $sp['name'], $sp['floor_label'], $sp['description'], (int) $sp['sort_order']]);
            $spById[(int) $sp['id']] = $sp;
        }

        // 3. Request Statuses
        $stStmt = $pdo->prepare('INSERT INTO request_statuses (id, code, label, badge_description, stage_order, is_terminal) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($legacyData['request_statuses'] as $st) {
            $stStmt->execute([(int) $st['id'], $st['code'], $st['label'], $st['badge_description'], (int) $st['stage_order'], (int) $st['is_terminal']]);
        }

        // 4. D1: USER_ACCOUNT (Staff & Administrators)
        $users = [
            [1, 'admin',  password_hash('Admin@2026', PASSWORD_DEFAULT), 'Clarissa Mendoza', 'admin@smartassist.local', '09171234501', 'Administrator', 1],
            [2, 'marco',  password_hash('Staff@2026', PASSWORD_DEFAULT), 'Marco Santos',     'marco@smartassist.local', '09171234502', 'Staff',         1],
            [3, 'elena',  password_hash('Staff@2026', PASSWORD_DEFAULT), 'Elena Cruz',       'elena@smartassist.local', '09171234503', 'Staff',         1],
            [4, 'carlo',  password_hash('Staff@2026', PASSWORD_DEFAULT), 'Carlo Reyes',      'carlo@smartassist.local', '09171234504', 'Staff',         1],
        ];
        $uStmt = $pdo->prepare('INSERT INTO user_account (user_id, username, password_hash, full_name, email, contact_number, role, is_active, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($users as $u) {
            $uStmt->execute([$u[0], $u[1], $u[2], $u[3], $u[4], $u[5], $u[6], $u[7], '2026-11-20 08:00:00']);
        }

        // 5. D2: PRODUCT_LOCATION
        $statusMap = [
            'available'    => 'Available',
            'low_stock'    => 'Low Stock',
            'out_of_stock' => 'Out of Stock',
        ];
        $pStmt = $pdo->prepare('
            INSERT INTO product_location (
                product_id, sku, product_name, category, category_slug, brand, description,
                price, stock_quantity, low_stock_threshold, availability_status,
                floor_number, floor_label, section, aisle, shelf_height, bin_location, location_note, image_path, is_active
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        foreach ($legacyData['products'] as $p) {
            preg_match('/(\d+)/', (string) $p['floor_label'], $m);
            $floorNum = isset($m[1]) ? (int) $m[1] : 1;
            $avail = $statusMap[$p['availability_status']] ?? 'Available';
            $bin = sprintf('F%d-%s-%02d', $floorNum, strtoupper(substr((string) preg_replace('/[^A-Za-z]/', '', (string) $p['section_label']), 0, 3)), (int) $p['id']);

            $pStmt->execute([
                (int) $p['id'],
                $p['sku'],
                $p['name'],
                $catNameBySlug[$p['category_slug']] ?? 'General',
                $p['category_slug'],
                $p['brand'],
                $p['description'],
                (float) $p['price'],
                (int) $p['stock_quantity'],
                (int) $p['low_stock_threshold'],
                $avail,
                $floorNum,
                $p['floor_label'],
                $p['section_label'],
                $p['aisle_label'],
                $p['shelf_label'],
                $bin,
                $p['location_note'],
                $p['image_path'],
                (int) $p['is_active'],
            ]);
        }

        // 6. D4: RETRIEVAL_BATCH
        $bStmt = $pdo->prepare('INSERT INTO retrieval_batch (batch_id, assigned_staff_id, floor_number, section_summary, handover_location, batch_status, total_requests, created_at, completed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $bStmt->execute([1, 4, 2, 'Appliances & Home', 'Assistance Counter', 'Completed', 1, '2026-12-02 18:22:00', '2026-12-02 18:42:00']);
        $bStmt->execute([2, 2, 2, 'Kitchen Appliances & Household', 'Main Entrance Waiting Area', 'In Progress', 1, '2026-12-02 19:16:00', null]);

        // 7. D3: ASSISTANCE_REQUEST & D3A: REQUEST_ITEM & D5: ML_PREDICTION_ANOMALY
        $reqStatusMap = [
            'pending'      => 'Pending',
            'assigned'     => 'Assigned',
            'in_retrieval' => 'In Retrieval',
            'en_route'     => 'En Route to Customer',
            'delivered'    => 'Delivered',
            'cancelled'    => 'Cancelled',
        ];
        $staffIdByName = [
            'Marco Santos' => 2,
            'Elena Cruz'   => 3,
            'Carlo Reyes'  => 4,
        ];

        $rStmt = $pdo->prepare('
            INSERT INTO assistance_request (
                request_id, request_code, kiosk_id, customer_name, customer_note, submitted_by_staff_id,
                product_id, assigned_staff_id, batch_id, quantity, handover_location, service_point_id,
                status, validation_result, cancellation_reason, submitted_at, updated_at, delivered_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $riStmt = $pdo->prepare('
            INSERT INTO request_item (request_id, product_id, product_name_snapshot, unit_price, quantity, subtotal)
            VALUES (?, ?, ?, ?, ?, ?)
        ');
        $mlStmt = $pdo->prepare('
            INSERT INTO ml_prediction_anomaly (
                request_id, reviewed_by, model_version, priority_class, confidence_score,
                contributing_factors, anomaly_score, anomaly_flag, review_status, cluster_label, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');

        $samples = [
            [
                'id' => 101, 'code' => 'SA-H4WK', 'kiosk_id' => 'kiosk-01', 'customer_name' => 'Lola Rosa',
                'customer_note' => 'Seated near front desk', 'submitted_by_staff_id' => null,
                'assigned_staff_id' => null, 'batch_id' => null, 'sp_id' => 1, 'status' => 'Pending',
                'submitted_at' => date('Y-m-d H:i:s', strtotime('-16 minutes')), 'updated_at' => date('Y-m-d H:i:s', strtotime('-16 minutes')), 'delivered_at' => null,
                'items' => [
                    ['product_id' => 5, 'name' => 'Baby Diapers Large 44s', 'price' => 449.00, 'qty' => 2],
                    ['product_id' => 6, 'name' => 'Baby Lotion 500ml', 'price' => 215.00, 'qty' => 3],
                ],
                'ml' => ['High', 0.9333, 'Waiting time (16 min); 5 items; Floor 2 retrieval', 0.1200, 'Normal', 'Not Required', 'Peak Multi-Item'],
            ],
            [
                'id' => 102, 'code' => 'SA-M8RT', 'kiosk_id' => 'kiosk-02', 'customer_name' => 'Mang Tomas',
                'customer_note' => 'Using wheelchair', 'submitted_by_staff_id' => null,
                'assigned_staff_id' => 2, 'batch_id' => 2, 'sp_id' => 2, 'status' => 'In Retrieval',
                'submitted_at' => date('Y-m-d H:i:s', strtotime('-11 minutes')), 'updated_at' => date('Y-m-d H:i:s', strtotime('-4 minutes')), 'delivered_at' => null,
                'items' => [
                    ['product_id' => 3, 'name' => 'Air Fryer 4L', 'price' => 3299.00, 'qty' => 1],
                    ['product_id' => 11, 'name' => 'Dishwashing Liquid 1L', 'price' => 118.00, 'qty' => 2],
                ],
                'ml' => ['High', 0.8667, 'Waiting time (11 min); Upper floor (Floor 2); 3 items', 0.1450, 'Normal', 'Not Required', 'Appliance & Household'],
            ],
            [
                'id' => 103, 'code' => 'SA-R2EN', 'kiosk_id' => 'kiosk-01', 'customer_name' => null,
                'customer_note' => null, 'submitted_by_staff_id' => null,
                'assigned_staff_id' => 3, 'batch_id' => null, 'sp_id' => 1, 'status' => 'En Route to Customer',
                'submitted_at' => date('Y-m-d H:i:s', strtotime('-9 minutes')), 'updated_at' => date('Y-m-d H:i:s', strtotime('-2 minutes')), 'delivered_at' => null,
                'items' => [
                    ['product_id' => 15, 'name' => 'Jasmine Rice 5kg', 'price' => 295.00, 'qty' => 1],
                    ['product_id' => 13, 'name' => 'Electric Kettle 1.7L', 'price' => 799.00, 'qty' => 1],
                ],
                'ml' => ['Normal', 0.8000, 'Moderate wait (9 min); 2 items', 0.1100, 'Normal', 'Not Required', 'Standard Pantry & Home'],
            ],
            [
                'id' => 104, 'code' => 'SA-D3LV', 'kiosk_id' => 'kiosk-02', 'customer_name' => 'Nanay Belen',
                'customer_note' => null, 'submitted_by_staff_id' => 4,
                'assigned_staff_id' => 4, 'batch_id' => 1, 'sp_id' => 3, 'status' => 'Delivered',
                'submitted_at' => date('Y-m-d H:i:s', strtotime('-45 minutes')), 'updated_at' => date('Y-m-d H:i:s', strtotime('-25 minutes')), 'delivered_at' => date('Y-m-d H:i:s', strtotime('-25 minutes')),
                'items' => [
                    ['product_id' => 8, 'name' => 'Desk Fan 10-Inch', 'price' => 749.00, 'qty' => 1],
                ],
                'ml' => ['Low', 0.8667, 'Single item; short initial wait', 0.0900, 'Normal', 'Not Required', 'Single-Item Quick Pick'],
            ],
            [
                'id' => 105, 'code' => 'SA-F3GR', 'kiosk_id' => 'kiosk-01', 'customer_name' => 'Tatay Ruben',
                'customer_note' => 'Needs assistance with heavy hose', 'submitted_by_staff_id' => null,
                'assigned_staff_id' => null, 'batch_id' => null, 'sp_id' => 1, 'status' => 'Pending',
                'submitted_at' => date('Y-m-d H:i:s', strtotime('-6 minutes')), 'updated_at' => date('Y-m-d H:i:s', strtotime('-6 minutes')), 'delivered_at' => null,
                'items' => [
                    ['product_id' => 16, 'name' => 'Garden Hose 15m with Nozzle', 'price' => 549.00, 'qty' => 1],
                ],
                'ml' => ['Normal', 0.7333, 'Upper floor (Floor 3); 1 item; 6 min wait', 0.1300, 'Normal', 'Not Required', 'Upper-Floor Single Item'],
            ],
            [
                'id' => 106, 'code' => 'SA-F3B2', 'kiosk_id' => 'kiosk-02', 'customer_name' => 'Ate Luz',
                'customer_note' => null, 'submitted_by_staff_id' => null,
                'assigned_staff_id' => null, 'batch_id' => null, 'sp_id' => 1, 'status' => 'Pending',
                'submitted_at' => date('Y-m-d H:i:s', strtotime('-4 minutes')), 'updated_at' => date('Y-m-d H:i:s', strtotime('-4 minutes')), 'delivered_at' => null,
                'items' => [
                    ['product_id' => 4, 'name' => 'Aluminum Step Ladder 4-Step', 'price' => 1899.00, 'qty' => 1],
                ],
                'ml' => ['Normal', 0.7333, 'Upper floor (Floor 3); 2 items; 4 min wait', 0.1050, 'Normal', 'Not Required', 'Upper-Floor Hardware'],
            ],
        ];

        foreach ($samples as $s) {
            $firstProductId = (int) $s['items'][0]['product_id'];
            $totalQty = 0;
            foreach ($s['items'] as $it) {
                $totalQty += (int) $it['qty'];
            }
            $handover = $spById[$s['sp_id']]['name'] ?? 'Service Desk';

            $rStmt->execute([
                $s['id'], $s['code'], $s['kiosk_id'], $s['customer_name'], $s['customer_note'], $s['submitted_by_staff_id'],
                $firstProductId, $s['assigned_staff_id'], $s['batch_id'], $totalQty, $handover, $s['sp_id'],
                $s['status'], 'Valid', null, $s['submitted_at'], $s['updated_at'], $s['delivered_at'],
            ]);

            foreach ($s['items'] as $it) {
                $riStmt->execute([
                    $s['id'],
                    (int) $it['product_id'],
                    $it['name'],
                    (float) $it['price'],
                    (int) $it['qty'],
                    round((float) $it['price'] * (int) $it['qty'], 2),
                ]);
            }

            $ml = $s['ml'];
            $mlStmt->execute([
                $s['id'], null, 'rf-v1.0', $ml[0], $ml[1], $ml[2], $ml[3], $ml[4], $ml[5], $ml[6], $s['submitted_at'],
            ]);
        }

        // 8. D6: AUDIT_LOG
        $aStmt = $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details, created_at) VALUES (?, ?, ?, ?, ?, ?)');
        $aStmt->execute([null, 'Submit Request', 'Request', 101, 'Kiosk request SA-H4WK submitted (2 line items) for Service Desk.', date('Y-m-d H:i:s', strtotime('-16 minutes'))]);
        $aStmt->execute([2,    'Update Status',  'Request', 102, 'Marco Santos moved SA-M8RT to In Retrieval (Batch #2).', date('Y-m-d H:i:s', strtotime('-4 minutes'))]);
        $aStmt->execute([3,    'Update Status',  'Request', 103, 'Elena Cruz moved SA-R2EN to En Route to Customer.', date('Y-m-d H:i:s', strtotime('-2 minutes'))]);
        $aStmt->execute([4,    'Complete Request', 'Request', 104, 'Carlo Reyes marked SA-D3LV as Delivered at Assistance Counter.', date('Y-m-d H:i:s', strtotime('-25 minutes'))]);

        // 9. D7: REPORT
        $repStmt = $pdo->prepare('INSERT INTO report (generated_by, report_type, date_from, date_to, export_format, report_data, generated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $repStmt->execute([
            1,
            'Operational Summary',
            date('Y-m-d', strtotime('-7 days')),
            date('Y-m-d'),
            'CSV',
            json_encode(['total_requests' => 6, 'delivered' => 1, 'active' => 5, 'avg_wait_min' => 9.8]),
            date('Y-m-d H:i:s', strtotime('-1 hour')),
        ]);

        // 10. Staff Help Call sample
        $hcStmt = $pdo->prepare('INSERT INTO staff_help_call (help_code, kiosk_id, service_point_id, topic, customer_note, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $hcStmt->execute(['HL-9K2M', 'kiosk-01', 1, 'Need help finding an item', 'Looking for sugar-free oatmeal on Floor 1', 'open', date('Y-m-d H:i:s', strtotime('-8 minutes'))]);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    seed_smartassist_database();
    echo "Seeded database at " . __DIR__ . DIRECTORY_SEPARATOR . "smartassist.sqlite\n";
}
