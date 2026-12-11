<?php

declare(strict_types=1);

use App\Training\Domain\TrainingAttempt;
use App\Training\Web\TrainingAsset;
use App\Training\Web\TrainingSurface;
use Yiisoft\Html\Html;

/**
 * The AI Order Training session: three steps on the left, the AI customer call widget on the right.
 * Nothing about the order itself is on this page — not the items, not the customer, not the prompt.
 *
 * @var Yiisoft\View\WebView $this
 * @var Yiisoft\Assets\AssetManager $assetManager
 * @var Yiisoft\Yii\View\Renderer\Csrf $csrf
 * @var TrainingSurface $surface
 * @var TrainingAttempt $attempt
 * @var string $storeName
 * @var array<string, string> $urls
 * @var array<string, int> $limits
 * @var bool $voiceReady
 * @var array{id: string, label: string, model: string, voice: string, configured: bool} $provider the attempt's own AI voice provider
 */

$assetManager->register(TrainingAsset::class);
$this->setTitle('AI Order Training — order #' . $attempt->sourceOrderId);
$this->setParameter('breadcrumbs', [
    ['label' => 'AI Order Training', 'route' => $surface->indexRoute],
    ['label' => 'Order #' . $attempt->sourceOrderId],
]);
?>
<div class="aot aot-session" data-aot data-aot-session
     data-urls="<?= Html::encodeAttribute(json_encode($urls, JSON_THROW_ON_ERROR)) ?>"
     data-limits="<?= Html::encodeAttribute(json_encode($limits, JSON_THROW_ON_ERROR)) ?>"
     data-provider="<?= Html::encodeAttribute(json_encode($provider, JSON_THROW_ON_ERROR)) ?>"
     data-call-status="<?= Html::encodeAttribute($attempt->callStatus) ?>"
     data-status="<?= Html::encodeAttribute($attempt->status) ?>">
    <?= $csrf->hiddenInput() ?>
    <div class="aot-session__bar">
        <a class="aot-session__back" href="<?= Html::encodeAttribute($urls['back']) ?>">← AI Order Training</a>
        <h1 class="aot-session__title"><?= Html::encode($storeName) ?> · Order #<?= Html::encode((string) $attempt->sourceOrderId) ?></h1>
        <span class="badge badge--info" data-session-status><?= Html::encode($attempt->statusLabel()) ?></span>
    </div>

    <div class="aot-session__grid">
        <section class="card aot-steps">
            <h2 class="aot-steps__title">Your training</h2>
            <ol class="aot-steps__list">
                <li><strong>Talk to the customer.</strong> Press <em>Start Call</em> and greet the customer as you would answer the phone. Then ask what you need to know — pickup or delivery, the items, sizes and extras, name, address and payment — and read the order back.</li>
                <li><strong>Enter the order.</strong> Press <em>Open Practice Order</em>, sign in with your Order58 login, enter the order you heard and submit it. The call keeps running.</li>
                <li><strong>Finish and see your result.</strong> Come back here and press <em>Finish Training</em>.</li>
            </ol>
            <p class="aot-steps__note">The order details stay hidden until you finish.</p>
            <p class="aot-steps__note" data-session-provider>AI customer: <?= Html::encode($provider['label']) ?> · <?= Html::encode($provider['model']) ?></p>
            <p class="alert alert--warning" data-session-note hidden></p>
        </section>

        <aside class="aot-call" data-call aria-label="AI customer call">
            <header class="aot-call__head">
                <span class="aot-call__avatar" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="22" height="22"><path fill="currentColor" d="M12 12a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9Zm0 2c-4.2 0-8 2.1-8 5v1.5h16V19c0-2.9-3.8-5-8-5Z"/></svg>
                </span>
                <div class="aot-call__who">
                    <strong>AI Customer</strong>
                    <span data-call-state>Ready to call</span>
                </div>
                <button class="aot-call__min" type="button" data-call-min aria-label="Minimize">–</button>
            </header>
            <div class="aot-call__body" data-call-body>
                <canvas class="aot-call__wave" data-call-wave width="320" height="44" aria-hidden="true"></canvas>
                <div class="aot-call__controls">
                    <span class="aot-call__timer" data-call-timer>00:00</span>
                    <button class="btn btn--primary aot-call__start" type="button" data-call-start<?= $voiceReady && $attempt->isOpen() ? '' : ' disabled' ?>>📞 Start Call</button>
                    <button class="aot-call__icon" type="button" data-call-mute disabled aria-label="Mute microphone" title="Mute">🎤</button>
                    <button class="aot-call__icon aot-call__icon--end" type="button" data-call-end disabled aria-label="End call" title="End call">✕</button>
                </div>
                <p class="aot-rec-notice" data-call-recording hidden>This call is recorded for training review</p>
                <p class="aot-call__info" data-call-info hidden></p>
                <p class="alert alert--error aot-call__error" data-call-error hidden></p>
                <button class="aot-call__toggle" type="button" data-call-transcript-toggle aria-expanded="false">Show conversation</button>
                <ol class="aot-call__transcript" data-call-transcript hidden></ol>
            </div>
            <footer class="aot-call__foot">
                <button class="btn btn--primary aot-call__practice" type="button" data-session-practice<?= $attempt->isOpen() ? '' : ' disabled' ?>>↗ Open Practice Order</button>
                <p class="aot-call__hint">Opens the restaurant's Practice Order page in a new tab. The call keeps running.</p>
                <p class="alert alert--warning" data-practice-blocked hidden>
                    Your browser blocked the new tab. <a href="" target="_blank" rel="noopener noreferrer" data-practice-link>Open the Practice Order</a>.
                </p>
                <div class="aot-call__finish">
                    <button class="btn btn--success" type="button" data-session-finish<?= $attempt->isOpen() ? '' : ' disabled' ?>>🏁 Finish Training</button>
                    <button class="aot-call__cancel" type="button" data-session-cancel<?= $attempt->isOpen() ? '' : ' disabled' ?>>Cancel Training</button>
                </div>
            </footer>
        </aside>
    </div>
    <button class="aot-call__fab" type="button" data-call-restore hidden>📞 <span data-call-fab>AI Customer</span></button>
</div>
