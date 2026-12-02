<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$rawCode = trim((string) ($_GET['code'] ?? ''));
$searched = ($rawCode !== '');
$request = null;
$lookupError = null;

if ($searched) {
    $request = repo_get_request_by_code($rawCode);
    if ($request === null) {
        $lookupError = 'Request code "' . strtoupper($rawCode) . '" was not found. Please verify the code shown after submitting and try again.';
    }
}

$allStatuses = repo_get_all_request_statuses();
$pageTitle = 'Track my request';
$backUrl = 'index.php';

include __DIR__ . '/includes/components/head.php';
include __DIR__ . '/includes/components/topbar.php';
?>
<main class="sa-page-wrap sa-page-wrap--narrow" role="main">
    <?php include __DIR__ . '/includes/components/alerts.php'; ?>

    <header class="sa-tracker-header">
        <p class="sa-eyebrow">REQUEST TRACKER</p>
        <h1 class="sa-title">Track my request</h1>
        <p class="sa-subtitle">Enter the code shown after you submitted.</p>
    </header>

    <section class="sa-tracker-form-wrap" aria-label="Look up request code">
        <form method="get" action="track.php">
            <label for="sa-request-code" class="sa-tracker-form__label">Request code</label>
            <div class="sa-tracker-form__row">
                <input
                    id="sa-request-code"
                    type="text"
                    name="code"
                    value="<?= e(strtoupper($rawCode)) ?>"
                    class="sa-input sa-input--code"
                    placeholder="e.g., SA-H4WK"
                    autocomplete="off"
                    required
                >
                <button type="submit" class="sa-btn sa-btn--yellow" style="white-space:nowrap;">
                    Check status
                </button>
            </div>
        </form>
    </section>

    <?php if ($lookupError !== null): ?>
        <div class="sa-alert sa-alert--error" role="alert">
            <span><?= e($lookupError) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($request !== null): ?>
        <?php
        $stageOrder = (int) $request['stage_order'];
        $stagePillClass = match ($request['status_code']) {
            'delivered' => 'sa-stage-pill--delivered',
            'pending'   => 'sa-stage-pill--pending',
            default     => 'sa-stage-pill--active',
        };
        $ahead = (int) $request['requests_ahead'];
        ?>
        <section class="sa-card" aria-label="Request details for <?= e($request['request_code']) ?>">
            <div class="sa-track-card__top">
                <div>
                    <p class="sa-track-card__kicker">Request</p>
                    <h2 class="sa-track-card__code"><?= e($request['request_code']) ?></h2>
                </div>

                <span class="sa-stage-pill <?= e($stagePillClass) ?>">
                    <?= e($request['badge_description']) ?>
                </span>
            </div>

            <div class="sa-track-meta">
                <div>
                    <p class="sa-track-meta__label">Items</p>
                    <ul class="sa-track-items-list">
                        <?php foreach ($request['items'] as $item): ?>
                            <li>
                                <?= (int) $item['quantity'] ?> &times; <?= e($item['product_name_snapshot']) ?>
                                <span style="font-weight:600;color:var(--sa-text-muted);">
                                    &mdash; <?= e(format_peso($item['subtotal'])) ?>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <div style="margin-top:0.5rem;font-size:0.9rem;font-weight:800;color:var(--sa-green);">
                        Total: <?= e(format_peso($request['total_amount'])) ?>
                    </div>
                </div>

                <div>
                    <p class="sa-track-meta__label">Handover point</p>
                    <p class="sa-track-meta__value"><?= e($request['service_point_name']) ?></p>
                    <p style="margin:0.2rem 0 0;font-size:0.82rem;color:var(--sa-text-muted);">
                        <?= e($request['service_point_floor']) ?>
                    </p>
                </div>

                <div>
                    <p class="sa-track-meta__label">Assigned staff</p>
                    <p class="sa-track-meta__value">
                        <?= !empty($request['assigned_staff_name']) ? e($request['assigned_staff_name']) : 'Not assigned yet' ?>
                    </p>
                </div>
            </div>

            <?php if ((int) $request['is_terminal'] === 0): ?>
                <div class="sa-queue-pill">
                    <?php if ($ahead === 0): ?>
                        Next in queue &mdash; no active requests ahead of yours
                    <?php elseif ($ahead === 1): ?>
                        1 request ahead of yours
                    <?php else: ?>
                        <?= $ahead ?> requests ahead of yours
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="sa-queue-pill">
                    Completed &mdash; thank you for using SmartAssist
                </div>
            <?php endif; ?>

            <?php
            $currentStageOrder = $stageOrder;
            include __DIR__ . '/includes/components/timeline.php';
            ?>

            <div class="sa-track-footer">
                <span>Submitted: <strong><?= e(format_datetime($request['created_at'])) ?></strong></span>
                <span>Last updated: <strong><?= e(format_datetime($request['updated_at'])) ?></strong></span>
            </div>

            <div style="margin-top:1rem;display:flex;gap:0.75rem;flex-wrap:wrap;justify-content:space-between;align-items:center;">
                <a href="<?= e(app_url('track.php', ['code' => $request['request_code']])) ?>" class="sa-btn sa-btn--outline sa-btn--sm">
                    Refresh status
                </a>
                <a href="<?= e(app_url('help.php', ['back' => app_url('track.php', ['code' => $request['request_code']])])) ?>" class="sa-btn sa-btn--outline sa-btn--sm">
                    Need help with this request?
                </a>
            </div>
        </section>
    <?php elseif (!$searched): ?>
        <section class="sa-empty-state">
            <h2 class="sa-empty-state__title">Ready to check your request</h2>
            <p class="sa-empty-state__desc">
                Enter your SmartAssist code above (or try a sample code such as <strong>SA-H4WK</strong>, <strong>SA-M8RT</strong>, <strong>SA-R2EN</strong>, or <strong>SA-D3LV</strong>) to view retrieval progress.
            </p>
            <div class="sa-empty-state__actions">
                <a href="<?= e(app_url('track.php', ['code' => 'SA-H4WK'])) ?>" class="sa-btn sa-btn--yellow sa-btn--sm">Try SA-H4WK</a>
                <a href="<?= e(app_url('active-requests.php')) ?>" class="sa-btn sa-btn--outline sa-btn--sm">View active requests</a>
                <a href="<?= e(app_url('browse.php')) ?>" class="sa-btn sa-btn--green sa-btn--sm">Browse products</a>
            </div>
        </section>
    <?php endif; ?>
</main>

<?php
include __DIR__ . '/includes/components/bottom_nav.php';
include __DIR__ . '/includes/components/footer_scripts.php';
?>
