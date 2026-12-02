<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$code = strtoupper(trim((string) ($_GET['code'] ?? '')));
$request = $code !== '' ? repo_get_request_by_code($code) : null;

$pageTitle = $request ? ('Request ' . $request['request_code']) : 'Request confirmation';
$backUrl = 'browse.php';

include __DIR__ . '/includes/components/head.php';
include __DIR__ . '/includes/components/topbar.php';
?>
<main class="sa-page-wrap sa-page-wrap--narrow" role="main">
    <?php include __DIR__ . '/includes/components/alerts.php'; ?>

    <div class="sa-step-pill" aria-label="Step 4 of 4: Request confirmed">
        <strong>Step 4 of 4</strong>
        <span aria-hidden="true">&middot;</span>
        <span>Request confirmed</span>
    </div>

    <?php if ($request === null): ?>
        <section class="sa-empty-state" role="alert">
            <h1 class="sa-empty-state__title">Request confirmation not found</h1>
            <p class="sa-empty-state__desc">
                We could not find a saved request matching that code. If you already have a request code, you can look it up on the tracker.
            </p>
            <div class="sa-empty-state__actions">
                <a href="<?= e(app_url('track.php')) ?>" class="sa-btn sa-btn--yellow">Track my request</a>
                <a href="<?= e(app_url('browse.php')) ?>" class="sa-btn sa-btn--outline">Browse products</a>
            </div>
        </section>
    <?php else: ?>
        <section class="sa-card">
            <p class="sa-eyebrow">REQUEST SUBMITTED</p>
            <h1 class="sa-title">Save your short request code</h1>
            <p class="sa-subtitle">
                A staff member will review and retrieve your items, then meet you at
                <strong><?= e($request['service_point_name']) ?></strong>.
            </p>

            <div class="sa-confirm-code-box">
                <div style="font-size:0.86rem;font-weight:700;color:var(--sa-text-muted);text-transform:uppercase;letter-spacing:0.06em;">
                    Your request code
                </div>
                <div class="sa-confirm-code-box__code"><?= e($request['request_code']) ?></div>
                <button type="button" class="sa-btn sa-btn--outline sa-btn--sm" data-copy-code="<?= e($request['request_code']) ?>">
                    Copy request code
                </button>
            </div>

            <div class="sa-track-meta">
                <div>
                    <p class="sa-track-meta__label">Items requested</p>
                    <ul class="sa-track-items-list">
                        <?php foreach ($request['items'] as $item): ?>
                            <li>
                                <?= (int) $item['quantity'] ?> &times; <?= e($item['product_name_snapshot']) ?>
                                <span style="color:var(--sa-text-muted);font-weight:600;">
                                    (<?= e(format_peso($item['subtotal'])) ?>)
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <div>
                    <p class="sa-track-meta__label">Handover point</p>
                    <p class="sa-track-meta__value"><?= e($request['service_point_name']) ?></p>
                    <p style="margin:0.2rem 0 0;font-size:0.82rem;color:var(--sa-text-muted);"><?= e($request['service_point_floor']) ?></p>
                </div>
                <div>
                    <p class="sa-track-meta__label">Total Amount</p>
                    <p class="sa-track-meta__value" style="font-size:1.2rem;color:var(--sa-green);">
                        <?= e(format_peso($request['total_amount'])) ?>
                    </p>
                    <p style="margin:0.2rem 0 0;font-size:0.82rem;color:var(--sa-text-muted);">
                        Status: <?= e($request['status_label']) ?>
                    </p>
                </div>
            </div>

            <div style="display:flex;gap:0.75rem;flex-wrap:wrap;justify-content:center;margin-top:1.25rem;">
                <a href="<?= e(app_url('track.php', ['code' => $request['request_code']])) ?>" class="sa-btn sa-btn--yellow">
                    Track my request &rarr;
                </a>
                <a href="<?= e(app_url('browse.php')) ?>" class="sa-btn sa-btn--green">
                    Browse more products
                </a>
                <a href="<?= e(app_url('index.php')) ?>" class="sa-btn sa-btn--outline">
                    Return to start
                </a>
            </div>
        </section>
    <?php endif; ?>
</main>

<?php
include __DIR__ . '/includes/components/bottom_nav.php';
include __DIR__ . '/includes/components/footer_scripts.php';
?>
