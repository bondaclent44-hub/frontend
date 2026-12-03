<?php
declare(strict_types=1);
?>
<div id="sa-toast-region" class="sa-toast-region" aria-live="polite" aria-atomic="true"></div>

<div id="sa-confirm-modal" class="sa-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="sa-confirm-modal-title" aria-describedby="sa-confirm-modal-desc">
    <div class="sa-modal">
        <h2 id="sa-confirm-modal-title" class="sa-modal__title">Please confirm</h2>
        <p id="sa-confirm-modal-desc" class="sa-modal__desc">Are you sure you want to continue?</p>
        <div class="sa-modal__actions">
            <button type="button" id="sa-confirm-modal-cancel" class="sa-btn sa-btn--outline sa-btn--sm">Cancel</button>
            <button type="button" id="sa-confirm-modal-proceed" class="sa-btn sa-btn--green sa-btn--sm">Confirm</button>
        </div>
    </div>
</div>

<script src="assets/js/app.js"></script>
<?php
// Close body and document opened in head.php without triggering unmatched closing tag errors in this partial.
echo "</body>\n</html>\n";
?>
