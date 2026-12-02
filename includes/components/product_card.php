<?php
declare(strict_types=1);

/**
 * Reusable Figma Product Card Component
 * Expects `$product` associative array from `repo_query_products()`.
 */
$pid = (int) $product['id'];
$avail = effective_availability($product);
$availLabel = availability_label($avail);
$purchasable = is_product_purchasable($product);
$imageUrl = resolve_product_image($product['image_path'] ?? null);
$detailUrl = app_url('product.php', ['id' => $pid]);
$returnUrl = safe_return_url(
    basename((string) ($_SERVER['PHP_SELF'] ?? 'browse.php'))
    . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : ''),
    'browse.php'
);

$floorParts = array_filter([
    $product['floor_label'] ?? null,
    $product['section_label'] ?? null,
], static fn($v) => $v !== null && trim((string) $v) !== '');

$aisleParts = array_filter([
    $product['aisle_label'] ?? null,
    $product['shelf_label'] ?? null,
], static fn($v) => $v !== null && trim((string) $v) !== '');
?>
<article class="sa-product-card" data-product-id="<?= $pid ?>">
    <a href="<?= e($detailUrl) ?>" class="sa-product-card__media sa-product-card__media--<?= e($avail) ?>" aria-label="View details for <?= e($product['name']) ?>">
        <span class="sa-status-badge sa-status-badge--<?= e($avail) ?>"><?= e($availLabel) ?></span>

        <?php if ($imageUrl !== null): ?>
            <img src="<?= e($imageUrl) ?>" alt="<?= e($product['name']) ?>" class="sa-product-card__img" loading="lazy">
        <?php else: ?>
            <span class="sa-product-card__icon" aria-hidden="true">
                <?= category_icon_svg((string) ($product['category_slug'] ?? '')) ?>
            </span>
            <span class="sa-product-card__media-caption"><?= e($product['name']) ?></span>
        <?php endif; ?>
    </a>

    <div class="sa-product-card__body">
        <?php if (!empty($product['brand'])): ?>
            <p class="sa-product-card__brand"><?= e($product['brand']) ?></p>
        <?php endif; ?>

        <h3 class="sa-product-card__name">
            <a href="<?= e($detailUrl) ?>"><?= e($product['name']) ?></a>
        </h3>

        <p class="sa-product-card__price"><?= e(format_peso($product['price'])) ?></p>

        <?php if (!empty($floorParts) || !empty($aisleParts)): ?>
            <div class="sa-product-card__loc">
                <?php if (!empty($floorParts)): ?>
                    <div><?= e(implode(' · ', $floorParts)) ?></div>
                <?php endif; ?>
                <?php if (!empty($aisleParts)): ?>
                    <div><?= e(implode(' · ', $aisleParts)) ?></div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($product['location_note'])): ?>
            <p class="sa-product-card__note"><?= e($product['location_note']) ?></p>
        <?php elseif ($avail === 'low_stock'): ?>
            <p class="sa-product-card__note">Staff will confirm the location.</p>
        <?php endif; ?>

        <div class="sa-product-card__footer">
            <?php if ($purchasable): ?>
                <form method="post" action="api/basket.php" data-ajax-add-basket>
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="add">
                    <input type="hidden" name="product_id" value="<?= $pid ?>">
                    <input type="hidden" name="quantity" value="1">
                    <input type="hidden" name="return_url" value="<?= e($returnUrl) ?>">
                    <button type="submit" class="sa-btn sa-btn--yellow sa-btn--full sa-btn--sm">
                        Add to basket
                    </button>
                </form>
            <?php else: ?>
                <button type="button" class="sa-btn sa-btn--disabled sa-btn--full sa-btn--sm" disabled aria-disabled="true">
                    Unavailable
                </button>
            <?php endif; ?>

            <a href="<?= e($detailUrl) ?>" class="sa-product-card__details-link">View details</a>
        </div>
    </div>
</article>
