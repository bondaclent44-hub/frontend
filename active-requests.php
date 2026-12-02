<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$activeRequests = repo_list_active_requests(50);
$sessionToken = kiosk_session_token();

$pageTitle = 'Active requests';
$backUrl = 'browse.php';

include __DIR__ . '/includes/components/head.php';
include __DIR__ . '/includes/components/topbar.php';
?>
<main class="sa-page-wrap sa-page-wrap--narrow" role="main">
    <?php include __DIR__ . '/includes/components/alerts.php'; ?>

    <div class="sa-browse-header">
        <div>
            <p class="sa-eyebrow">LIVE QUEUE</p>
            <h1 class="sa-title">Active requests (<?= count($activeRequests) ?>)</h1>
            <p class="sa-subtitle">Currently open retrieval requests in SmartAssist.</p>
        </div>
        <a href="<?= e(app_url('track.php')) ?>" class="sa-btn sa-btn--yellow sa-btn--sm">
            Look up by code
        </a>
    </div>

    <?php if (empty($activeRequests)): ?>
        <section class="sa-empty-state">
            <h2 class="sa-empty-state__title">No active requests right now</h2>
            <p class="sa-empty-state__desc">
                There are currently 0 active requests in the database queue. Start browsing to create a new assistance request.
            </p>
            <div class="sa-empty-state__actions">
                <a href="<?= e(app_url('browse.php')) ?>" class="sa-btn sa-btn--yellow">Browse products &rarr;</a>
                <a href="<?= e(app_url('index.php')) ?>" class="sa-btn sa-btn--outline">Back to welcome</a>
            </div>
        </section>
    <?php else: ?>
        <section class="sa-requests-list" aria-label="Active requests list">
            <?php foreach ($activeRequests as $req): ?>
                <?php
                $isMine = ($req['session_token'] === $sessionToken);
                $pillClass = $req['status_code'] === 'pending' ? 'sa-stage-pill--pending' : 'sa-stage-pill--active';
                ?>
                <article class="sa-request-row">
                    <div>
                        <div style="display:flex;align-items:center;gap:0.6rem;flex-wrap:wrap;margin-bottom:0.3rem;">
                            <strong style="font-size:1.25rem;color:var(--sa-green);letter-spacing:0.03em;">
                                <?= e($req['request_code']) ?>
                            </strong>
                            <span class="sa-stage-pill <?= e($pillClass) ?>">
                                <?= e($req['status_label']) ?>
                            </span>
                            <?php if ($isMine): ?>
                                <span class="sa-status-badge sa-status-badge--available">Your session</span>
                            <?php endif; ?>
                        </div>

                        <div style="font-size:0.9rem;color:var(--sa-text-muted);">
                            Handover: <strong><?= e($req['service_point_name']) ?></strong>
                            &middot;
                            Items: <strong><?= (int) $req['total_items'] ?></strong>
                            &middot;
                            Total: <strong><?= e(format_peso($req['total_amount'])) ?></strong>
                            &middot;
                            Staff: <strong><?= !empty($req['assigned_staff_name']) ? e($req['assigned_staff_name']) : 'Not assigned yet' ?></strong>
                        </div>
                        <div style="font-size:0.8rem;color:var(--sa-text-muted);margin-top:0.2rem;">
                            Submitted <?= e(format_datetime($req['created_at'])) ?>
                        </div>
                    </div>

                    <a href="<?= e(app_url('track.php', ['code' => $req['request_code']])) ?>" class="sa-btn sa-btn--green sa-btn--sm">
                        Track status &rarr;
                    </a>
                </article>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
</main>

<?php
include __DIR__ . '/includes/components/bottom_nav.php';
include __DIR__ . '/includes/components/footer_scripts.php';
?>
