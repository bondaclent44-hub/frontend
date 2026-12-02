<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$productId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$product = repo_get_product_by_id($productId);

$pageTitle = $product ? $product['name'] : 'Product not found';
$backUrl = 'browse.php';

include __DIR__ . '/includes/components/head.php';
include __DIR__ . '/includes/components/topbar.php';
?>
<main class="sa-page-wrap sa-page-wrap--narrow" role="main">
    <?php include __DIR__ . '/includes/components/alerts.php'; ?>

    <div style="margin-bottom: 1rem;">
        <a href="<?= e(app_url('browse.php')) ?>" class="sa-btn sa-btn--outline sa-btn--sm">&larr; Back to catalog</a>
    </div>

    <?php if ($product === null): ?>
        <section class="sa-empty-state" role="alert">
            <h1 class="sa-empty-state__title">Product not found</h1>
            <p class="sa-empty-state__desc">
                The requested product record does not exist or is no longer active in the SmartAssist catalog.
            </p>
            <div class="sa-empty-state__actions">
                <a href="<?= e(app_url('browse.php')) ?>" class="sa-btn sa-btn--yellow">Browse all products</a>
            </div>
        </section>
    <?php else: ?>
        <?php
        $avail = effective_availability($product);
        $availLabel = availability_label($avail);
        $purchasable = is_product_purchasable($product);
        $stock = (int) $product['stock_quantity'];
        $imageUrl = resolve_product_image($product['image_path'] ?? null);
        $currentUrl = app_url('product.php', ['id' => (int) $product['id']]);
        ?>
        <section class="sa-card">
            <div class="sa-detail-grid">
                <div class="sa-detail-media sa-product-card__media--<?= e($avail) ?>">
                    <span class="sa-status-badge sa-status-badge--<?= e($avail) ?>" style="position:absolute;top:14px;left:14px;">
                        <?= e($availLabel) ?>
                    </span>

                    <?php if ($imageUrl !== null): ?>
                        <img src="<?= e($imageUrl) ?>" alt="<?= e($product['name']) ?>" style="max-height:260px;object-fit:contain;">
                    <?php else: ?>
                        <span style="width:96px;height:96px;display:inline-block;margin-bottom:0.75rem;" aria-hidden="true">
                            <?= category_icon_svg((string) ($product['category_slug'] ?? '')) ?>
                        </span>
                        <span style="font-weight:700;color:var(--sa-text-muted);text-align:center;">
                            <?= e($product['name']) ?>
                        </span>
                    <?php endif; ?>
                </div>

                <div>
                    <p class="sa-eyebrow"><?= e($product['category_name']) ?></p>
                    <?php if (!empty($product['brand'])): ?>
                        <p style="margin:0 0 0.25rem;font-weight:700;color:var(--sa-text-muted);"><?= e($product['brand']) ?></p>
                    <?php endif; ?>

                    <h1 class="sa-title" style="font-size:1.85rem;"><?= e($product['name']) ?></h1>
                    <p class="sa-detail-price"><?= e(format_peso($product['price'])) ?></p>

                    <?php if (!empty($product['description'])): ?>
                        <p style="margin:0 0 1rem;color:var(--sa-text);"><?= nl2br(e($product['description'])) ?></p>
                    <?php else: ?>
                        <p style="margin:0 0 1rem;color:var(--sa-text-muted);">No additional product description recorded.</p>
                    <?php endif; ?>

                    <div class="sa-detail-specs">
                        <div>
                            <div class="sa-detail-spec__label">Availability</div>
                            <div class="sa-detail-spec__value">
                                <?= e($availLabel) ?>
                                <?php if ($purchasable): ?>
                                    (<?= $stock ?> in stock)
                                <?php endif; ?>
                            </div>
                        </div>

                        <div>
                            <div class="sa-detail-spec__label">Floor &amp; Section</div>
                            <div class="sa-detail-spec__value">
                                <?= e(implode(' · ', array_filter([$product['floor_label'] ?? null, $product['section_label'] ?? null])) ?: '—') ?>
                            </div>
                        </div>

                        <div>
                            <div class="sa-detail-spec__label">Aisle &amp; Shelf</div>
                            <div class="sa-detail-spec__value">
                                <?= e(implode(' · ', array_filter([$product['aisle_label'] ?? null, $product['shelf_label'] ?? null])) ?: '—') ?>
                            </div>
                        </div>

                        <div>
                            <div class="sa-detail-spec__label">SKU</div>
                            <div class="sa-detail-spec__value"><?= e($product['sku'] ?: '—') ?></div>
                        </div>
                    </div>

                    <?php if (!empty($product['location_note'])): ?>
                        <div class="sa-alert sa-alert--warning"><?= e($product['location_note']) ?></div>
                    <?php elseif ($avail === 'low_stock'): ?>
                        <div class="sa-alert sa-alert--warning">Low stock item: a staff member will confirm exact shelf availability during retrieval.</div>
                    <?php endif; ?>

                    <?php if ($purchasable): ?>
                        <form method="post" action="api/basket.php" data-prevent-double-submit>
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="add">
                            <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
                            <input type="hidden" name="return_url" value="<?= e($currentUrl) ?>">

                            <div style="display:flex;align-items:center;gap:1rem;flex-wrap:wrap;margin-bottom:1rem;">
                                <label for="detail-qty" style="font-weight:700;">Quantity</label>
                                <div class="sa-qty-control" data-qty-stepper>
                                    <button type="button" class="sa-qty-btn" data-qty-dec aria-label="Decrease quantity">&minus;</button>
                                    <input
                                        id="detail-qty"
                                        type="number"
                                        name="quantity"
                                        value="1"
                                        min="1"
                                        max="<?= min(99, $stock) ?>"
                                        class="sa-qty-value"
                                        style="width:58px;border:none;background:transparent;"
                                    >
                                    <button type="button" class="sa-qty-btn" data-qty-inc aria-label="Increase quantity">+</button>
                                </div>
                            </div>

                            <div style="display:flex;gap:0.75rem;flex-wrap:wrap;">
                                <button type="submit" class="sa-btn sa-btn--yellow" data-loading-text="Adding...">
                                    Add to basket
                                </button>
                                <a href="<?= e(app_url('basket.php')) ?>" class="sa-btn sa-btn--green">
                                    View basket &rarr;
                                </a>
                            </div>
                        </form>
                    <?php else: ?>
                        <div class="sa-alert sa-alert--error">
                            This product is currently out of stock and cannot be added to your request.
                        </div>
                        <a href="<?= e(app_url('help.php', ['back' => $currentUrl])) ?>" class="sa-btn sa-btn--outline">
                            Ask staff about restocking
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </section>
    <?php endif; ?>
</main>

<?php
include __DIR__ . '/includes/components/bottom_nav.php';
include __DIR__ . '/includes/components/footer_scripts.php';
?>
