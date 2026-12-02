<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$sessionToken = kiosk_session_token();
$servicePoints = repo_get_service_points();
$topics = [
    'Need help using the kiosk',
    'Looking for a specific item',
    'Accessibility or mobility assistance',
    'Question about an existing request',
    'Other in-store assistance',
];

$formError = null;
$selectedServicePointId = !empty($servicePoints) ? (int) $servicePoints[0]['id'] : 0;
$selectedTopic = $topics[0];
$customerNote = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $selectedServicePointId = (int) ($_POST['service_point_id'] ?? 0);
    $selectedTopic = trim((string) ($_POST['topic'] ?? ''));
    $customerNote = trim((string) ($_POST['customer_note'] ?? ''));

    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $formError = 'Your session expired. Please submit your help request again.';
    } else {
        $result = repo_create_staff_help_request(
            $sessionToken,
            $selectedServicePointId,
            $selectedTopic,
            $customerNote
        );
        if (!empty($result['ok'])) {
            set_flash('success', $result['message']);
            redirect_to(app_url('help.php', ['logged' => $result['help_code']]));
        } else {
            $formError = (string) ($result['message'] ?? 'Could not submit your help call.');
        }
    }
}

$recentCalls = repo_get_recent_help_calls($sessionToken, 5);
$backUrl = safe_return_url($_GET['back'] ?? null, 'index.php');
$pageTitle = 'Ask staff for help';

include __DIR__ . '/includes/components/head.php';
include __DIR__ . '/includes/components/topbar.php';
?>
<main class="sa-page-wrap sa-page-wrap--narrow" role="main">
    <?php include __DIR__ . '/includes/components/alerts.php'; ?>

    <p class="sa-eyebrow">STAFF ASSISTANCE</p>
    <h1 class="sa-title">Ask staff for help</h1>
    <p class="sa-subtitle" style="margin-bottom:1.25rem;">
        Log an in-store assistance call or review the kiosk guide at any time.
    </p>

    <div class="sa-speak-callout">
        <div class="sa-speak-callout__left">
            <span class="sa-speak-callout__icon" aria-hidden="true">?</span>
            <div>
                <h2 class="sa-speak-callout__title">Need quick kiosk instructions?</h2>
                <p class="sa-speak-callout__desc">View the 3-step guide for browsing, building requests, and tracking.</p>
            </div>
        </div>
        <a href="<?= e(app_url('how-to-use.php', ['back' => 'help.php'])) ?>" class="sa-btn sa-btn--green sa-btn--sm">
            How to use this kiosk
        </a>
    </div>

    <?php if ($formError !== null): ?>
        <div class="sa-alert sa-alert--error" role="alert"><?= e($formError) ?></div>
    <?php endif; ?>

    <div class="sa-alert sa-alert--info" role="note">
        <span>
            <strong>Kiosk assistance:</strong> Your help call is recorded for this kiosk session with a reference code.
            Please stay near your selected handover point so a store team member can assist you.
        </span>
    </div>

    <section class="sa-card" style="margin-bottom:1.5rem;">
        <h2 style="margin:0 0 1rem;font-size:1.2rem;color:var(--sa-text-heading);">Request a staff member</h2>

        <form method="post" action="help.php" data-prevent-double-submit>
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

            <div class="sa-field">
                <label for="help_service_point" class="sa-field__label">Where should staff meet you?</label>
                <select id="help_service_point" name="service_point_id" class="sa-select" style="width:100%;" required>
                    <?php foreach ($servicePoints as $sp): ?>
                        <option value="<?= (int) $sp['id'] ?>"<?= $selectedServicePointId === (int) $sp['id'] ? ' selected' : '' ?>>
                            <?= e($sp['name']) ?> (<?= e($sp['floor_label']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="sa-field">
                <label for="help_topic" class="sa-field__label">What do you need help with?</label>
                <select id="help_topic" name="topic" class="sa-select" style="width:100%;" required>
                    <?php foreach ($topics as $t): ?>
                        <option value="<?= e($t) ?>"<?= $selectedTopic === $t ? ' selected' : '' ?>><?= e($t) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="sa-field">
                <label for="help_note" class="sa-field__label">Additional note (optional)</label>
                <textarea
                    id="help_note"
                    name="customer_note"
                    maxlength="255"
                    class="sa-textarea"
                    placeholder="Optional details or request code"
                ><?= e($customerNote) ?></textarea>
            </div>

            <div style="display:flex;gap:0.75rem;flex-wrap:wrap;">
                <button type="submit" class="sa-btn sa-btn--yellow" data-loading-text="Sending help call...">
                    Call staff now
                </button>
                <a href="<?= e(app_url('browse.php')) ?>" class="sa-btn sa-btn--outline">
                    Continue browsing
                </a>
            </div>
        </form>
    </section>

    <?php if (!empty($recentCalls)): ?>
        <section class="sa-card" aria-label="Your recent help calls">
            <h2 style="margin:0 0 0.85rem;font-size:1.1rem;color:var(--sa-text-heading);">Your logged help calls (this session)</h2>
            <div class="sa-requests-list">
                <?php foreach ($recentCalls as $call): ?>
                    <div class="sa-request-row" style="padding:0.85rem 1rem;">
                        <div>
                            <strong style="color:var(--sa-green);"><?= e($call['help_code']) ?></strong>
                            &middot;
                            <strong><?= e($call['topic']) ?></strong>
                            <div style="font-size:0.85rem;color:var(--sa-text-muted);">
                                Location: <?= e($call['service_point_name']) ?> &middot; Logged <?= e(format_datetime($call['created_at'])) ?>
                            </div>
                        </div>
                        <span class="sa-stage-pill sa-stage-pill--pending"><?= e(ucfirst($call['status'])) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
</main>

<?php
include __DIR__ . '/includes/components/bottom_nav.php';
include __DIR__ . '/includes/components/footer_scripts.php';
?>
