<?php

declare(strict_types=1);

use Yiisoft\Html\Html;

/**
 * "AI Tool Settings": the reader's own AI voice provider for new trainings. One dialog for every listing — the
 * staff page, and the Agent and Trainee Panels'. Names only: no key, no configuration value.
 *
 * @var array{current: string, providers: list<array{id: string, label: string, model: string, configured: bool, problem: ?string}>} $aiProviders
 * @var array{id: string, label: string, model: string, configured: bool, problem: ?string} $currentProvider
 * @var string $settingsUrl where the choice is saved (the reader's own mount)
 * @var string $closeUrl the page itself, for Close without scripts
 * @var string $csrfField
 */
?>
<dialog class="source-modal aot-dialog aot-provider-dialog" id="aot-provider-dialog" data-practice-dialog aria-labelledby="aot-provider-title">
    <div class="source-modal__head">
        <h2 class="source-modal__title" id="aot-provider-title">AI Tool Settings</h2>
        <a class="source-modal__close" href="<?= Html::encodeAttribute($closeUrl) ?>" data-practice-dialog-close aria-label="Close">&times;</a>
    </div>
    <div class="source-modal__body aot-dialog__body">
        <form class="aot-provider-form" method="post" action="<?= Html::encodeAttribute($settingsUrl) ?>" data-aot-provider-form>
            <?= $csrfField ?>
            <div class="field">
                <label class="field__label" for="aot-provider-select">Select AI Provider</label>
                <select class="field__control" id="aot-provider-select" name="ai_provider" required data-aot-provider-select>
                    <?php foreach ($aiProviders['providers'] as $p): ?>
                        <option value="<?= Html::encodeAttribute($p['id']) ?>"
                                data-model="<?= Html::encodeAttribute($p['model']) ?>"
                                data-configured="<?= $p['configured'] ? '1' : '0' ?>"
                                data-problem="<?= Html::encodeAttribute((string) $p['problem']) ?>"<?= $p['id'] === $currentProvider['id'] ? ' selected' : '' ?>>
                            <?= Html::encode($p['label']) ?><?= $p['configured'] ? '' : ' (not configured)' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <dl class="aot-provider-form__info">
                <div>
                    <dt>Model</dt>
                    <dd data-aot-provider-model><?= Html::encode($currentProvider['model']) ?></dd>
                </div>
            </dl>
            <p class="field__hint">
                Applies to your new trainings. A training you have already started keeps the provider and model it
                began with, including Continue Training and Call Again.
            </p>
            <p class="alert alert--warning" data-aot-provider-problem<?= $currentProvider['configured'] ? ' hidden' : '' ?>>
                <?= Html::encode($currentProvider['configured'] ? '' : $currentProvider['label'] . ' is not configured on this server. ' . (string) $currentProvider['problem']) ?>
            </p>
            <div class="aot-sync-form__actions">
                <button class="btn btn--secondary" type="button" data-practice-dialog-close>Cancel</button>
                <button class="btn btn--primary" type="submit" data-busy-label="Saving…" data-aot-provider-save>Save Settings</button>
            </div>
        </form>
    </div>
</dialog>
