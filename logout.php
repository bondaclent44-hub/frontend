<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$user = current_auth_user();
if ($user !== null) {
    $log = db()->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details) VALUES (?, ?, ?, ?, ?)');
    $log->execute([(int) $user['user_id'], 'Logout', 'User', (int) $user['user_id'], "User {$user['username']} signed out."]);
}

unset($_SESSION['sa_auth_user']);
set_flash('success', 'You have been signed out.');
redirect_to(app_url('index.php'));
