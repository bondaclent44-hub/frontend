<?php
declare(strict_types=1);

/**
 * SmartAssist Shared Helpers: escaping, exact centavo math, Peso formatting,
 * CSRF, flash messages, URL helpers, and accessibility preferences.
 */

function e(?string $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Convert a decimal string/numeric amount (e.g. "329.50") to exact integer centavos.
 * Avoids binary floating-point rounding bugs.
 */
function decimal_to_centavos(string|int|float $amount): int
{
    $str = trim((string) $amount);
    if ($str === '' || !preg_match('/^-?\d+(?:\.\d+)?$/', $str)) {
        return 0;
    }

    $negative = str_starts_with($str, '-');
    if ($negative) {
        $str = substr($str, 1);
    }

    $parts = explode('.', $str, 2);
    $whole = (int) $parts[0];
    $fracRaw = $parts[1] ?? '00';
    $fracPadded = str_pad(substr($fracRaw, 0, 3), 3, '0');
    $cents = (int) substr($fracPadded, 0, 2);
    $thirdDigit = (int) $fracPadded[2];

    if ($thirdDigit >= 5) {
        $cents++;
        if ($cents >= 100) {
            $whole++;
            $cents -= 100;
        }
    }

    $total = ($whole * 100) + $cents;
    return $negative ? -$total : $total;
}

/**
 * Convert integer centavos back to exact SQL DECIMAL(10,2) string ("329.50").
 */
function centavos_to_decimal(int $centavos): string
{
    $negative = $centavos < 0;
    $abs = abs($centavos);
    $whole = intdiv($abs, 100);
    $cents = $abs % 100;

    return ($negative ? '-' : '') . $whole . '.' . str_pad((string) $cents, 2, '0', STR_PAD_LEFT);
}

/**
 * Exact PHP calculation: Unit Price * Quantity (returned as DECIMAL string "0.00").
 */
function calculate_line_subtotal(string|int|float $unitPrice, int $quantity): string
{
    if ($quantity <= 0) {
        return '0.00';
    }
    $unitCentavos = decimal_to_centavos($unitPrice);
    return centavos_to_decimal($unitCentavos * $quantity);
}

/**
 * Exact PHP calculation: Sum of decimal amounts (returned as DECIMAL string "0.00").
 */
function sum_decimal_amounts(array $amounts): string
{
    $sumCentavos = 0;
    foreach ($amounts as $amount) {
        $sumCentavos += decimal_to_centavos($amount);
    }
    return centavos_to_decimal($sumCentavos);
}

/**
 * Format Philippine Peso currency consistently: ₱1,899.00
 */
function format_peso(string|int|float $amount): string
{
    $centavos = decimal_to_centavos($amount);
    $negative = $centavos < 0;
    $abs = abs($centavos);
    $whole = intdiv($abs, 100);
    $cents = str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);

    return ($negative ? '-' : '') . CURRENCY_SYMBOL . number_format($whole) . '.' . $cents;
}

/**
 * Determine effective availability state from both DB status and stock quantity.
 * Never allows a 0-stock product to be treated as available.
 */
function effective_availability(array $product): string
{
    $stock = (int) ($product['stock_quantity'] ?? 0);
    $rawStatus = (string) ($product['availability_status'] ?? 'out_of_stock');
    $threshold = max(1, (int) ($product['low_stock_threshold'] ?? 5));

    if ($stock <= 0 || $rawStatus === 'out_of_stock' || (int) ($product['is_active'] ?? 1) !== 1) {
        return 'out_of_stock';
    }
    if ($rawStatus === 'low_stock' || $stock <= $threshold) {
        return 'low_stock';
    }
    return 'available';
}

function availability_label(string $status): string
{
    return match ($status) {
        'available'    => 'Available',
        'low_stock'    => 'Low Stock',
        default        => 'Out of Stock',
    };
}

function is_product_purchasable(array $product): bool
{
    return effective_availability($product) !== 'out_of_stock' && (int) ($product['stock_quantity'] ?? 0) > 0;
}

/**
 * Build a safe relative URL inside the application.
 */
function app_url(string $path = '', array $query = []): string
{
    $path = ltrim($path, '/');
    $url = $path === '' ? 'index.php' : $path;

    if (!empty($query)) {
        $filtered = array_filter($query, static fn($v) => $v !== null && $v !== '');
        if (!empty($filtered)) {
            $url .= '?' . http_build_query($filtered);
        }
    }

    return $url;
}

/**
 * Validate a safe internal return URL (prevents open redirects).
 */
function safe_return_url(?string $url, string $fallback = 'browse.php'): string
{
    if ($url === null || trim($url) === '') {
        return $fallback;
    }

    $url = trim($url);
    // Reject protocol-relative or external URLs
    if (preg_match('#^(?:https?:|//|javascript:|data:)#i', $url)) {
        return $fallback;
    }

    // Allow only simple relative app pages and query strings
    if (!preg_match('#^[a-zA-Z0-9_\-/]+\.php(?:\?[a-zA-Z0-9_\-=&%+.]*)?$#', $url)) {
        return $fallback;
    }

    return $url;
}

function redirect_to(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

/**
 * CSRF Token Helpers
 */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf_token(?string $token): bool
{
    if ($token === null || $token === '' || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals((string) $_SESSION['csrf_token'], $token);
}

/**
 * One-time submission token for checkout double-submit protection.
 */
function get_or_create_submission_token(): string
{
    if (empty($_SESSION['checkout_submission_token']) || !is_string($_SESSION['checkout_submission_token'])) {
        $_SESSION['checkout_submission_token'] = bin2hex(random_bytes(24));
    }
    return $_SESSION['checkout_submission_token'];
}

function rotate_submission_token(): void
{
    $_SESSION['checkout_submission_token'] = bin2hex(random_bytes(24));
}

/**
 * Flash Messages
 */
function set_flash(string $type, string $message): void
{
    $_SESSION['flash_messages'][] = [
        'type'    => $type,
        'message' => $message,
    ];
}

function consume_flashes(): array
{
    $messages = $_SESSION['flash_messages'] ?? [];
    unset($_SESSION['flash_messages']);
    return is_array($messages) ? $messages : [];
}

/**
 * Accessibility Preferences stored in PHP session
 */
function get_text_size(): string
{
    return ($_SESSION['pref_text_size'] ?? 'normal') === 'large' ? 'large' : 'normal';
}

function get_high_contrast(): bool
{
    return !empty($_SESSION['pref_high_contrast']);
}

function get_colorblind_mode(): bool
{
    return !empty($_SESSION['pref_colorblind']);
}

function get_tts_mode(): bool
{
    return !empty($_SESSION['pref_tts']);
}

/**
 * Sliding-window session rate limiter — O(1) amortized time per call.
 */
function rate_limit_check(string $bucket, int $maxHits = 30, int $windowSec = 60): bool
{
    $now = time();
    $cutoff = $now - $windowSec;
    $hits = $_SESSION['sa_rate_limits'][$bucket] ?? [];
    $filtered = [];
    foreach ($hits as $ts) {
        if ((int) $ts > $cutoff) {
            $filtered[] = (int) $ts;
        }
    }
    if (count($filtered) >= $maxHits) {
        $_SESSION['sa_rate_limits'][$bucket] = $filtered;
        return false;
    }
    $filtered[] = $now;
    $_SESSION['sa_rate_limits'][$bucket] = $filtered;
    return true;
}

/**
 * Human-readable timestamp formatting in Manila timezone
 */
function format_datetime(?string $datetime): string
{
    if (!$datetime) {
        return '—';
    }
    try {
        $dt = new DateTimeImmutable($datetime);
        return $dt->format('M j, Y · g:i A');
    } catch (Throwable) {
        return $datetime;
    }
}

/**
 * Validate product image path exists safely inside the project root.
 */
function resolve_product_image(?string $imagePath): ?string
{
    if (!$imagePath) {
        return null;
    }
    $clean = ltrim(str_replace('\\', '/', trim($imagePath)), '/');
    if (str_contains($clean, '..')) {
        return null;
    }
    $fullPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean);
    if (is_file($fullPath)) {
        return $clean;
    }
    return null;
}

/**
 * Category icon SVG helper for products without a photo yet
 */
function category_icon_svg(string $categorySlug): string
{
    return match ($categorySlug) {
        'pantry' => '<svg viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 14h16v24a4 4 0 0 1-4 4h-8a4 4 0 0 1-4-4V14Z"/><path d="M18 14v-3a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v3"/><path d="M16 24h16"/></svg>',
        'household' => '<svg viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 10h8v6l6 6v16a4 4 0 0 1-4 4H18a4 4 0 0 1-4-4V22l6-6v-6Z"/><path d="M24 25c2.2 2.4 3.5 4.3 3.5 6a3.5 3.5 0 1 1-7 0c0-1.7 1.3-3.6 3.5-6Z"/></svg>',
        'appliances' => '<svg viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="13" y="10" width="22" height="28" rx="4"/><circle cx="24" cy="20" r="3"/><path d="M18 30h12"/><path d="M19 38v2M29 38v2"/></svg>',
        'hardware' => '<svg viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 38V12M32 38V12M16 18h16M16 25h16M16 32h16"/></svg>',
        'baby-care' => '<svg viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="24" cy="24" r="12"/><path d="M19 22h.01M29 22h.01"/><path d="M20 28c1.2 1.5 2.6 2 4 2s2.8-.5 4-2"/></svg>',
        'toys' => '<svg viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="12" y="20" width="11" height="11" rx="2"/><rect x="25" y="20" width="11" height="11" rx="2"/><rect x="18.5" y="10" width="11" height="10" rx="2"/></svg>',
        'health-personal-care' => '<svg viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="11" y="13" width="26" height="22" rx="4"/><path d="M24 19v10M19 24h10"/></svg>',
        'garden-outdoor' => '<svg viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M24 38V22"/><path d="M24 26c-7 0-11-4-11-11 7 0 11 4 11 11Z"/><path d="M24 22c0-7 4-11 11-11 0 7-4 11-11 11Z"/></svg>',
        'pet-care' => '<svg viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="17" cy="18" r="2.5"/><circle cx="24" cy="15" r="2.5"/><circle cx="31" cy="18" r="2.5"/><path d="M16 30c0-4 3.5-7 8-7s8 3 8 7c0 3-2.5 5-5 5h-6c-2.5 0-5-2-5-5Z"/></svg>',
        'office-school' => '<svg viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 10h14l6 6v22H14V10Z"/><path d="M28 10v6h6M19 23h10M19 29h10"/></svg>',
        default => '<svg viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="12" y="12" width="24" height="24" rx="4"/><path d="M12 20h24"/></svg>',
    };
}
