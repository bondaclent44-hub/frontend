<?php
declare(strict_types=1);

/**
 * SmartAssist SQLite-Backed Data Access Layer
 * Backed by database/smartassist.sqlite with ValidationEngine, RandomForestPriority,
 * and BatchingEngine integration.
 */

function map_db_product(array $row): array
{
    $availMap = [
        'Available'    => 'available',
        'Low Stock'    => 'low_stock',
        'Out of Stock' => 'out_of_stock',
    ];

    return [
        'id'                  => (int) $row['product_id'],
        'product_id'          => (int) $row['product_id'],
        'sku'                 => (string) $row['sku'],
        'category_slug'       => (string) $row['category_slug'],
        'category_name'       => (string) $row['category'],
        'brand'               => $row['brand'],
        'name'                => (string) $row['product_name'],
        'description'         => $row['description'],
        'price'               => number_format((float) $row['price'], 2, '.', ''),
        'stock_quantity'      => (int) $row['stock_quantity'],
        'low_stock_threshold' => (int) $row['low_stock_threshold'],
        'availability_status' => $availMap[$row['availability_status']] ?? 'available',
        'floor_number'        => (int) $row['floor_number'],
        'floor_label'         => (string) $row['floor_label'],
        'section_label'       => (string) $row['section'],
        'aisle_label'         => (string) ($row['aisle'] ?? ''),
        'shelf_label'         => (string) ($row['shelf_height'] ?? ''),
        'bin_location'        => (string) ($row['bin_location'] ?? ''),
        'location_note'       => $row['location_note'],
        'image_path'          => $row['image_path'],
        'is_active'           => (int) $row['is_active'],
    ];
}

function store_status_by_label(string $label): ?array
{
    $stmt = db()->prepare('SELECT * FROM request_statuses WHERE LOWER(label) = LOWER(?) OR LOWER(code) = LOWER(?) LIMIT 1');
    $stmt->execute([$label, $label]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function store_service_point_by_id(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM service_points WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

// ---------------------------------------------------------------------------
// Catalog: Categories, Floors, Products
// ---------------------------------------------------------------------------

function repo_get_categories(): array
{
    return db()->query('SELECT * FROM categories ORDER BY sort_order ASC, id ASC')->fetchAll();
}

function repo_get_floors(): array
{
    $rows = db()->query('SELECT DISTINCT floor_label FROM product_location WHERE is_active = 1 ORDER BY floor_number ASC')->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_filter(array_map('strval', $rows)));
}

function repo_get_total_catalog_count(): int
{
    return (int) db()->query('SELECT COUNT(*) FROM product_location WHERE is_active = 1')->fetchColumn();
}

function repo_query_products(array $filters, int $limit = BROWSE_PAGE_SIZE, int $offset = 0): array
{
    $allRows = db()->query('SELECT * FROM product_location WHERE is_active = 1')->fetchAll();
    $all = array_map('map_db_product', $allRows);

    $search = strtolower(trim((string) ($filters['q'] ?? '')));
    $categorySlug = trim((string) ($filters['category'] ?? 'all'));
    $floor = trim((string) ($filters['floor'] ?? 'all'));
    $availability = trim((string) ($filters['availability'] ?? 'all'));
    $sort = trim((string) ($filters['sort'] ?? 'name_asc'));

    $filtered = array_values(array_filter($all, static function (array $p) use ($search, $categorySlug, $floor, $availability): bool {
        if ($search !== '') {
            $haystack = strtolower(implode(' ', [
                (string) ($p['name'] ?? ''),
                (string) ($p['brand'] ?? ''),
                (string) ($p['description'] ?? ''),
                (string) ($p['section_label'] ?? ''),
                (string) ($p['sku'] ?? ''),
                (string) ($p['category_name'] ?? ''),
            ]));
            if (!str_contains($haystack, $search)) {
                return false;
            }
        }

        if ($categorySlug !== '' && $categorySlug !== 'all' && $p['category_slug'] !== $categorySlug) {
            return false;
        }

        if ($floor !== '' && $floor !== 'all' && $p['floor_label'] !== $floor) {
            return false;
        }

        $effAvail = effective_availability($p);
        if ($availability === 'available' && $effAvail !== 'available') {
            return false;
        }
        if ($availability === 'low_stock' && $effAvail !== 'low_stock') {
            return false;
        }
        if ($availability === 'out_of_stock' && $effAvail !== 'out_of_stock') {
            return false;
        }
        if ($availability === 'in_stock' && $effAvail === 'out_of_stock') {
            return false;
        }

        return true;
    }));

    usort($filtered, static function (array $a, array $b) use ($sort): int {
        $availRank = static function (array $p): int {
            return match (effective_availability($p)) {
                'available' => 0,
                'low_stock' => 1,
                default     => 2,
            };
        };

        return match ($sort) {
            'name_desc'    => strcasecmp($b['name'], $a['name']) ?: ($b['id'] <=> $a['id']),
            'price_asc'    => (decimal_to_centavos($a['price']) <=> decimal_to_centavos($b['price'])) ?: strcasecmp($a['name'], $b['name']),
            'price_desc'   => (decimal_to_centavos($b['price']) <=> decimal_to_centavos($a['price'])) ?: strcasecmp($a['name'], $b['name']),
            'availability' => ($availRank($a) <=> $availRank($b)) ?: strcasecmp($a['name'], $b['name']),
            default        => strcasecmp($a['name'], $b['name']) ?: ($a['id'] <=> $b['id']),
        };
    });

    $totalFiltered = count($filtered);
    $limit = max(1, min(100, $limit));
    $offset = max(0, $offset);
    $slice = array_slice($filtered, $offset, $limit);

    return [
        'items'          => $slice,
        'total_filtered' => $totalFiltered,
        'has_more'       => ($offset + count($slice)) < $totalFiltered,
    ];
}

function repo_get_product_by_id(int $productId): ?array
{
    if ($productId <= 0) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM product_location WHERE product_id = ? AND is_active = 1 LIMIT 1');
    $stmt->execute([$productId]);
    $row = $stmt->fetch();
    return $row ? map_db_product($row) : null;
}

// ---------------------------------------------------------------------------
// Basket Management (Stored in $_SESSION['sa_basket'])
// ---------------------------------------------------------------------------

function repo_get_basket_summary(string $sessionToken): array
{
    $rawBasket = $_SESSION['sa_basket'] ?? [];
    if (!is_array($rawBasket) || empty($rawBasket)) {
        return [
            'basket_id'    => $sessionToken,
            'items'        => [],
            'item_count'   => 0,
            'line_count'   => 0,
            'total_amount' => '0.00',
            'has_issues'   => false,
            'issues'       => [],
        ];
    }

    $items = [];
    $subtotals = [];
    $totalQty = 0;
    $issues = [];

    foreach ($rawBasket as $productId => $qtyRaw) {
        $product = repo_get_product_by_id((int) $productId);
        if ($product === null) {
            continue;
        }

        $qty = (int) $qtyRaw;
        $avail = effective_availability($product);
        $stock = (int) $product['stock_quantity'];
        $subtotal = calculate_line_subtotal($product['price'], $qty);

        $itemIssue = null;
        if ($avail === 'out_of_stock' || $stock <= 0) {
            $itemIssue = 'This product is currently unavailable. Please remove it before submitting.';
        } elseif ($qty > $stock) {
            $itemIssue = "Only {$stock} available in stock. Please reduce the quantity.";
        } elseif ($qty > ValidationEngine::MAX_QTY_PER_ITEM) {
            $itemIssue = 'Maximum ' . ValidationEngine::MAX_QTY_PER_ITEM . ' units per item.';
        }

        if ($itemIssue !== null) {
            $issues[] = $product['name'] . ': ' . $itemIssue;
        }

        $product['product_id'] = (int) $product['id'];
        $product['quantity'] = $qty;
        $product['effective_availability'] = $avail;
        $product['subtotal'] = $subtotal;
        $product['issue'] = $itemIssue;

        $items[] = $product;
        $subtotals[] = $subtotal;
        $totalQty += $qty;
    }

    return [
        'basket_id'    => $sessionToken,
        'items'        => $items,
        'item_count'   => $totalQty,
        'line_count'   => count($items),
        'total_amount' => sum_decimal_amounts($subtotals),
        'has_issues'   => !empty($issues),
        'issues'       => $issues,
    ];
}

function repo_get_basket_item_count(string $sessionToken): int
{
    $rawBasket = $_SESSION['sa_basket'] ?? [];
    if (!is_array($rawBasket)) {
        return 0;
    }
    $sum = 0;
    foreach ($rawBasket as $qty) {
        $sum += max(0, (int) $qty);
    }
    return $sum;
}

function repo_basket_add(string $sessionToken, int $productId, int $quantity = 1): array
{
    if ($productId <= 0) {
        return ['ok' => false, 'message' => 'Invalid product selected.'];
    }
    if ($quantity <= 0 || $quantity > ValidationEngine::MAX_QTY_PER_ITEM) {
        return ['ok' => false, 'message' => 'Quantity must be between 1 and ' . ValidationEngine::MAX_QTY_PER_ITEM . '.'];
    }

    $product = repo_get_product_by_id($productId);
    if ($product === null) {
        return ['ok' => false, 'message' => 'The selected product could not be found.'];
    }

    if (!is_product_purchasable($product)) {
        return ['ok' => false, 'message' => 'This product is currently unavailable and cannot be added to your basket.'];
    }

    $stock = (int) $product['stock_quantity'];
    $currentQty = (int) ($_SESSION['sa_basket'][$productId] ?? 0);
    $newQty = $currentQty + $quantity;

    if ($newQty > $stock) {
        return [
            'ok'      => false,
            'message' => "Cannot add {$quantity} more. Only {$stock} available for {$product['name']}.",
        ];
    }
    if ($newQty > ValidationEngine::MAX_QTY_PER_ITEM) {
        return [
            'ok'      => false,
            'message' => 'Maximum ' . ValidationEngine::MAX_QTY_PER_ITEM . " units per item allowed for {$product['name']}.",
        ];
    }

    $_SESSION['sa_basket'][$productId] = $newQty;

    return [
        'ok'      => true,
        'message' => "Added {$product['name']} to your basket.",
        'basket'  => repo_get_basket_summary($sessionToken),
    ];
}

function repo_basket_update_quantity(string $sessionToken, int $productId, int $newQuantity): array
{
    if ($productId <= 0) {
        return ['ok' => false, 'message' => 'Invalid product.'];
    }
    if ($newQuantity <= 0) {
        return ['ok' => false, 'message' => 'Quantity must be at least 1. Use Remove to delete an item.'];
    }
    if ($newQuantity > ValidationEngine::MAX_QTY_PER_ITEM) {
        return ['ok' => false, 'message' => 'Maximum quantity per item is ' . ValidationEngine::MAX_QTY_PER_ITEM . '.'];
    }

    if (!isset($_SESSION['sa_basket'][$productId])) {
        return ['ok' => false, 'message' => 'Item not found in your basket.'];
    }

    $product = repo_get_product_by_id($productId);
    if ($product === null || !is_product_purchasable($product)) {
        return ['ok' => false, 'message' => 'This product is no longer available. Please remove it from your basket.'];
    }

    $stock = (int) $product['stock_quantity'];
    if ($newQuantity > $stock) {
        return [
            'ok'      => false,
            'message' => "Only {$stock} available in stock for {$product['name']}.",
        ];
    }

    $_SESSION['sa_basket'][$productId] = $newQuantity;

    return [
        'ok'      => true,
        'message' => 'Basket quantity updated.',
        'basket'  => repo_get_basket_summary($sessionToken),
    ];
}

function repo_basket_remove(string $sessionToken, int $productId): array
{
    unset($_SESSION['sa_basket'][$productId]);

    return [
        'ok'      => true,
        'message' => 'Item removed from basket.',
        'basket'  => repo_get_basket_summary($sessionToken),
    ];
}

function repo_basket_clear(string $sessionToken): array
{
    $_SESSION['sa_basket'] = [];

    return [
        'ok'      => true,
        'message' => 'Basket cleared.',
        'basket'  => repo_get_basket_summary($sessionToken),
    ];
}

// ---------------------------------------------------------------------------
// Service Points, Requests & Tracking (SQLite-backed)
// ---------------------------------------------------------------------------

function repo_get_service_points(): array
{
    return db()->query('SELECT * FROM service_points ORDER BY sort_order ASC, id ASC')->fetchAll();
}

function repo_get_all_request_statuses(): array
{
    return db()->query('SELECT * FROM request_statuses ORDER BY stage_order ASC')->fetchAll();
}

/**
 * Batch-hydrate request rows in O(N) time with O(1) SQL round-trips (eliminates N+1 queries).
 */
function store_hydrate_requests_batch(array $rows): array
{
    if (empty($rows)) {
        return [];
    }

    $pdo = db();
    $reqIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['request_id'], $rows)));
    $placeholders = implode(',', array_fill(0, count($reqIds), '?'));

    // 1. Lookup maps in O(1)
    $spMap = [];
    foreach (repo_get_service_points() as $sp) {
        $spMap[(int) $sp['id']] = $sp;
    }
    $stMap = [];
    foreach (repo_get_all_request_statuses() as $st) {
        $stMap[strtolower((string) $st['label'])] = $st;
        $stMap[strtolower((string) $st['code'])] = $st;
    }
    $staffMap = [];
    foreach ($pdo->query('SELECT user_id, full_name FROM user_account')->fetchAll() as $u) {
        $staffMap[(int) $u['user_id']] = (string) $u['full_name'];
    }

    // 2. Batch-fetch items for all requests
    $itemStmt = $pdo->prepare("
        SELECT ri.*, pl.floor_label, pl.section, pl.aisle, pl.shelf_height, pl.bin_location
        FROM request_item ri
        LEFT JOIN product_location pl ON pl.product_id = ri.product_id
        WHERE ri.request_id IN ({$placeholders})
    ");
    $itemStmt->execute($reqIds);
    $itemsByReq = [];
    foreach ($itemStmt->fetchAll() as $it) {
        $rid = (int) $it['request_id'];
        $itemsByReq[$rid][] = [
            'product_id'            => (int) $it['product_id'],
            'product_name_snapshot' => (string) $it['product_name_snapshot'],
            'unit_price'            => number_format((float) $it['unit_price'], 2, '.', ''),
            'quantity'              => (int) $it['quantity'],
            'subtotal'              => number_format((float) $it['subtotal'], 2, '.', ''),
            'floor_label'           => (string) ($it['floor_label'] ?? ''),
            'section'               => (string) ($it['section'] ?? ''),
            'aisle'                 => (string) ($it['aisle'] ?? ''),
            'shelf_height'          => (string) ($it['shelf_height'] ?? ''),
            'bin_location'          => (string) ($it['bin_location'] ?? ''),
        ];
    }

    // 3. Batch-fetch latest ML prediction per request
    $mlStmt = $pdo->prepare("
        SELECT ml.* FROM ml_prediction_anomaly ml
        WHERE ml.request_id IN ({$placeholders})
        ORDER BY ml.ml_record_id ASC
    ");
    $mlStmt->execute($reqIds);
    $mlByReq = [];
    foreach ($mlStmt->fetchAll() as $m) {
        $mlByReq[(int) $m['request_id']] = $m; // last write wins = latest ml_record_id
    }

    // 4. Active queue timestamps for O(N) requests_ahead calculation
    $activeTimes = $pdo->query("
        SELECT submitted_at FROM assistance_request
        WHERE status NOT IN ('Delivered', 'Cancelled')
        ORDER BY submitted_at ASC
    ")->fetchAll(PDO::FETCH_COLUMN);

    $hydrated = [];
    foreach ($rows as $row) {
        $reqId = (int) $row['request_id'];
        $sp = $spMap[(int) $row['service_point_id']]
            ?? ['id' => 1, 'name' => (string) $row['handover_location'], 'floor_label' => 'Ground Floor'];
        $st = $stMap[strtolower((string) $row['status'])]
            ?? ['code' => 'pending', 'label' => (string) $row['status'], 'badge_description' => (string) $row['status'], 'stage_order' => 1, 'is_terminal' => 0];

        $items = $itemsByReq[$reqId] ?? [];
        $ml = $mlByReq[$reqId] ?? null;
        $staffName = !empty($row['assigned_staff_id']) ? ($staffMap[(int) $row['assigned_staff_id']] ?? null) : null;

        $requestsAhead = 0;
        if ((int) $st['is_terminal'] === 0 && $row['status'] !== 'Cancelled') {
            foreach ($activeTimes as $ts) {
                if ((string) $ts < (string) $row['submitted_at']) {
                    $requestsAhead++;
                } else {
                    break;
                }
            }
        }

        $recalculatedTotal = sum_decimal_amounts(array_column($items, 'subtotal'));

        $hydrated[] = [
            'id'                   => $reqId,
            'request_id'           => $reqId,
            'request_code'         => (string) $row['request_code'],
            'kiosk_id'             => (string) $row['kiosk_id'],
            'session_token'        => (string) $row['kiosk_id'],
            'service_point_id'     => (int) $row['service_point_id'],
            'service_point_name'   => $sp['name'],
            'service_point_floor'  => $sp['floor_label'],
            'status'               => (string) $row['status'],
            'status_code'          => (string) $st['code'],
            'status_label'         => (string) $st['label'],
            'badge_description'    => (string) $st['badge_description'],
            'stage_order'          => (int) $st['stage_order'],
            'is_terminal'          => (int) $st['is_terminal'],
            'assigned_staff_id'    => $row['assigned_staff_id'] ? (int) $row['assigned_staff_id'] : null,
            'assigned_staff_name'  => $staffName,
            'batch_id'             => $row['batch_id'] ? (int) $row['batch_id'] : null,
            'customer_name'        => $row['customer_name'],
            'customer_note'        => $row['customer_note'],
            'cancellation_reason'  => $row['cancellation_reason'],
            'created_at'           => (string) $row['submitted_at'],
            'updated_at'           => (string) ($row['updated_at'] ?? $row['submitted_at']),
            'delivered_at'         => $row['delivered_at'],
            'requests_ahead'       => $requestsAhead,
            'total_amount'         => $recalculatedTotal,
            'recalculated_total'   => $recalculatedTotal,
            'total_items'          => array_sum(array_map(static fn ($i) => (int) ($i['quantity'] ?? 0), $items)),
            'items'                => $items,
            'priority_class'       => $ml ? (string) $ml['priority_class'] : 'Normal',
            'confidence_score'     => $ml ? (float) $ml['confidence_score'] : 0.75,
            'contributing_factors' => $ml ? (string) ($ml['contributing_factors'] ?? '') : '',
        ];
    }

    return $hydrated;
}

function store_hydrate_request_row(array $row): array
{
    return store_hydrate_requests_batch([$row])[0];
}

function repo_count_active_requests(): int
{
    return (int) db()->query("SELECT COUNT(*) FROM assistance_request WHERE status NOT IN ('Delivered', 'Cancelled')")->fetchColumn();
}

function repo_list_active_requests(int $limit = 50): array
{
    $limit = max(1, min(100, $limit));
    $stmt = db()->prepare("
        SELECT * FROM assistance_request
        WHERE status NOT IN ('Delivered', 'Cancelled')
        ORDER BY submitted_at DESC, request_id DESC
        LIMIT ?
    ");
    $stmt->execute([$limit]);
    return store_hydrate_requests_batch($stmt->fetchAll());
}

function repo_generate_unique_code(string $table, string $column, string $prefix = 'SA-'): string
{
    $alphabet = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
    $maxIdx = strlen($alphabet) - 1;
    $stmt = db()->prepare("SELECT 1 FROM {$table} WHERE {$column} = ? LIMIT 1");

    for ($attempt = 0; $attempt < 25; $attempt++) {
        $suffix = '';
        for ($i = 0; $i < 4; $i++) {
            $suffix .= $alphabet[random_int(0, $maxIdx)];
        }
        $code = $prefix . $suffix;
        $stmt->execute([$code]);
        if (!$stmt->fetchColumn()) {
            return $code;
        }
    }

    return $prefix . strtoupper(bin2hex(random_bytes(3)));
}

function repo_submit_request(
    string $sessionToken,
    int $servicePointId,
    string $submissionToken,
    ?string $customerName = null,
    ?string $customerNote = null,
    ?int $submittedByStaffId = null
): array {
    if (trim($submissionToken) === '') {
        return ['ok' => false, 'message' => 'Missing submission token. Please try again.'];
    }

    $pdo = db();

    // Database-level Idempotency check via UNIQUE INDEX (O(log N) B-Tree lookup)
    $idemStmt = $pdo->prepare('SELECT request_code FROM assistance_request WHERE idempotency_key = ? LIMIT 1');
    $idemStmt->execute([$submissionToken]);
    $existingCode = $idemStmt->fetchColumn();
    if ($existingCode) {
        $_SESSION['sa_submission_tokens'][$submissionToken] = (string) $existingCode;
        return [
            'ok'           => true,
            'duplicate'    => true,
            'request_code' => (string) $existingCode,
            'message'      => 'Your request was already submitted.',
        ];
    }

    if (isset($_SESSION['sa_submission_tokens'][$submissionToken])) {
        return [
            'ok'           => true,
            'duplicate'    => true,
            'request_code' => (string) $_SESSION['sa_submission_tokens'][$submissionToken],
            'message'      => 'Your request was already submitted.',
        ];
    }

    $sp = store_service_point_by_id($servicePointId);
    if ($sp === null) {
        return ['ok' => false, 'message' => 'Please select a valid handover point.'];
    }

    $pdo = db();

    $basket = repo_get_basket_summary($sessionToken);

    // Run deterministic Rule-Based Validation Engine (Objective 3)
    $validation = ValidationEngine::validate(
        $pdo,
        $sessionToken,
        $basket['items'],
        $servicePointId,
        $submittedByStaffId !== null
    );
    if (!$validation['ok']) {
        return [
            'ok'      => false,
            'rule'    => $validation['rule'],
            'message' => $validation['message'],
        ];
    }

    $validatedItems = [];
    $subtotals = [];
    $totalQty = 0;
    foreach ($basket['items'] as $item) {
        $unitPrice = centavos_to_decimal(decimal_to_centavos($item['price']));
        $qty = (int) $item['quantity'];
        $subtotal = calculate_line_subtotal($unitPrice, $qty);
        $subtotals[] = $subtotal;
        $totalQty += $qty;

        $validatedItems[] = [
            'product_id'            => (int) $item['product_id'],
            'product_name_snapshot' => (string) $item['name'],
            'unit_price'            => $unitPrice,
            'quantity'              => $qty,
            'subtotal'              => $subtotal,
        ];
    }

    $totalAmount = sum_decimal_amounts($subtotals);
    $requestCode = repo_generate_unique_code('assistance_request', 'request_code', 'SA-');
    $now = date('Y-m-d H:i:s');
    $cleanName = $customerName !== null ? trim($customerName) : '';
    $cleanNote = $customerNote !== null ? trim($customerNote) : '';
    $primaryProductId = (int) $validatedItems[0]['product_id'];

    $pdo->beginTransaction();
    try {
        $rStmt = $pdo->prepare("
            INSERT INTO assistance_request (
                request_code, idempotency_key, kiosk_id, customer_name, customer_note, submitted_by_staff_id,
                product_id, quantity, handover_location, service_point_id,
                status, status_id, validation_result, submitted_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending', 1, 'Valid', ?, ?)
        ");
        $rStmt->execute([
            $requestCode,
            $submissionToken,
            $sessionToken,
            $cleanName !== '' ? mb_substr($cleanName, 0, 60) : null,
            $cleanNote !== '' ? mb_substr($cleanNote, 0, 255) : null,
            $submittedByStaffId,
            $primaryProductId,
            $totalQty,
            (string) $sp['name'],
            $servicePointId,
            $now,
            $now,
        ]);
        $requestId = (int) $pdo->lastInsertId();

        $riStmt = $pdo->prepare('
            INSERT INTO request_item (request_id, product_id, product_name_snapshot, unit_price, quantity, subtotal)
            VALUES (?, ?, ?, ?, ?, ?)
        ');
        $stockUpdStmt = $pdo->prepare("
            UPDATE product_location
            SET stock_quantity = CASE WHEN stock_quantity >= ? THEN stock_quantity - ? ELSE 0 END,
                availability_status = CASE
                    WHEN (stock_quantity - ?) <= 0 THEN 'Out of Stock'
                    WHEN (stock_quantity - ?) <= low_stock_threshold THEN 'Low Stock'
                    ELSE 'Available'
                END
            WHERE product_id = ?
        ");
        foreach ($validatedItems as $vi) {
            $riStmt->execute([
                $requestId,
                $vi['product_id'],
                $vi['product_name_snapshot'],
                (float) $vi['unit_price'],
                $vi['quantity'],
                (float) $vi['subtotal'],
            ]);
            $stockUpdStmt->execute([
                $vi['quantity'],
                $vi['quantity'],
                $vi['quantity'],
                $vi['quantity'],
                $vi['product_id'],
            ]);
        }

        // Run Random Forest Priority Recommendation (Objective 5)
        $features = RandomForestPriority::extractFeaturesFromDb($pdo, [
            'request_id'   => $requestId,
            'submitted_at' => $now,
        ]);
        $prediction = RandomForestPriority::predict($features);

        $mlStmt = $pdo->prepare("
            INSERT INTO ml_prediction_anomaly (
                request_id, model_version, priority_class, confidence_score, contributing_factors,
                anomaly_score, anomaly_flag, review_status, cluster_label, created_at
            ) VALUES (?, ?, ?, ?, ?, 0.1000, 'Normal', 'Not Required', ?, ?)
        ");
        $mlStmt->execute([
            $requestId,
            RandomForestPriority::MODEL_VERSION,
            $prediction['priority_class'],
            $prediction['confidence_score'],
            $prediction['contributing_factors'],
            'Floor ' . $features['floor_number'] . ' Standard',
            $now,
        ]);

        // Audit Log (D6)
        $aStmt = $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details, created_at) VALUES (?, ?, ?, ?, ?, ?)');
        $aStmt->execute([
            $submittedByStaffId,
            $submittedByStaffId ? 'Staff Assisted Request' : 'Submit Request',
            'Request',
            $requestId,
            "Request {$requestCode} submitted ({$totalQty} items) for {$sp['name']}; RF Priority: {$prediction['priority_class']} ({$prediction['confidence_score']})",
            $now,
        ]);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return ['ok' => false, 'message' => 'Could not save your request. Please ask a staff member for help.'];
    }

    $_SESSION['sa_submission_tokens'][$submissionToken] = $requestCode;
    $_SESSION['sa_basket'] = [];

    return [
        'ok'           => true,
        'duplicate'    => false,
        'request_code' => $requestCode,
        'total_amount' => $totalAmount,
        'message'      => 'Your request has been submitted.',
    ];
}

function repo_get_request_by_code(string $rawCode): ?array
{
    $code = strtoupper(trim($rawCode));
    if ($code === '') {
        return null;
    }

    $stmt = db()->prepare('SELECT * FROM assistance_request WHERE UPPER(request_code) = ? LIMIT 1');
    $stmt->execute([$code]);
    $row = $stmt->fetch();
    return $row ? store_hydrate_request_row($row) : null;
}

// ---------------------------------------------------------------------------
// Staff Help Calls (SQLite-backed)
// ---------------------------------------------------------------------------

function repo_create_staff_help_request(
    string $sessionToken,
    int $servicePointId,
    string $topic,
    ?string $note = null
): array {
    $topic = trim($topic);
    if ($topic === '') {
        return ['ok' => false, 'message' => 'Please select what you need help with.'];
    }

    $sp = store_service_point_by_id($servicePointId);
    if ($sp === null) {
        return ['ok' => false, 'message' => 'Please select a valid assistance location.'];
    }

    $helpCode = repo_generate_unique_code('staff_help_call', 'help_code', 'HL-');
    $cleanNote = $note !== null ? trim($note) : '';
    $now = date('Y-m-d H:i:s');

    $pdo = db();
    $stmt = $pdo->prepare("INSERT INTO staff_help_call (help_code, kiosk_id, service_point_id, topic, customer_note, status, created_at) VALUES (?, ?, ?, ?, ?, 'open', ?)");
    $stmt->execute([
        $helpCode,
        $sessionToken,
        $servicePointId,
        mb_substr($topic, 0, 120),
        $cleanNote !== '' ? mb_substr($cleanNote, 0, 255) : null,
        $now,
    ]);
    $helpId = (int) $pdo->lastInsertId();

    $aStmt = $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details, created_at) VALUES (NULL, ?, ?, ?, ?, ?)');
    $aStmt->execute(['Staff Help Call', 'HelpCall', $helpId, "Help call {$helpCode} logged at {$sp['name']}: {$topic}", $now]);

    return [
        'ok'                 => true,
        'help_code'          => $helpCode,
        'service_point_name' => $sp['name'],
        'message'            => "Help call {$helpCode} has been logged for {$sp['name']}.",
    ];
}

function repo_get_recent_help_calls(string $sessionToken, int $limit = 5): array
{
    $limit = max(1, min(20, $limit));
    $stmt = db()->prepare('
        SELECT hc.*, sp.name AS service_point_name
        FROM staff_help_call hc
        JOIN service_points sp ON sp.id = hc.service_point_id
        ORDER BY hc.created_at DESC, hc.help_id DESC
        LIMIT ?
    ');
    $stmt->execute([$limit]);
    return $stmt->fetchAll();
}
