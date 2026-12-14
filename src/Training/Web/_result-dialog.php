<?php

declare(strict_types=1);

/**
 * The View Details dialog of Testing Results (Agent and Trainee panels): the attempt's own result page in a frame.
 * Opened, filled and emptied by `assets/ai-training/training.js`.
 */
?>
<dialog class="source-modal aot-dialog aot-result-dialog" id="aot-result-dialog" data-aot-result-dialog aria-labelledby="aot-result-title">
    <div class="source-modal__head">
        <h2 class="source-modal__title" id="aot-result-title">Training result</h2>
        <button class="source-modal__close" type="button" data-aot-result-close aria-label="Close">&times;</button>
    </div>
    <div class="source-modal__body aot-result-dialog__body">
        <p class="aot-empty" data-aot-result-loading>Loading…</p>
        <div class="alert alert--error" data-aot-result-error hidden>
            <span data-aot-result-error-text>This result could not be opened here.</span>
            <a href="#" data-aot-result-full>Open the full result page</a>
        </div>
        <iframe class="aot-result-dialog__frame" title="Training result" data-aot-result-frame></iframe>
    </div>
</dialog>
