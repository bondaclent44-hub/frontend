<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (!rate_limit_check('api_basket', 40, 60)) {
    http_response_code(429);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['ok' => false, 'message' => 'Too many basket updates. Please wait a moment.']);
    exit;
}

$isAjax = (
    (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
    || (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json'))
);

$respond = static function (array $payload, int $statusCode, string $fallbackRedirect) use ($isAjax): never {
    if ($isAjax) {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($payload);
        exit;
    }

    set_flash(!empty($payload['ok']) ? 'success' : 'error', (string) ($payload['message'] ?? 'Action completed.'));
    $redirectTarget = str_starts_with($fallbackRedirect, '../') || str_starts_with($fallbackRedirect, '/')
        ? $fallbackRedirect
        : '../' . ltrim($fallbackRedirect, '/');
    redirect_to($redirectTarget);
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $respond(['ok' => false, 'message' => 'Method not allowed.'], 405, 'browse.php');
}

$returnUrl = safe_return_url($_POST['return_url'] ?? null, 'browse.php');

if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
    $respond(['ok' => false, 'message' => 'Your session token expired. Please try again.'], 403, $returnUrl);
}

$action = trim((string) ($_POST['action'] ?? ''));
$sessionToken = kiosk_session_token();

try {
    $result = match ($action) {
        'add' => repo_basket_add(
            $sessionToken,
            (int) ($_POST['product_id'] ?? 0),
            isset($_POST['quantity']) ? (int) $_POST['quantity'] : 1
        ),
        'update' => repo_basket_update_quantity(
            $sessionToken,
            (int) ($_POST['product_id'] ?? 0),
            (int) ($_POST['quantity'] ?? 0)
        ),
        'remove' => repo_basket_remove(
            $sessionToken,
            (int) ($_POST['product_id'] ?? 0)
        ),
        'clear' => repo_basket_clear($sessionToken),
        default => ['ok' => false, 'message' => 'Unknown basket action.'],
    };

    if (!empty($result['basket'])) {
        $basket = $result['basket'];
        $formattedItems = [];
        foreach ($basket['items'] as $item) {
            $formattedItems[] = [
                'product_id'         => (int) $item['product_id'],
                'quantity'           => (int) $item['quantity'],
                'stock_quantity'     => (int) $item['stock_quantity'],
                'unit_price'         => $item['price'],
                'unit_price_display' => format_peso($item['price']),
                'subtotal'           => $item['subtotal'],
                'subtotal_display'   => format_peso($item['subtotal']),
                'issue'              => $item['issue'],
            ];
        }
        $result['summary'] = [
            'item_count'    => $basket['item_count'],
            'line_count'    => $basket['line_count'],
            'total_amount'  => $basket['total_amount'],
            'total_display' => format_peso($basket['total_amount']),
            'has_issues'    => $basket['has_issues'],
            'items'         => $formattedItems,
        ];
        unset($result['basket']);
    }

    $respond($result, !empty($result['ok']) ? 200 : 422, $returnUrl);
} catch (Throwable $e) {
    error_log('[SmartAssist API Basket Error] ' . $e->getMessage());
    $respond(['ok' => false, 'message' => 'A server error occurred while updating your basket.'], 500, $returnUrl);
}
