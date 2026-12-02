<?php
declare(strict_types=1);

/**
 * 5-Stage Request Progress Timeline Component (matches Figma Page 2 Top & Page 3 Bottom)
 * Expects `$allStatuses` (ordered by stage_order 1..5) and `$currentStageOrder` (int).
 */
$allStatuses = $allStatuses ?? repo_get_all_request_statuses();
$currentStageOrder = (int) ($currentStageOrder ?? 1);
?>
<ol class="sa-timeline" aria-label="Request progress stages">
    <?php foreach ($allStatuses as $stage): ?>
        <?php
        $order = (int) $stage['stage_order'];
        $stateClass = '';
        $ariaCurrent = '';
        if ($order < $currentStageOrder) {
            $stateClass = 'is-done';
        } elseif ($order === $currentStageOrder) {
            $stateClass = 'is-current';
            $ariaCurrent = ' aria-current="step"';
        }
        ?>
        <li class="sa-timeline__step <?= e($stateClass) ?>"<?= $ariaCurrent ?>>
            <span class="sa-timeline__circle" aria-hidden="true">
                <?php if ($order < $currentStageOrder): ?>
                    &#10003;
                <?php else: ?>
                    <?= $order ?>
                <?php endif; ?>
            </span>
            <span class="sa-timeline__label"><?= e($stage['label']) ?></span>
        </li>
    <?php endforeach; ?>
</ol>
