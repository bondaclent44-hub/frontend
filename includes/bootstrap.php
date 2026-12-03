<?php
declare(strict_types=1);

/**
 * SmartAssist Bootstrap (Standalone PHP — Zero Database Required)
 * Initializes secure session, security headers, helpers, and PHP array/session store.
 */

require_once dirname(__DIR__) . '/config/app.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/algorithms/ValidationEngine.php';
require_once __DIR__ . '/algorithms/RandomForestPriority.php';
require_once __DIR__ . '/algorithms/BatchingEngine.php';
require_once __DIR__ . '/repositories.php';

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_name('SMARTASSIST_SID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
}

if (empty($_SESSION['kiosk_session_token']) || !is_string($_SESSION['kiosk_session_token'])) {
    $_SESSION['kiosk_session_token'] = bin2hex(random_bytes(24));
}

// Initialize standalone session stores if not present
if (!isset($_SESSION['sa_basket']) || !is_array($_SESSION['sa_basket'])) {
    $_SESSION['sa_basket'] = [];
}
if (!isset($_SESSION['sa_requests']) || !is_array($_SESSION['sa_requests'])) {
    $_SESSION['sa_requests'] = [];
}
if (!isset($_SESSION['sa_submission_tokens']) || !is_array($_SESSION['sa_submission_tokens'])) {
    $_SESSION['sa_submission_tokens'] = [];
}
if (!isset($_SESSION['sa_help_calls']) || !is_array($_SESSION['sa_help_calls'])) {
    $_SESSION['sa_help_calls'] = [];
}

// Progressive-enhancement POST toggle for accessibility controls
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sa_pref_action'])) {
    if (verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $action = (string) $_POST['sa_pref_action'];
        if ($action === 'toggle_text_size') {
            $_SESSION['pref_text_size'] = get_text_size() === 'large' ? 'normal' : 'large';
        } elseif ($action === 'toggle_contrast') {
            $_SESSION['pref_high_contrast'] = !get_high_contrast();
        } elseif ($action === 'toggle_colorblind') {
            $_SESSION['pref_colorblind'] = !get_colorblind_mode();
        } elseif ($action === 'toggle_tts') {
            $_SESSION['pref_tts'] = !get_tts_mode();
        }
    }
    $returnUrl = safe_return_url($_POST['return_url'] ?? null, 'index.php');
    redirect_to($returnUrl);
}

function kiosk_session_token(): string
{
    return (string) $_SESSION['kiosk_session_token'];
}

function current_auth_user(): ?array
{
    $user = $_SESSION['sa_auth_user'] ?? null;
    return is_array($user) && !empty($user['user_id']) ? $user : null;
}

function require_auth_role(array $allowedRoles): array
{
    $user = current_auth_user();
    if ($user === null || !in_array($user['role'] ?? '', $allowedRoles, true)) {
        $isAdminOnly = $allowedRoles === ['Administrator'];
        set_flash('error', $isAdminOnly
            ? 'Please sign in with an Administrator account.'
            : 'Please sign in with a Staff account.');
        redirect_to(app_url($isAdminOnly ? 'admin-login.php' : 'login.php'));
    }
    return $user;
}
