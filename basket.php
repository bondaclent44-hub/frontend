<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$basket = repo_get_basket_summary(kiosk_session_token());
$basketCount = $basket['item_count'];

$pageTitle = 'Shopping basket';
$backUrl = 'browse.php';

include __DIR__ . '/includes/components/head.php';
include __DIR__ . '/includes/components/topbar.php';
?>
<main class="sa-page-wrap" role="main">
    <?php include __DIR__ . '/includes/components/alerts.php'; ?>

    <div class="sa-step-pill" aria-label="Step 2 of 4: Review basket">
        <strong>Step 2 of 4</strong>
        <span aria-hidden="true">&middot;</span>
        <span>Review basket</span>
    </div>

    <div class="sa-browse-header">
        <div>
            <p class="sa-eyebrow">REQUEST SUMMARY</p>
            <h1 class="sa-title">Your basket</h1>
            <p class="sa-subtitle">Review your selected items and quantities before choosing a handover point.</p>
        </div>

        <?php if (!empty($basket['items'])): ?>
            <form
                method="post"
                action="api/basket.php"
                data-confirm-title="Clear entire basket?"
                data-confirm-message="This will remove all items currently in your basket."
            >
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="clear">
                <input type="hidden" name="return_url" value="basket.php">
                <button type="submit" class="sa-btn sa-btn--danger-outline sa-btn--sm">Clear basket</button>
            </form>
        <?php endif; ?>
    </div>

    <?php if (empty($basket['items'])): ?>
        <section class="sa-empty-state">
            <h2 class="sa-empty-state__title">Your basket is empty</h2>
            <p class="sa-empty-state__desc">
                Add products from the SmartAssist catalog and a staff member will retrieve them for you.
            </p>
            <div class="sa-empty-state__actions">
                <a href="<?= e(app_url('browse.php')) ?>" class="sa-btn sa-btn--yellow">Browse products &rarr;</a>
                <a href="<?= e(app_url('track.php')) ?>" class="sa-btn sa-btn--outline">Track existing request</a>
            </div>
        </section>
    <?php else: ?>
        <?php if ($basket['has_issues']): ?>
            <div class="sa-alert sa-alert--error" role="alert">
                <div>
                    <strong>Please resolve availability issues before submitting:</strong>
                    <ul style="margin:0.4rem 0 0;padding-left:1.25rem;">
                        <?php foreach ($basket['issues'] as $issue): ?>
                            <li><?= e($issue) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        <?php endif; ?>

        <div class="sa-two-col">
            <section class="sa-basket-list" aria-label="Selected products">
                <?php foreach ($basket['items'] as $item): ?>
                    <?php
                    $pid = (int) $item['product_id'];
                    $qty = (int) $item['quantity'];
                    $stock = (int) $item['stock_quantity'];
                    $imageUrl = resolve_product_image($item['image_path'] ?? null);
                    $hasIssue = $item['issue'] !== null;
                    $avail = (string) $item['effective_availability'];
                    ?>
                    <article class="sa-basket-item<?= $hasIssue ? ' sa-basket-item--issue' : '' ?>">
                        <a href="<?= e(app_url('product.php', ['id' => $pid])) ?>" class="sa-basket-item__thumb" aria-label="View <?= e($item['name']) ?>">
                            <?php if ($imageUrl !== null): ?>
                                <img src="<?= e($imageUrl) ?>" alt="<?= e($item['name']) ?>">
                            <?php else: ?>
                                <?= category_icon_svg((string) ($item['category_slug'] ?? '')) ?>
                            <?php endif; ?>
                        </a>

                        <div>
                            <?php if (!empty($item['brand'])): ?>
                                <div style="font-size:0.78rem;font-weight:700;color:var(--sa-text-muted);"><?= e($item['brand']) ?></div>
                            <?php endif; ?>
                            <h2 style="margin:0 0 0.2rem;font-size:1.05rem;">
                                <a href="<?= e(app_url('product.php', ['id' => $pid])) ?>" style="color:inherit;"><?= e($item['name']) ?></a>
                            </h2>
                            <div style="font-size:0.88rem;color:var(--sa-text-muted);margin-bottom:0.35rem;">
                                Unit price: <strong><?= e(format_peso($item['price'])) ?></strong>
                                &middot;
                                <span class="sa-status-badge sa-status-badge--<?= e($avail) ?>"><?= e(availability_label($avail)) ?></span>
                            </div>
                            <?php if ($hasIssue): ?>
                                <div style="color:var(--sa-red);font-size:0.86rem;font-weight:700;">
                                    <?= e((string) $item['issue']) ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="sa-basket-item__controls" style="text-align:right;">
                            <div style="font-size:1.1rem;font-weight:900;color:var(--sa-green);margin-bottom:0.5rem;">
                                <?= e(format_peso($item['subtotal'])) ?>
                            </div>

                            <div style="display:flex;align-items:center;justify-content:flex-end;gap:0.5rem;flex-wrap:wrap;">
                                <div class="sa-qty-control" aria-label="Quantity for <?= e($item['name']) ?>">
                                    <form method="post" action="api/basket.php" style="margin:0;">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="update">
                                        <input type="hidden" name="product_id" value="<?= $pid ?>">
                                        <input type="hidden" name="quantity" value="<?= max(1, $qty - 1) ?>">
                                        <input type="hidden" name="return_url" value="basket.php">
                                        <button
                                            type="submit"
                                            class="sa-qty-btn"
                                            aria-label="Decrease quantity of <?= e($item['name']) ?>"
                                            <?= $qty <= 1 ? 'disabled' : '' ?>
                                        >&minus;</button>
                                    </form>

                                    <span class="sa-qty-value" aria-live="polite"><?= $qty ?></span>

                                    <form method="post" action="api/basket.php" style="margin:0;">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="update">
                                        <input type="hidden" name="product_id" value="<?= $pid ?>">
                                        <input type="hidden" name="quantity" value="<?= $qty + 1 ?>">
                                        <input type="hidden" name="return_url" value="basket.php">
                                        <button
                                            type="submit"
                                            class="sa-qty-btn"
                                            aria-label="Increase quantity of <?= e($item['name']) ?>"
                                            <?= ($qty >= $stock || $qty >= 99 || $avail === 'out_of_stock') ? 'disabled' : '' ?>
                                        >+</button>
                                    </form>
                                </div>

                                <form method="post" action="api/basket.php" style="margin:0;">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="remove">
                                    <input type="hidden" name="product_id" value="<?= $pid ?>">
                                    <input type="hidden" name="return_url" value="basket.php">
                                    <button type="submit" class="sa-btn sa-btn--danger-outline sa-btn--sm">Remove</button>
                                </form>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </section>

            <aside class="sa-card" aria-label="Order total summary">
                <h2 style="margin:0 0 0.85rem;font-size:1.2rem;color:var(--sa-text-heading);">Request Summary</h2>

                <div class="sa-summary-row">
                    <span>Distinct products</span>
                    <strong><?= (int) $basket['line_count'] ?></strong>
                </div>
                <div class="sa-summary-row">
                    <span>Total item quantity</span>
                    <strong><?= (int) $basket['item_count'] ?></strong>
                </div>
                <div class="sa-summary-row sa-summary-row--total">
                    <span>Total Amount</span>
                    <span><?= e(format_peso($basket['total_amount'])) ?></span>
                </div>

                <p style="font-size:0.84rem;color:var(--sa-text-muted);margin:0.75rem 0 1.15rem;">
                    Prices are for reference only and confirmed by store staff at handover. No hidden fees are added.
                </p>

                <div style="display:flex;flex-direction:column;gap:0.65rem;">
                    <?php if (!$basket['has_issues']): ?>
                        <a href="<?= e(app_url('checkout.php')) ?>" class="sa-btn sa-btn--yellow sa-btn--full">
                            Continue to handover details &rarr;
                        </a>
                    <?php else: ?>
                        <button type="button" class="sa-btn sa-btn--disabled sa-btn--full" disabled aria-disabled="true">
                            Resolve item issues to continue
                        </button>
                    <?php endif; ?>

                    <a href="<?= e(app_url('browse.php')) ?>" class="sa-btn sa-btn--outline sa-btn--full">
                        &larr; Continue browsing
                    </a>
                </div>
            </aside>
        </div>
    <?php endif; ?>
</main>

<?php
include __DIR__ . '/includes/components/bottom_nav.php';
include __DIR__ . '/includes/components/footer_scripts.php';
?>
