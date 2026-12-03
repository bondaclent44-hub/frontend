<?php
declare(strict_types=1);

/**
 * Standard Kiosk Top Bar (SmartAssist brand + live basket counter).
 */
$currentScript = basename((string) ($_SERVER['PHP_SELF'] ?? 'index.php'));
$isPortalPage = in_array($currentScript, ['staff.php', 'admin.php', 'login.php', 'admin-login.php'], true);
$authUser = current_auth_user();
$basketCount = $basketCount ?? ($isPortalPage ? 0 : repo_get_basket_item_count(kiosk_session_token()));
$basketLabel = $basketCount === 1 ? '1 item in basket' : $basketCount . ' items in basket';
?>
<header class="sa-topbar" role="banner">
    <div class="sa-topbar__inner">
        <a href="<?= e(app_url($isPortalPage ? $currentScript : 'index.php')) ?>" class="sa-brand" aria-label="<?= e(APP_NAME) ?> home">
            <span class="sa-brand__mark" aria-hidden="true">S</span>
            <span class="sa-brand__text">
                <span class="sa-brand__name"><?= e(APP_NAME) ?></span>
            </span>
        </a>

        <?php if (!$isPortalPage): ?>
            <a href="<?= e(app_url('basket.php')) ?>" class="sa-basket-link" aria-label="View shopping basket">
                <span class="sa-basket-link__dot" aria-hidden="true"></span>
                <span data-basket-count-label><?= e($basketLabel) ?></span>
            </a>
        <?php elseif ($authUser !== null): ?>
            <span class="sa-badge sa-badge--info" style="font-size:0.85rem;padding:0.35rem 0.75rem;">
                <?= e($authUser['role']) ?>: <?= e($authUser['full_name']) ?>
            </span>
        <?php endif; ?>
    </div>
</header>
