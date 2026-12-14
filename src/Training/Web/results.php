<?php

declare(strict_types=1);

use App\OrderTesting\Web\MoneyDisplay;
use App\Training\Domain\CallRecording;
use App\Training\Domain\TrainingAttempt;
use App\Training\Domain\TrainingOrder;
use App\Training\Web\AdminTrainingAsset;
use App\Training\Web\TrainingAsset;
use App\Training\Web\TrainingSurface;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * Every training attempt on one order, for administrators and operation users (agents and trainees read
 * `panel/results.php`, their own attempts only).
 *
 * @var Yiisoft\View\WebView $this
 * @var Yiisoft\Assets\AssetManager $assetManager
 * @var UrlGeneratorInterface $urlGenerator
 * @var TrainingSurface $surface
 * @var TrainingOrder $order
 * @var list<TrainingAttempt> $attempts
 * @var DateTimeImmutable $now
 * @var int $staleSeconds seconds without a heartbeat before a live call counts as disconnected
 * @var string $providerFilter '' (all) or an AI provider id: only that provider's attempts are listed
 * @var array<int, ?string> $demoTotals each matched Practice Order's final total, by its id (as stored)
 * @var array<string, list<array{call: int, status: string, seconds: ?int, startedAt: DateTimeImmutable, url: string}>>|null $recordingPlayers
 *      administrators only (null for everybody else: no Recording column at all): each recorded attempt's playable calls
 * @var bool $admin read by an administrator: the compact layout ({@see AdminTrainingAsset})
 */

$assetManager->register(TrainingAsset::class);
if ($admin) {
    $assetManager->register(AdminTrainingAsset::class);
}
$this->setTitle('Training results — order #' . $order->sourceOrderId);
$this->setParameter('breadcrumbs', [
    ['label' => 'AI Order Training', 'route' => $surface->indexRoute],
    ['label' => 'Results — order #' . $order->sourceOrderId],
]);
$duration = static fn(?int $s): string => $s === null ? '—' : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
// An amount as the comparison pages print it (two decimals, rounded on the stored digits), in dollars; none: a dash.
$money = static function (?string $value): string {
    $shown = MoneyDisplay::amount($value);

    return $shown === null ? '—' : '$' . Html::encode($shown);
};
?>
<div class="aot<?= $admin ? ' aot-admin' : '' ?>" data-aot>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Training results</h1>
        <p class="page-header__subtitle"><?= Html::encode($order->storeName) ?> · Order #<?= Html::encode((string) $order->sourceOrderId) ?><?php if ($order->totalAmount !== null): ?> · <span data-aot-order-total>Order total <?= $money($order->totalAmount) ?></span><?php endif; ?></p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--secondary" href="<?= Html::encodeAttribute($urlGenerator->generate($surface->indexRoute)) ?>">Back to AI Order Training</a>
    </div>
</div>
<div class="card">
    <?php if ($attempts !== []): ?>
        <form class="aot-provider-filter" method="get" data-aot-provider-filter>
            <label class="field__label" for="aot-provider-filter">AI provider</label>
            <select class="field__control" id="aot-provider-filter" name="provider">
                <option value="">All providers</option>
                <?php foreach (['openai', 'gemini'] as $id): ?>
                    <option value="<?= $id ?>"<?= $providerFilter === $id ? ' selected' : '' ?>><?= Html::encode(TrainingAttempt::providerLabel($id)) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn--secondary btn--sm" type="submit">Filter</button>
        </form>
    <?php endif; ?>
    <?php if ($attempts === []): ?>
        <p class="aot-empty">No training attempts yet. An attempt starts when its first AI customer call connects.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table aot-results-table">
                <thead><tr><th>Attempt</th><th>Trainee</th><th>Role</th><th>Date</th><th>Call</th><th>AI provider</th><th>Score</th><th title="The total of the Practice Order entered in that attempt (the order's own total is above)">Total Amount</th><th>Status</th><?php if ($recordingPlayers !== null): ?><th>Recording</th><?php endif; ?><th></th></tr></thead>
                <tbody>
                <?php $seq = []; $recordingTitles = []; ?>
                <?php foreach ($attempts as $a): ?>
                    <?php
                    // Numbered per trainee, in the order their attempts started (counted attempts only).
                    $who = $a->actorType . ':' . $a->actorId;
                    $seq[$who] = ($seq[$who] ?? 0) + 1;
                    $stage = $a->stage($now, $staleSeconds);
                    $badge = match ($stage) {
                        'COMPLETED' => 'badge--success', 'AWAITING' => 'badge--warning', 'CANCELLED' => 'badge--muted', default => 'badge--info',
                    };
                    // Filtered out after numbering, so an attempt keeps its number whatever the filter.
                    if ($providerFilter !== '' && $a->aiProvider !== $providerFilter) {
                        continue;
                    }
                    ?>
                    <tr>
                        <td>#<?= $seq[$who] ?></td>
                        <td><?= Html::encode($a->actorName !== '' ? $a->actorName : '—') ?></td>
                        <td><?= Html::encode(ucfirst(strtolower($a->actorType))) ?></td>
                        <td class="aot-nowrap"><?= Html::encode(($a->callStartedAt ?? $a->createdAt)->format('M j, Y')) ?> <span class="aot-results__time"><?= Html::encode(($a->callStartedAt ?? $a->createdAt)->format('g:i A')) ?> UTC</span></td>
                        <td><?= Html::encode($duration($a->callSeconds)) ?></td>
                        <td data-aot-provider="<?= Html::encodeAttribute($a->aiProvider) ?>"><?= Html::encode(TrainingAttempt::providerLabel($a->aiProvider)) ?><br><span class="aot-reason"><?= Html::encode($a->aiModel ?? 'model not recorded') ?></span></td>
                        <td class="aot-strong"><?= $a->score === null ? '—' : Html::encode(rtrim(rtrim(number_format($a->score, 1), '0'), '.')) . '%' ?></td>
                        <td class="aot-nowrap aot-amount" data-aot-total><?= $money($a->demoOrderId === null ? null : ($demoTotals[$a->demoOrderId] ?? null)) ?></td>
                        <td><span class="badge <?= $badge ?>"><?= Html::encode(TrainingAttempt::stageLabel($stage)) ?></span></td>
                        <?php if ($recordingPlayers !== null): ?>
                            <td data-aot-rec-cell>
                                <?php if (($recordingPlayers[$a->publicId] ?? []) !== []): ?>
                                    <?php $recordingTitles[$a->publicId] = 'Attempt #' . $seq[$who] . ' · ' . ($a->actorName !== '' ? $a->actorName : '—'); ?>
                                    <button class="btn btn--secondary btn--sm aot-rec-play" type="button" data-aot-rec-open="aot-rec-<?= Html::encodeAttribute($a->publicId) ?>" title="Play the recorded call" aria-label="Play the recorded call">&#9654;</button>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                        <td><a class="btn btn--secondary btn--sm" href="<?= Html::encodeAttribute($urlGenerator->generate($surface->resultRoute, ['attemptId' => $a->publicId])) ?>">View details</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
</div>
<?php foreach ($recordingTitles ?? [] as $publicId => $title): ?>
    <?php $calls = $recordingPlayers[(string) $publicId] ?? []; $many = count($calls) > 1; ?>
    <dialog class="source-modal aot-dialog aot-rec-dialog" id="aot-rec-<?= Html::encodeAttribute($publicId) ?>" data-aot-rec-dialog aria-labelledby="aot-rec-title-<?= Html::encodeAttribute($publicId) ?>">
        <div class="source-modal__head">
            <h2 class="source-modal__title" id="aot-rec-title-<?= Html::encodeAttribute($publicId) ?>">Training call recording</h2>
            <button class="source-modal__close" type="button" data-aot-rec-close aria-label="Close">&times;</button>
        </div>
        <div class="source-modal__body aot-dialog__body">
            <p class="aot-recording__label aot-rec-dialog__who"><?= Html::encode($title) ?></p>
            <?php foreach ($calls as $r): ?>
                <div class="aot-recording__call" data-aot-recording-call="<?= $r['call'] ?>">
                    <p class="aot-recording__label"><?= Html::encode(($many ? 'Call ' . $r['call'] . ' · ' : '') . $r['startedAt']->format('M j, Y g:i A') . ' UTC'
                        . ($r['seconds'] !== null ? ' · ' . sprintf('%02d:%02d', intdiv($r['seconds'], 60), $r['seconds'] % 60) : '')
                        . ($r['status'] === CallRecording::PARTIAL ? ' · partial (the end of the call was not saved)' : '')) ?></p>
                    <audio class="aot-recording__player" controls preload="none" src="<?= Html::encodeAttribute($r['url']) ?>" data-aot-recording-player></audio>
                    <div class="aot-recording__tools"><label class="aot-recording__speed">Speed
                        <select data-aot-recording-speed aria-label="Playback speed"><option value="0.75">0.75×</option><option value="1" selected>1×</option><option value="1.25">1.25×</option><option value="1.5">1.5×</option><option value="2">2×</option></select></label>
                        <a class="btn btn--secondary btn--sm" href="<?= Html::encodeAttribute($r['url'] . '?download=1') ?>">Download</a></div>
                </div>
            <?php endforeach; ?>
        </div>
    </dialog>
<?php endforeach; ?>
