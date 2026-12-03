<?php
declare(strict_types=1);

/**
 * Figma Dark-Green Bottom Navigation Bar
 * Contains: Back | Help | Active requests (N) | Text: Normal/Large | Higher contrast: Off/On
 */
$backUrl = safe_return_url($backUrl ?? 'index.php', 'index.php');
$currentScript = basename((string) ($_SERVER['PHP_SELF'] ?? 'index.php'));
$currentQuery = !empty($_SERVER['QUERY_STRING']) ? ('?' . $_SERVER['QUERY_STRING']) : '';
$currentRelativeUrl = safe_return_url($currentScript . $currentQuery, 'index.php');

$activeRequestsCount = $activeRequestsCount ?? repo_count_active_requests();
$textSize = get_text_size();
$highContrast = get_high_contrast();
$colorblindMode = get_colorblind_mode();
$ttsMode = get_tts_mode();
?>
<nav class="sa-bottom-nav" aria-label="Kiosk navigation and accessibility controls">
    <div class="sa-bottom-nav__inner">
        <a href="<?= e($backUrl) ?>" class="sa-bottom-nav__item" aria-label="Go back">
            <span aria-hidden="true">&larr;</span>
            <span>Back</span>
        </a>

        <a href="<?= e(app_url('help.php')) ?>" class="sa-bottom-nav__item<?= $currentScript === 'help.php' ? ' is-active' : '' ?>">
            <span aria-hidden="true">?</span>
            <span>Help</span>
        </a>

        <a href="<?= e(app_url('active-requests.php')) ?>" class="sa-bottom-nav__item<?= $currentScript === 'active-requests.php' ? ' is-active' : '' ?>">
            <span aria-hidden="true">&#128337;</span>
            <span>Active requests (<?= (int) $activeRequestsCount ?>)</span>
        </a>

        <form method="post" action="<?= e($currentRelativeUrl) ?>" class="sa-bottom-nav__form">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="sa_pref_action" value="toggle_text_size">
            <input type="hidden" name="return_url" value="<?= e($currentRelativeUrl) ?>">
            <button
                type="submit"
                class="sa-bottom-nav__item<?= $textSize === 'large' ? ' is-active' : '' ?>"
                data-toggle-text-size
                aria-pressed="<?= $textSize === 'large' ? 'true' : 'false' ?>"
            >Text: <?= $textSize === 'large' ? 'Large' : 'Normal' ?></button>
        </form>

        <form method="post" action="<?= e($currentRelativeUrl) ?>" class="sa-bottom-nav__form">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="sa_pref_action" value="toggle_contrast">
            <input type="hidden" name="return_url" value="<?= e($currentRelativeUrl) ?>">
            <button
                type="submit"
                class="sa-bottom-nav__item<?= $highContrast ? ' is-active' : '' ?>"
                data-toggle-contrast
                aria-pressed="<?= $highContrast ? 'true' : 'false' ?>"
            >Higher contrast: <?= $highContrast ? 'On' : 'Off' ?></button>
        </form>

        <form method="post" action="<?= e($currentRelativeUrl) ?>" class="sa-bottom-nav__form">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="sa_pref_action" value="toggle_colorblind">
            <input type="hidden" name="return_url" value="<?= e($currentRelativeUrl) ?>">
            <button
                type="submit"
                class="sa-bottom-nav__item<?= $colorblindMode ? ' is-active' : '' ?>"
                data-toggle-colorblind
                aria-pressed="<?= $colorblindMode ? 'true' : 'false' ?>"
            >Colorblind: <?= $colorblindMode ? 'On' : 'Off' ?></button>
        </form>

        <form method="post" action="<?= e($currentRelativeUrl) ?>" class="sa-bottom-nav__form">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="sa_pref_action" value="toggle_tts">
            <input type="hidden" name="return_url" value="<?= e($currentRelativeUrl) ?>">
            <button
                type="submit"
                class="sa-bottom-nav__item<?= $ttsMode ? ' is-active' : '' ?>"
                data-toggle-tts
                aria-pressed="<?= $ttsMode ? 'true' : 'false' ?>"
                title="When On: first tap reads aloud, second tap activates"
            >&#128266; TTS: <?= $ttsMode ? 'On' : 'Off' ?></button>
        </form>
    </div>
</nav>
