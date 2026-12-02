<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$backUrl = safe_return_url($_GET['back'] ?? null, 'index.php');
$pageTitle = 'Privacy information';

include __DIR__ . '/includes/components/head.php';
include __DIR__ . '/includes/components/topbar.php';
?>
<main class="sa-page-wrap sa-page-wrap--narrow" role="main">
    <?php include __DIR__ . '/includes/components/alerts.php'; ?>

    <p class="sa-eyebrow">PRIVACY &amp; SERVICE NOTICE</p>
    <h1 class="sa-title">Privacy at <?= e(APP_NAME) ?></h1>
    <p class="sa-subtitle" style="margin-bottom:1.5rem;">
        Designed for in-store assistance at <?= e(STORE_NAME) ?> with minimal data collection.
    </p>

    <section class="sa-card" style="display:grid;gap:1.15rem;">
        <div>
            <h2 style="margin:0 0 0.35rem;font-size:1.1rem;color:var(--sa-text-heading);">1. No account or ID required</h2>
            <p style="margin:0;color:var(--sa-text-muted);">
                You can browse products, build a shopping basket, submit retrieval requests, and track progress without creating an account, signing in, or providing government ID.
            </p>
        </div>

        <div>
            <h2 style="margin:0 0 0.35rem;font-size:1.1rem;color:var(--sa-text-heading);">2. Optional handover recognition details</h2>
            <p style="margin:0;color:var(--sa-text-muted);">
                If you optionally add a first name or short visual description during request submission, it is used solely to help store staff recognize you at your chosen handover point and is scheduled to expire after <?= (int) PRIVACY_RETENTION_HOURS ?> hours.
            </p>
        </div>

        <div>
            <h2 style="margin:0 0 0.35rem;font-size:1.1rem;color:var(--sa-text-heading);">3. Session cookies &amp; accessibility settings</h2>
            <p style="margin:0;color:var(--sa-text-muted);">
                SmartAssist uses a temporary browser session token to preserve your shopping basket and accessibility choices (Text Normal/Large and Higher Contrast ON/OFF) while you move between kiosk screens.
            </p>
        </div>

        <div>
            <h2 style="margin:0 0 0.35rem;font-size:1.1rem;color:var(--sa-text-heading);">4. In-store staff authority</h2>
            <p style="margin:0;color:var(--sa-text-muted);">
                SmartAssist supplements in-store service. Prices shown are for reference only, and store staff always make the final decision regarding stock confirmation and handover.
            </p>
        </div>

        <div style="display:flex;gap:0.75rem;flex-wrap:wrap;padding-top:0.5rem;">
            <a href="<?= e($backUrl) ?>" class="sa-btn sa-btn--green">&larr; Return</a>
            <a href="<?= e(app_url('browse.php')) ?>" class="sa-btn sa-btn--yellow">Browse products</a>
        </div>
    </section>
</main>

<?php
include __DIR__ . '/includes/components/bottom_nav.php';
include __DIR__ . '/includes/components/footer_scripts.php';
?>
