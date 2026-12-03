<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$existing = current_auth_user();
if ($existing !== null && ($existing['role'] ?? '') === 'Administrator') {
    redirect_to(app_url('admin.php'));
}

$error = null;
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $error = 'Your session expired. Please try signing in again.';
    } elseif ($username === '' || $password === '') {
        $error = 'Please enter both administrator username and password.';
    } else {
        $pdo = db();
        $stmt = $pdo->prepare("SELECT * FROM user_account WHERE username = ? AND role = 'Administrator' AND is_active = 1 LIMIT 1");
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, (string) $user['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['sa_auth_user'] = [
                'user_id'   => (int) $user['user_id'],
                'username'  => (string) $user['username'],
                'full_name' => (string) $user['full_name'],
                'role'      => (string) $user['role'],
            ];

            $log = $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details) VALUES (?, ?, ?, ?, ?)');
            $log->execute([(int) $user['user_id'], 'Admin Login', 'User', (int) $user['user_id'], "Administrator {$user['username']} signed in."]);

            set_flash('success', 'Welcome, ' . $user['full_name'] . '.');
            redirect_to(app_url('admin.php'));
        } else {
            $log = $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details) VALUES (NULL, ?, ?, NULL, ?)');
            $log->execute(['Failed Admin Login', 'User', "Failed administrator sign-in attempt for '{$username}'."]);
            $error = 'Invalid administrator credentials.';
        }
    }
}

$pageTitle = 'Administrator Sign In';
$backUrl = 'index.php';

include __DIR__ . '/includes/components/head.php';
include __DIR__ . '/includes/components/topbar.php';
?>
<main class="sa-page-wrap sa-page-wrap--narrow" role="main">
    <?php include __DIR__ . '/includes/components/alerts.php'; ?>

    <p class="sa-eyebrow">RESTRICTED GOVERNANCE PORTAL</p>
    <h1 class="sa-title">Administrator Sign In</h1>
    <p class="sa-subtitle" style="margin-bottom:1.25rem;">
        Authorized store administrators only. Manage analytics, staff accounts, catalog locations, and model evaluation.
    </p>

    <?php if ($error !== null): ?>
        <div class="sa-alert sa-alert--error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <section class="sa-card">
        <form method="post" action="admin-login.php" style="display:grid;gap:1rem;">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

            <div class="sa-field">
                <label class="sa-label" for="username">Administrator Username</label>
                <input class="sa-input" id="username" name="username" type="text" required autocomplete="username" value="<?= e($username) ?>">
            </div>

            <div class="sa-field">
                <label class="sa-label" for="password">Password</label>
                <input class="sa-input" id="password" name="password" type="password" required autocomplete="current-password">
            </div>

            <div style="display:flex;gap:0.75rem;flex-wrap:wrap;">
                <button type="submit" class="sa-btn sa-btn--green">Sign in to Admin Console</button>
                <a href="<?= e(app_url('index.php')) ?>" class="sa-btn sa-btn--outline">Back to Kiosk</a>
            </div>
        </form>
    </section>

    <section class="sa-card" style="margin-top:1rem;background:var(--sa-surface-soft);">
        <h2 style="margin:0 0 0.4rem;font-size:0.98rem;color:var(--sa-text-heading);">Administrator Demo Account</h2>
        <p style="margin:0;font-size:0.92rem;color:var(--sa-text-muted);">
            <strong>Username:</strong> <code>admin</code> &nbsp;&bull;&nbsp; <strong>Password:</strong> <code>Admin@2026</code>
        </p>
    </section>
</main>
<?php include __DIR__ . '/includes/components/footer_scripts.php'; ?>
