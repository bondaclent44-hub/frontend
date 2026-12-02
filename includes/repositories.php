<?php
declare(strict_types=1);

/**
 * SmartAssist Standalone Data Access Layer (PHP Arrays + $_SESSION)
 * Zero MySQL / Zero PDO dependencies.
 * All monetary subtotals and totals are computed strictly on the server in PHP.
 */

function store_data(): array
{
    static $data = null;
    if ($data === null) {
        $data = require dirname(__DIR__) . '/data/products.php';
    }
    return $data;
}

function store_category_by_slug(string $slug): ?array
{
    foreach (store_data()['categories'] as $cat) {
        if ($cat['slug'] === $slug) {
            return $cat;
        }
    }
    return null;
}

function store_status_by_code(string $code): ?array
{
    foreach (store_data()['request_statuses'] as $st) {
        if ($st['code'] === $code) {
            return $st;
        }
    }
    return null;
}

function store_service_point_by_id(int $id): ?array
{
    foreach (store_data()['service_points'] as $sp) {
        if ((int) $sp['id'] === $id) {
            return $sp;
        }
    }
    return null;
}

function store_hydrated_products(): array
{
    $products = [];
    foreach (store_data()['products'] as $p) {
        if ((int) ($p['is_active'] ?? 1) !== 1) {
            continue;
        }
        $cat = store_category_by_slug((string) $p['category_slug']);
        $p['category_id'] = $cat ? (int) $cat['id'] : 0;
        $p['category_name'] = $cat ? (string) $cat['name'] : 'General';
        $products[] = $p;
    }
    return $products;
}

// ---------------------------------------------------------------------------
// Catalog: Categories, Floors, Products
// ---------------------------------------------------------------------------

function repo_get_categories(): array
{
    return store_data()['categories'];
}

function repo_get_floors(): array
{
    $floors = [];
    foreach (store_hydrated_products() as $p) {
        $fl = trim((string) ($p['floor_label'] ?? ''));
        if ($fl !== '') {
            $floors[$fl] = $fl;
        }
    }
    ksort($floors, SORT_NATURAL | SORT_FLAG_CASE);
    return array_values($floors);
}

function repo_get_total_catalog_count(): int
{
    return count(store_hydrated_products());
}

function repo_query_products(array $filters, int $limit = BROWSE_PAGE_SIZE, int $offset = 0): array
{
    $all = store_hydrated_products();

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
    foreach (store_hydrated_products() as $p) {
        if ((int) $p['id'] === $productId) {
            return $p;
        }
    }
    return null;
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
    if ($quantity <= 0 || $quantity > 99) {
        return ['ok' => false, 'message' => 'Quantity must be between 1 and 99.'];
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
    if ($newQuantity > 99) {
        return ['ok' => false, 'message' => 'Maximum quantity per item is 99.'];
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
// Service Points, Requests & Tracking (Sample PHP Arrays + $_SESSION)
// ---------------------------------------------------------------------------

function repo_get_service_points(): array
{
    return store_data()['service_points'];
}

function repo_get_all_request_statuses(): array
{
    return store_data()['request_statuses'];
}

function store_all_requests_map(): array
{
    $combined = [];

    // Sample requests from data/products.php
    foreach (store_data()['sample_requests'] as $code => $req) {
        $combined[strtoupper($code)] = $req;
    }

    // Session-created requests override/append
    foreach (($_SESSION['sa_requests'] ?? []) as $code => $req) {
        $combined[strtoupper($code)] = $req;
    }

    return $combined;
}

function store_hydrate_request(array $req): array
{
    $sp = store_service_point_by_id((int) ($req['service_point_id'] ?? 1)) ?? store_data()['service_points'][0];
    $st = store_status_by_code((string) ($req['status_code'] ?? 'pending')) ?? store_data()['request_statuses'][0];

    $items = $req['items'] ?? [];
    $recalculatedTotal = sum_decimal_amounts(array_column($items, 'subtotal'));

    $req['service_point_name'] = $sp['name'];
    $req['service_point_floor'] = $sp['floor_label'];
    $req['status_code'] = $st['code'];
    $req['status_label'] = $st['label'];
    $req['badge_description'] = $st['badge_description'];
    $req['stage_order'] = (int) $st['stage_order'];
    $req['is_terminal'] = (int) $st['is_terminal'];
    $req['total_amount'] = $recalculatedTotal;
    $req['recalculated_total'] = $recalculatedTotal;
    $req['total_items'] = array_sum(array_map(static fn($i) => (int) ($i['quantity'] ?? 0), $items));
    $req['requests_ahead'] = (int) ($req['requests_ahead'] ?? 0);

    return $req;
}

function repo_count_active_requests(): int
{
    $count = 0;
    foreach (store_all_requests_map() as $req) {
        $h = store_hydrate_request($req);
        if ((int) $h['is_terminal'] === 0) {
            $count++;
        }
    }
    return $count;
}

function repo_list_active_requests(int $limit = 50): array
{
    $active = [];
    foreach (store_all_requests_map() as $req) {
        $h = store_hydrate_request($req);
        if ((int) $h['is_terminal'] === 0) {
            $active[] = $h;
        }
    }

    usort($active, static fn(array $a, array $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));
    return array_slice($active, 0, max(1, min(100, $limit)));
}

function repo_generate_unique_session_code(array $existingKeys, string $prefix = 'SA-'): string
{
    $alphabet = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
    $maxIdx = strlen($alphabet) - 1;

    for ($attempt = 0; $attempt < 25; $attempt++) {
        $suffix = '';
        for ($i = 0; $i < 4; $i++) {
            $suffix .= $alphabet[random_int(0, $maxIdx)];
        }
        $code = $prefix . $suffix;
        if (!isset($existingKeys[$code])) {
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
    ?string $customerNote = null
): array {
    if (trim($submissionToken) === '') {
        return ['ok' => false, 'message' => 'Missing submission token. Please try again.'];
    }

    // Duplicate submission guard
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

    $basket = repo_get_basket_summary($sessionToken);
    if (empty($basket['items'])) {
        return ['ok' => false, 'message' => 'Your basket is empty. Please add at least one product first.'];
    }
    if ($basket['has_issues']) {
        return ['ok' => false, 'message' => implode(' ', $basket['issues'])];
    }

    $validatedItems = [];
    $subtotals = [];
    foreach ($basket['items'] as $item) {
        $unitPrice = centavos_to_decimal(decimal_to_centavos($item['price']));
        $qty = (int) $item['quantity'];
        $subtotal = calculate_line_subtotal($unitPrice, $qty);
        $subtotals[] = $subtotal;

        $validatedItems[] = [
            'product_id'            => (int) $item['product_id'],
            'product_name_snapshot' => (string) $item['name'],
            'unit_price'            => $unitPrice,
            'quantity'              => $qty,
            'subtotal'              => $subtotal,
        ];
    }

    $totalAmount = sum_decimal_amounts($subtotals);
    $allRequests = store_all_requests_map();
    $requestCode = repo_generate_unique_session_code($allRequests, 'SA-');
    $now = date('Y-m-d H:i:s');
    $activeAhead = repo_count_active_requests();

    $cleanName = $customerName !== null ? trim($customerName) : '';
    $cleanNote = $customerNote !== null ? trim($customerNote) : '';

    $_SESSION['sa_requests'][$requestCode] = [
        'id'                  => count($allRequests) + 101,
        'request_code'        => $requestCode,
        'session_token'       => $sessionToken,
        'service_point_id'    => $servicePointId,
        'status_code'         => 'pending',
        'assigned_staff_name' => null,
        'customer_name'       => $cleanName !== '' ? mb_substr($cleanName, 0, 100) : null,
        'customer_note'       => $cleanNote !== '' ? mb_substr($cleanNote, 0, 255) : null,
        'created_at'          => $now,
        'updated_at'          => $now,
        'requests_ahead'      => $activeAhead,
        'items'               => $validatedItems,
    ];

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

    $all = store_all_requests_map();
    if (!isset($all[$code])) {
        return null;
    }

    return store_hydrate_request($all[$code]);
}

// ---------------------------------------------------------------------------
// Staff Help Calls (Stored in $_SESSION['sa_help_calls'])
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

    $existing = [];
    foreach (($_SESSION['sa_help_calls'] ?? []) as $c) {
        $existing[$c['help_code']] = true;
    }
    $helpCode = repo_generate_unique_session_code($existing, 'HL-');
    $cleanNote = $note !== null ? trim($note) : '';

    $record = [
        'help_code'          => $helpCode,
        'session_token'      => $sessionToken,
        'service_point_id'   => $servicePointId,
        'service_point_name' => $sp['name'],
        'topic'              => mb_substr($topic, 0, 120),
        'customer_note'      => $cleanNote !== '' ? mb_substr($cleanNote, 0, 255) : null,
        'status'             => 'open',
        'created_at'         => date('Y-m-d H:i:s'),
    ];

    array_unshift($_SESSION['sa_help_calls'], $record);

    return [
        'ok'                 => true,
        'help_code'          => $helpCode,
        'service_point_name' => $sp['name'],
        'message'            => "Help call {$helpCode} has been logged for {$sp['name']}.",
    ];
}

function repo_get_recent_help_calls(string $sessionToken, int $limit = 5): array
{
    $calls = $_SESSION['sa_help_calls'] ?? [];
    if (!is_array($calls)) {
        return [];
    }
    return array_slice($calls, 0, max(1, min(20, $limit)));
}
