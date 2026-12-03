<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$pageTitle = 'Welcome';
include __DIR__ . '/includes/components/head.php';
?>
<main class="sa-page-wrap sa-page-wrap--welcome" role="main">
    <?php include __DIR__ . '/includes/components/alerts.php'; ?>

    <header class="sa-welcome-header">
        <a href="<?= e(app_url('index.php')) ?>" class="sa-brand">
            <span class="sa-brand__mark sa-brand__mark--lg" aria-hidden="true">S</span>
            <span class="sa-brand__text">
                <span class="sa-brand__name sa-brand__name--lg"><?= e(APP_NAME) ?></span>
                <span class="sa-brand__store">at <?= e(STORE_NAME) ?></span>
            </span>
        </a>
    </header>

    <section class="sa-welcome-hero" aria-labelledby="welcome-heading">
        <div>
            <p class="sa-eyebrow">IN-STORE ASSISTANCE KIOSK</p>
            <h1 id="welcome-heading" class="sa-welcome-hero__title">
                No stairs.<br>No stress.
            </h1>
            <p class="sa-welcome-hero__lead">We'll bring it to you.</p>
            <p class="sa-welcome-hero__desc">
                Browse products on every floor. A staff member will retrieve your items and meet you at a handover point.
            </p>
        </div>

        <?php include __DIR__ . '/includes/components/hero_illustration.php'; ?>
    </section>

    <section aria-label="Primary actions">
        <a href="<?= e(app_url('browse.php')) ?>" class="sa-cta-start">
            <span class="sa-cta-start__left">
                <span class="sa-cta-start__badge" aria-hidden="true">1</span>
                <span>
                    <span class="sa-cta-start__title">TAP TO START</span>
                    <span class="sa-cta-start__sub">No account or ID needed</span>
                </span>
            </span>
            <span class="sa-cta-start__arrow" aria-hidden="true">&rarr;</span>
        </a>

        <div class="sa-welcome-actions">
            <a href="<?= e(app_url('how-to-use.php')) ?>" class="sa-btn sa-btn--green sa-btn--pill">
                <span aria-hidden="true">?</span>
                <span>How to use this kiosk</span>
            </a>

            <a href="<?= e(app_url('track.php')) ?>" class="sa-btn sa-btn--green sa-btn--pill">
                <span aria-hidden="true">&#128337;</span>
                <span>Track my request</span>
            </a>

            <a href="<?= e(app_url('help.php')) ?>" class="sa-btn sa-btn--green sa-btn--pill">
                <span aria-hidden="true">&#128075;</span>
                <span>Ask staff for help</span>
            </a>
        </div>
    </section>

    <footer class="sa-welcome-footer" role="contentinfo">
        <p>SmartAssist supplements in-store service. Store staff always make the final decision.</p>
        <p>If you add a name or description, it is used only to recognize you at handover and cleared after <?= (int) PRIVACY_RETENTION_HOURS ?> hours.</p>
        <div style="display:flex;gap:1.25rem;flex-wrap:wrap;justify-content:center;align-items:center;">
            <a href="<?= e(app_url('privacy.php')) ?>" class="sa-welcome-footer__privacy">Learn more about privacy</a>
            <a href="<?= e(app_url('login.php')) ?>" class="sa-welcome-footer__privacy">Staff &amp; Admin Portal</a>
        </div>
    </footer>
</main>
<?php include __DIR__ . '/includes/components/footer_scripts.php'; ?>
