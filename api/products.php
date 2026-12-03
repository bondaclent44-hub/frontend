<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=UTF-8');

if (!rate_limit_check('api_products', 60, 60)) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'message' => 'Too many requests. Please slow down.']);
    exit;
}

try {
    // Single product details lookup
    if (isset($_GET['id'])) {
        $productId = (int) $_GET['id'];
        $product = repo_get_product_by_id($productId);
        if ($product === null) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'message' => 'Product not found.']);
            exit;
        }
        $avail = effective_availability($product);
        echo json_encode([
            'ok'      => true,
            'product' => [
                'id'                   => (int) $product['id'],
                'sku'                  => $product['sku'],
                'brand'                => $product['brand'],
                'name'                 => $product['name'],
                'description'          => $product['description'],
                'category_name'        => $product['category_name'],
                'category_slug'        => $product['category_slug'],
                'price'                => $product['price'],
                'price_formatted'      => format_peso($product['price']),
                'stock_quantity'       => (int) $product['stock_quantity'],
                'availability'         => $avail,
                'availability_label'   => availability_label($avail),
                'purchasable'          => is_product_purchasable($product),
                'floor_label'          => $product['floor_label'],
                'section_label'        => $product['section_label'],
                'aisle_label'          => $product['aisle_label'],
                'shelf_label'          => $product['shelf_label'],
                'location_note'        => $product['location_note'],
                'image_url'            => resolve_product_image($product['image_path']),
            ],
        ]);
        exit;
    }

    $filters = [
        'q'            => (string) ($_GET['q'] ?? ''),
        'category'     => (string) ($_GET['category'] ?? 'all'),
        'floor'        => (string) ($_GET['floor'] ?? 'all'),
        'availability' => (string) ($_GET['availability'] ?? 'all'),
        'sort'         => (string) ($_GET['sort'] ?? 'name_asc'),
    ];

    $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : BROWSE_PAGE_SIZE;
    $offset = isset($_GET['offset']) ? (int) $_GET['offset'] : 0;

    $result = repo_query_products($filters, $limit, $offset);
    $totalCatalog = repo_get_total_catalog_count();

    // Render HTML for each product card using the shared server component
    $cardsHtml = [];
    foreach ($result['items'] as $product) {
        ob_start();
        include dirname(__DIR__) . '/includes/components/product_card.php';
        $cardsHtml[] = [
            'id'   => (int) $product['id'],
            'html' => ob_get_clean(),
        ];
    }

    echo json_encode([
        'ok'             => true,
        'items'          => $cardsHtml,
        'returned_count' => count($cardsHtml),
        'total_filtered' => $result['total_filtered'],
        'total_catalog'  => $totalCatalog,
        'has_more'       => $result['has_more'],
        'next_offset'    => $offset + count($cardsHtml),
    ]);
} catch (Throwable $e) {
    error_log('[SmartAssist API Products Error] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'ok'      => false,
        'message' => 'Unable to load products right now.',
    ]);
}
