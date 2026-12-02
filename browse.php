<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$q = trim((string) ($_GET['q'] ?? ''));
$category = trim((string) ($_GET['category'] ?? 'all'));
$floor = trim((string) ($_GET['floor'] ?? 'all'));
$availability = trim((string) ($_GET['availability'] ?? 'all'));
$sort = trim((string) ($_GET['sort'] ?? 'name_asc'));
$limit = isset($_GET['limit']) ? max(BROWSE_PAGE_SIZE, min(100, (int) $_GET['limit'])) : BROWSE_PAGE_SIZE;

$allowedAvailability = ['all', 'in_stock', 'available', 'low_stock', 'out_of_stock'];
if (!in_array($availability, $allowedAvailability, true)) {
    $availability = 'all';
}

$allowedSorts = ['name_asc', 'name_desc', 'price_asc', 'price_desc', 'availability'];
if (!in_array($sort, $allowedSorts, true)) {
    $sort = 'name_asc';
}

$filters = [
    'q'            => $q,
    'category'     => $category,
    'floor'        => $floor,
    'availability' => $availability,
    'sort'         => $sort,
];

$categories = repo_get_categories();
$floors = repo_get_floors();
$totalCatalog = repo_get_total_catalog_count();
$catalogResult = repo_query_products($filters, $limit, 0);
$products = $catalogResult['items'];
$totalFiltered = $catalogResult['total_filtered'];
$hasMore = $catalogResult['has_more'];

$hasActiveFilters = ($q !== '' || $category !== 'all' || $floor !== 'all' || $availability !== 'all');

$pageTitle = 'Browse products';
$backUrl = 'index.php';

include __DIR__ . '/includes/components/head.php';
include __DIR__ . '/includes/components/topbar.php';
?>
<main class="sa-page-wrap" role="main">
    <?php include __DIR__ . '/includes/components/alerts.php'; ?>

    <div class="sa-step-pill" aria-label="Step 1 of 4: Browse products">
        <strong>Step 1 of 4</strong>
        <span aria-hidden="true">&middot;</span>
        <span>Browse products</span>
    </div>

    <div class="sa-browse-header">
        <div>
            <p class="sa-eyebrow">PRODUCT CATALOG</p>
            <h1 class="sa-title">Browse products</h1>
        </div>

        <form method="get" action="browse.php" class="sa-search-box" role="search" aria-label="Search products">
            <input type="hidden" name="category" value="<?= e($category) ?>">
            <input type="hidden" name="floor" value="<?= e($floor) ?>">
            <input type="hidden" name="availability" value="<?= e($availability) ?>">
            <input type="hidden" name="sort" value="<?= e($sort) ?>">
            <span class="sa-search-box__icon" aria-hidden="true">&#128269;</span>
            <label for="sa-search-input" class="sr-only">Search products</label>
            <input
                id="sa-search-input"
                type="search"
                name="q"
                value="<?= e($q) ?>"
                class="sa-search-box__input"
                placeholder="Search products"
            >
            <button type="submit" class="sa-search-box__submit">Search</button>
        </form>
    </div>

    <!-- Category Filter Strip matching Figma -->
    <div class="sa-category-strip" role="navigation" aria-label="Product categories">
        <a
            href="<?= e(app_url('browse.php', ['q' => $q, 'category' => 'all', 'floor' => $floor, 'availability' => $availability, 'sort' => $sort])) ?>"
            class="sa-category-pill<?= $category === 'all' ? ' is-active' : '' ?>"
            aria-current="<?= $category === 'all' ? 'page' : 'false' ?>"
        >All</a>

        <?php foreach ($categories as $cat): ?>
            <?php $isActive = ($category === $cat['slug']); ?>
            <a
                href="<?= e(app_url('browse.php', ['q' => $q, 'category' => $cat['slug'], 'floor' => $floor, 'availability' => $availability, 'sort' => $sort])) ?>"
                class="sa-category-pill<?= $isActive ? ' is-active' : '' ?>"
                aria-current="<?= $isActive ? 'page' : 'false' ?>"
            ><?= e($cat['name']) ?></a>
        <?php endforeach; ?>
    </div>

    <!-- Filter & Sort Bar -->
    <form method="get" action="browse.php" class="sa-filter-bar" aria-label="Filter and sort products">
        <input type="hidden" name="q" value="<?= e($q) ?>">
        <input type="hidden" name="category" value="<?= e($category) ?>">

        <div class="sa-filter-group">
            <label for="sa-floor-filter">Floor</label>
            <select id="sa-floor-filter" name="floor" class="sa-select" data-auto-submit-filter>
                <option value="all"<?= $floor === 'all' ? ' selected' : '' ?>>All</option>
                <?php foreach ($floors as $fl): ?>
                    <option value="<?= e($fl) ?>"<?= $floor === $fl ? ' selected' : '' ?>><?= e($fl) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="sa-filter-group">
            <label for="sa-availability-filter">Availability</label>
            <select id="sa-availability-filter" name="availability" class="sa-select" data-auto-submit-filter>
                <option value="all"<?= $availability === 'all' ? ' selected' : '' ?>>All</option>
                <option value="in_stock"<?= $availability === 'in_stock' ? ' selected' : '' ?>>In Stock (Available &amp; Low Stock)</option>
                <option value="available"<?= $availability === 'available' ? ' selected' : '' ?>>Available</option>
                <option value="low_stock"<?= $availability === 'low_stock' ? ' selected' : '' ?>>Low Stock</option>
                <option value="out_of_stock"<?= $availability === 'out_of_stock' ? ' selected' : '' ?>>Out of Stock</option>
            </select>
        </div>

        <div class="sa-filter-group">
            <label for="sa-sort-select">Sort by</label>
            <select id="sa-sort-select" name="sort" class="sa-select" data-auto-submit-filter>
                <option value="name_asc"<?= $sort === 'name_asc' ? ' selected' : '' ?>>Name (A&ndash;Z)</option>
                <option value="name_desc"<?= $sort === 'name_desc' ? ' selected' : '' ?>>Name (Z&ndash;A)</option>
                <option value="price_asc"<?= $sort === 'price_asc' ? ' selected' : '' ?>>Price: Low to High</option>
                <option value="price_desc"<?= $sort === 'price_desc' ? ' selected' : '' ?>>Price: High to Low</option>
                <option value="availability"<?= $sort === 'availability' ? ' selected' : '' ?>>Availability</option>
            </select>
        </div>

        <noscript>
            <button type="submit" class="sa-btn sa-btn--green sa-btn--sm">Apply filters</button>
        </noscript>

        <?php if ($hasActiveFilters): ?>
            <a href="<?= e(app_url('browse.php')) ?>" class="sa-btn sa-btn--outline sa-btn--sm">Reset filters</a>
        <?php endif; ?>
    </form>

    <div class="sa-catalog-meta">
        <span>
            Showing <strong id="sa-shown-count"><?= count($products) ?></strong> of <strong><?= (int) $totalFiltered ?></strong> products
            &middot; Prices are for reference only
        </span>
        <?php if ($totalCatalog > 0): ?>
            <a href="<?= e(app_url('basket.php')) ?>" style="font-weight:700;">Review basket &rarr;</a>
        <?php endif; ?>
    </div>

    <?php if ($totalCatalog === 0): ?>
        <section class="sa-empty-state" aria-label="Empty product catalog">
            <h2 class="sa-empty-state__title">No products available right now</h2>
            <p class="sa-empty-state__desc">
                Add products to <code>data/products.php</code> to display items in the SmartAssist kiosk catalog.
            </p>
            <div class="sa-empty-state__actions">
                <a href="<?= e(app_url('how-to-use.php', ['back' => 'browse.php'])) ?>" class="sa-btn sa-btn--outline">How to use this kiosk</a>
                <a href="<?= e(app_url('help.php', ['back' => 'browse.php'])) ?>" class="sa-btn sa-btn--yellow">Ask staff for help</a>
                <a href="<?= e(app_url('track.php')) ?>" class="sa-btn sa-btn--green">Track my request</a>
            </div>
        </section>
    <?php elseif (empty($products)): ?>
        <section class="sa-empty-state" aria-label="No matching products">
            <h2 class="sa-empty-state__title">No products match your current filters</h2>
            <p class="sa-empty-state__desc">
                Try clearing your search term, choosing a different category, or resetting availability and floor filters.
            </p>
            <div class="sa-empty-state__actions">
                <a href="<?= e(app_url('browse.php')) ?>" class="sa-btn sa-btn--yellow">Reset all filters</a>
                <a href="<?= e(app_url('help.php', ['back' => 'browse.php'])) ?>" class="sa-btn sa-btn--outline">Ask staff for help</a>
            </div>
        </section>
    <?php else: ?>
        <section id="sa-product-grid" class="sa-product-grid" aria-label="Products">
            <?php foreach ($products as $product): ?>
                <?php include __DIR__ . '/includes/components/product_card.php'; ?>
            <?php endforeach; ?>
        </section>

        <?php if ($hasMore): ?>
            <div class="sa-show-more-wrap">
                <a
                    id="sa-show-more-btn"
                    href="<?= e(app_url('browse.php', [
                        'q'            => $q,
                        'category'     => $category,
                        'floor'        => $floor,
                        'availability' => $availability,
                        'sort'         => $sort,
                        'limit'        => $limit + BROWSE_PAGE_SIZE,
                    ])) ?>"
                    class="sa-btn sa-btn--outline sa-btn--pill"
                    data-offset="<?= count($products) ?>"
                    data-limit="<?= (int) BROWSE_PAGE_SIZE ?>"
                    data-q="<?= e($q) ?>"
                    data-category="<?= e($category) ?>"
                    data-floor="<?= e($floor) ?>"
                    data-availability="<?= e($availability) ?>"
                    data-sort="<?= e($sort) ?>"
                >Show more products</a>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</main>

<?php
include __DIR__ . '/includes/components/bottom_nav.php';
include __DIR__ . '/includes/components/footer_scripts.php';
?>
