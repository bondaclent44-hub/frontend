<?php
declare(strict_types=1);

$flashes = consume_flashes();
if (!empty($flashes)):
?>
<div class="sa-alerts-stack" aria-live="polite">
    <?php foreach ($flashes as $flash): ?>
        <?php
        $type = in_array($flash['type'] ?? '', ['success', 'error', 'warning', 'info'], true)
            ? $flash['type']
            : 'info';
        $role = $type === 'error' ? 'alert' : 'status';
        ?>
        <div class="sa-alert sa-alert--<?= e($type) ?>" role="<?= e($role) ?>">
            <span><?= e((string) ($flash['message'] ?? '')) ?></span>
        </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>
