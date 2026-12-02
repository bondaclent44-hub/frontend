<?php
declare(strict_types=1);

/**
 * Standard Kiosk Top Bar (SmartAssist brand + live basket counter).
 */
$basketCount = $basketCount ?? repo_get_basket_item_count(kiosk_session_token());
$basketLabel = $basketCount === 1 ? '1 item in basket' : $basketCount . ' items in basket';
?>
<header class="sa-topbar" role="banner">
    <div class="sa-topbar__inner">
        <a href="<?= e(app_url('index.php')) ?>" class="sa-brand" aria-label="<?= e(APP_NAME) ?> home">
            <span class="sa-brand__mark" aria-hidden="true">S</span>
            <span class="sa-brand__text">
                <span class="sa-brand__name"><?= e(APP_NAME) ?></span>
            </span>
        </a>

        <a href="<?= e(app_url('basket.php')) ?>" class="sa-basket-link" aria-label="View shopping basket">
            <span class="sa-basket-link__dot" aria-hidden="true"></span>
            <span data-basket-count-label><?= e($basketLabel) ?></span>
        </a>
    </div>
</header>
