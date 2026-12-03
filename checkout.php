<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$sessionToken = kiosk_session_token();
$servicePoints = repo_get_service_points();
$formError = null;
$selectedServicePointId = !empty($servicePoints) ? (int) $servicePoints[0]['id'] : 0;
$customerName = '';
$customerNote = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $selectedServicePointId = (int) ($_POST['service_point_id'] ?? 0);
    $customerName = trim((string) ($_POST['customer_name'] ?? ''));
    $customerNote = trim((string) ($_POST['customer_note'] ?? ''));
    $submissionToken = trim((string) ($_POST['submission_token'] ?? ''));

    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $formError = 'Your session expired. Please review your request and submit again.';
    } else {
        $result = repo_submit_request(
            $sessionToken,
            $selectedServicePointId,
            $submissionToken,
            $customerName,
            $customerNote
        );

        if (!empty($result['ok']) && !empty($result['request_code'])) {
            rotate_submission_token();
            set_flash('success', 'Request ' . $result['request_code'] . ' submitted successfully.');
            redirect_to(app_url('confirmation.php', ['code' => $result['request_code']]));
        } else {
            $formError = (string) ($result['message'] ?? 'Unable to submit your request.');
        }
    }
}

$basket = repo_get_basket_summary($sessionToken);
$basketCount = $basket['item_count'];
$submissionToken = get_or_create_submission_token();

$pageTitle = 'Submit request';
$backUrl = 'basket.php';

include __DIR__ . '/includes/components/head.php';
include __DIR__ . '/includes/components/topbar.php';
?>
<main class="sa-page-wrap" role="main">
    <?php include __DIR__ . '/includes/components/alerts.php'; ?>

    <div class="sa-step-pill" aria-label="Step 3 of 4: Choose handover point">
        <strong>Step 3 of 4</strong>
        <span aria-hidden="true">&middot;</span>
        <span>Choose handover point</span>
    </div>

    <p class="sa-eyebrow">SUBMIT REQUEST</p>
    <h1 class="sa-title">Choose where to meet a staff member</h1>
    <p class="sa-subtitle" style="margin-bottom:1.25rem;">
        Select a ground-floor handover point. Your total is verified directly on the server when submitted.
    </p>

    <?php if ($formError !== null): ?>
        <div class="sa-alert sa-alert--error" role="alert" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:0.75rem;">
            <span><?= e($formError) ?></span>
            <a href="<?= e(app_url('help.php')) ?>" class="sa-btn sa-btn--outline sa-btn--sm">Ask Staff for Help</a>
        </div>
    <?php endif; ?>

    <?php if (empty($basket['items'])): ?>
        <section class="sa-empty-state">
            <h2 class="sa-empty-state__title">No items in your basket</h2>
            <p class="sa-empty-state__desc">
                You need at least one available product in your basket before submitting a SmartAssist request.
            </p>
            <div class="sa-empty-state__actions">
                <a href="<?= e(app_url('browse.php')) ?>" class="sa-btn sa-btn--yellow">Browse products &rarr;</a>
            </div>
        </section>
    <?php else: ?>
        <?php if ($basket['has_issues']): ?>
            <div class="sa-alert sa-alert--error" role="alert">
                Some items in your basket have stock or availability issues. Please return to your basket to update them before submitting.
            </div>
        <?php endif; ?>

        <div class="sa-two-col">
            <section class="sa-card">
                <form method="post" action="checkout.php" data-prevent-double-submit>
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="submission_token" value="<?= e($submissionToken) ?>">

                    <h2 style="margin:0 0 0.75rem;font-size:1.15rem;color:var(--sa-text-heading);">
                        1. Select handover point
                    </h2>

                    <div class="sa-radio-grid" role="radiogroup" aria-label="Handover point">
                        <?php foreach ($servicePoints as $sp): ?>
                            <?php $spId = (int) $sp['id']; ?>
                            <label class="sa-radio-card">
                                <input
                                    type="radio"
                                    name="service_point_id"
                                    value="<?= $spId ?>"
                                    <?= $selectedServicePointId === $spId ? 'checked' : '' ?>
                                    required
                                >
                                <span>
                                    <strong style="display:block;color:var(--sa-text);"><?= e($sp['name']) ?></strong>
                                    <span style="display:block;font-size:0.85rem;color:var(--sa-green);font-weight:700;"><?= e($sp['floor_label']) ?></span>
                                    <?php if (!empty($sp['description'])): ?>
                                        <span style="display:block;font-size:0.85rem;color:var(--sa-text-muted);"><?= e($sp['description']) ?></span>
                                    <?php endif; ?>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <h2 style="margin:1.25rem 0 0.75rem;font-size:1.15rem;color:var(--sa-text-heading);">
                        2. Optional recognition details
                    </h2>

                    <div class="sa-field">
                        <label for="customer_name" class="sa-field__label">First name or nickname (optional)</label>
                        <input
                            id="customer_name"
                            type="text"
                            name="customer_name"
                            maxlength="100"
                            value="<?= e($customerName) ?>"
                            class="sa-input"
                            placeholder="e.g., Maria"
                        >
                    </div>

                    <div class="sa-field">
                        <label for="customer_note" class="sa-field__label">Short description or assistance note (optional)</label>
                        <textarea
                            id="customer_note"
                            name="customer_note"
                            maxlength="255"
                            class="sa-textarea"
                            placeholder="e.g., Wearing a blue jacket, seated near the Service Desk"
                        ><?= e($customerNote) ?></textarea>
                        <p class="sa-field__hint">
                            Used only to recognize you at handover and cleared after <?= (int) PRIVACY_RETENTION_HOURS ?> hours.
                            <a href="<?= e(app_url('privacy.php', ['back' => 'checkout.php'])) ?>">Privacy details</a>
                        </p>
                    </div>

                    <div style="display:flex;gap:0.75rem;flex-wrap:wrap;margin-top:1.25rem;">
                        <?php if (!$basket['has_issues']): ?>
                            <button
                                type="submit"
                                class="sa-btn sa-btn--yellow"
                                data-loading-text="Submitting request..."
                            >
                                Submit request &rarr;
                            </button>
                        <?php else: ?>
                            <button type="button" class="sa-btn sa-btn--disabled" disabled aria-disabled="true">
                                Fix basket issues first
                            </button>
                        <?php endif; ?>

                        <a href="<?= e(app_url('basket.php')) ?>" class="sa-btn sa-btn--outline">
                            &larr; Edit basket
                        </a>
                    </div>
                </form>
            </section>

            <aside class="sa-card" aria-label="Items to be requested">
                <h2 style="margin:0 0 0.85rem;font-size:1.15rem;color:var(--sa-text-heading);">Items in this request</h2>

                <?php foreach ($basket['items'] as $item): ?>
                    <div class="sa-summary-row">
                        <div>
                            <strong><?= (int) $item['quantity'] ?> &times; <?= e($item['name']) ?></strong>
                            <div style="font-size:0.82rem;color:var(--sa-text-muted);">
                                <?= e(format_peso($item['price'])) ?> each
                            </div>
                        </div>
                        <strong><?= e(format_peso($item['subtotal'])) ?></strong>
                    </div>
                <?php endforeach; ?>

                <div class="sa-summary-row sa-summary-row--total">
                    <span>Total Amount</span>
                    <span><?= e(format_peso($basket['total_amount'])) ?></span>
                </div>
            </aside>
        </div>
    <?php endif; ?>
</main>

<?php
include __DIR__ . '/includes/components/bottom_nav.php';
include __DIR__ . '/includes/components/footer_scripts.php';
?>
