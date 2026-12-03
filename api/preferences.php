<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed.']);
    exit;
}

if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Invalid CSRF token.']);
    exit;
}

$setting = trim((string) ($_POST['setting'] ?? ''));

if ($setting === 'text_size') {
    $value = (string) ($_POST['value'] ?? '');
    if (!in_array($value, ['normal', 'large'], true)) {
        $value = get_text_size() === 'large' ? 'normal' : 'large';
    }
    $_SESSION['pref_text_size'] = $value;
} elseif ($setting === 'high_contrast') {
    $raw = $_POST['value'] ?? null;
    if ($raw === '1' || $raw === 'true' || $raw === 'on') {
        $_SESSION['pref_high_contrast'] = true;
    } elseif ($raw === '0' || $raw === 'false' || $raw === 'off') {
        $_SESSION['pref_high_contrast'] = false;
    } else {
        $_SESSION['pref_high_contrast'] = !get_high_contrast();
    }
} elseif ($setting === 'colorblind') {
    $raw = $_POST['value'] ?? null;
    if ($raw === '1' || $raw === 'true' || $raw === 'on') {
        $_SESSION['pref_colorblind'] = true;
    } elseif ($raw === '0' || $raw === 'false' || $raw === 'off') {
        $_SESSION['pref_colorblind'] = false;
    } else {
        $_SESSION['pref_colorblind'] = !get_colorblind_mode();
    }
} elseif ($setting === 'tts') {
    $raw = $_POST['value'] ?? null;
    if ($raw === '1' || $raw === 'true' || $raw === 'on') {
        $_SESSION['pref_tts'] = true;
    } elseif ($raw === '0' || $raw === 'false' || $raw === 'off') {
        $_SESSION['pref_tts'] = false;
    } else {
        $_SESSION['pref_tts'] = !get_tts_mode();
    }
} else {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Unsupported preference setting.']);
    exit;
}

echo json_encode([
    'ok'            => true,
    'text_size'     => get_text_size(),
    'high_contrast' => get_high_contrast(),
    'colorblind'    => get_colorblind_mode(),
    'tts'           => get_tts_mode(),
]);
