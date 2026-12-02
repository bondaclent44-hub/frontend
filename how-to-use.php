<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$pageTitle = 'How to use this kiosk';
$backUrl = safe_return_url($_GET['back'] ?? null, 'index.php');

include __DIR__ . '/includes/components/head.php';
?>
<header class="sa-green-topbar" role="banner">
    <a href="<?= e($backUrl) ?>" class="sa-green-topbar__back">
        <span aria-hidden="true">&larr;</span>
        <span>Back</span>
    </a>
</header>

<main class="sa-page-wrap sa-page-wrap--narrow" role="main">
    <?php include __DIR__ . '/includes/components/alerts.php'; ?>

    <p class="sa-eyebrow">HELP GUIDE</p>
    <h1 class="sa-title">How to use this kiosk</h1>
    <p class="sa-subtitle">Everything works by touch or keyboard. You do not need an account.</p>

    <section class="sa-guide-steps" aria-label="Three steps to use SmartAssist">
        <article class="sa-guide-card">
            <span class="sa-guide-card__num" aria-hidden="true">1</span>
            <h2 class="sa-guide-card__title">Browse or search</h2>
            <p class="sa-guide-card__desc">Find products that are difficult to reach.</p>
        </article>

        <article class="sa-guide-card">
            <span class="sa-guide-card__num" aria-hidden="true">2</span>
            <h2 class="sa-guide-card__title">Build your request</h2>
            <p class="sa-guide-card__desc">Choose quantities and a handover point.</p>
        </article>

        <article class="sa-guide-card">
            <span class="sa-guide-card__num" aria-hidden="true">3</span>
            <h2 class="sa-guide-card__title">Meet a staff member</h2>
            <p class="sa-guide-card__desc">Save your short code and track progress.</p>
        </article>
    </section>

    <section class="sa-speak-callout" aria-label="Speak with a staff member">
        <div class="sa-speak-callout__left">
            <span class="sa-speak-callout__icon" aria-hidden="true">?</span>
            <div>
                <h2 class="sa-speak-callout__title">Would you rather speak with someone?</h2>
                <p class="sa-speak-callout__desc">Ask a staff member at any time. You can still use this kiosk afterward.</p>
            </div>
        </div>
        <a href="<?= e(app_url('help.php', ['back' => 'how-to-use.php'])) ?>" class="sa-btn sa-btn--yellow">
            Call staff
        </a>
    </section>

    <div class="sa-guide-footer-action">
        <a href="<?= e(app_url('browse.php')) ?>" class="sa-btn sa-btn--green">
            <span>Continue browsing</span>
            <span aria-hidden="true">&rarr;</span>
        </a>
    </div>
</main>

<?php
include __DIR__ . '/includes/components/bottom_nav.php';
include __DIR__ . '/includes/components/footer_scripts.php';
?>
