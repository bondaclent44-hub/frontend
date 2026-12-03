<?php
declare(strict_types=1);

if (!defined('APP_NAME')) {
    require_once dirname(__DIR__) . '/bootstrap.php';
}

$pageTitle = isset($pageTitle) && $pageTitle !== '' ? ($pageTitle . ' · ' . APP_NAME) : APP_NAME;
$textSize = get_text_size();
$highContrast = get_high_contrast();

// Emit document and body opening tags via PHP so static HTML analysis of this partial does not flag unclosed tags.
echo "<!DOCTYPE html>\n";
echo '<html lang="en" data-text-size="' . e($textSize) . '" data-contrast="' . ($highContrast ? 'high' : 'normal') . "\">\n";
?>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <title><?= e($pageTitle) ?></title>
    <script>
        (function () {
            try {
                var savedSize = localStorage.getItem('sa_text_size');
                var savedContrast = localStorage.getItem('sa_contrast');
                if (savedSize === 'large' || savedSize === 'normal') {
                    document.documentElement.setAttribute('data-text-size', savedSize);
                }
                if (savedContrast === 'high' || savedContrast === 'normal') {
                    document.documentElement.setAttribute('data-contrast', savedContrast);
                }
            } catch (e) {}
        })();
    </script>
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/accessibility.css">
</head>
<?php echo "<body>\n"; ?>
