<?php

declare(strict_types=1);

use App\OrderTesting\Web\MoneyDisplay;
use App\Training\Domain\TrainingAttempt;
use App\Training\Domain\TrainingOrder;
use App\Training\Web\TrainingAsset;
use App\Training\Web\TrainingSurface;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * Every training attempt on one order that the reader may see (an agent: their own only).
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
 */

$assetManager->register(TrainingAsset::class);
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
<div class="aot" data-aot>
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
            <table class="table">
                <thead><tr><th>Attempt</th><th>Trainee</th><th>Role</th><th>Date</th><th>Call</th><th>AI provider</th><th>Score</th><th title="The total of the Practice Order entered in that attempt (the order's own total is above)">Total Amount</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php $seq = []; ?>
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
                        <td class="aot-nowrap"><?= Html::encode(($a->callStartedAt ?? $a->createdAt)->format('M j, Y g:i A')) ?> UTC</td>
                        <td><?= Html::encode($duration($a->callSeconds)) ?></td>
                        <td data-aot-provider="<?= Html::encodeAttribute($a->aiProvider) ?>"><?= Html::encode(TrainingAttempt::providerLabel($a->aiProvider)) ?><br><span class="aot-reason"><?= Html::encode($a->aiModel ?? 'model not recorded') ?></span></td>
                        <td class="aot-strong"><?= $a->score === null ? '—' : Html::encode(rtrim(rtrim(number_format($a->score, 1), '0'), '.')) . '%' ?></td>
                        <td class="aot-nowrap aot-amount" data-aot-total><?= $money($a->demoOrderId === null ? null : ($demoTotals[$a->demoOrderId] ?? null)) ?></td>
                        <td><span class="badge <?= $badge ?>"><?= Html::encode(TrainingAttempt::stageLabel($stage)) ?></span></td>
                        <td><a class="btn btn--secondary btn--sm" href="<?= Html::encodeAttribute($urlGenerator->generate($surface->resultRoute, ['attemptId' => $a->publicId])) ?>">View details</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
</div>
