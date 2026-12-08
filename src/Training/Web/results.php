<?php

declare(strict_types=1);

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
 */

$assetManager->register(TrainingAsset::class);
$this->setTitle('Training results — order #' . $order->sourceOrderId);
$this->setParameter('breadcrumbs', [
    ['label' => 'AI Order Training', 'route' => $surface->indexRoute],
    ['label' => 'Results — order #' . $order->sourceOrderId],
]);
$duration = static fn(?int $s): string => $s === null ? '—' : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
?>
<div class="aot" data-aot>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Training results</h1>
        <p class="page-header__subtitle"><?= Html::encode($order->storeName) ?> · Order #<?= Html::encode((string) $order->sourceOrderId) ?></p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--secondary" href="<?= Html::encodeAttribute($urlGenerator->generate($surface->indexRoute)) ?>">Back to AI Order Training</a>
    </div>
</div>
<div class="card">
    <?php if ($attempts === []): ?>
        <p class="aot-empty">No training attempts yet. An attempt starts when its first AI customer call connects.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Attempt</th><th>Trainee</th><th>Role</th><th>Date</th><th>Call</th><th>Score</th><th>Status</th><th></th></tr></thead>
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
                    ?>
                    <tr>
                        <td>#<?= $seq[$who] ?></td>
                        <td><?= Html::encode($a->actorName !== '' ? $a->actorName : '—') ?></td>
                        <td><?= Html::encode(ucfirst(strtolower($a->actorType))) ?></td>
                        <td class="aot-nowrap"><?= Html::encode(($a->callStartedAt ?? $a->createdAt)->format('M j, Y g:i A')) ?> UTC</td>
                        <td><?= Html::encode($duration($a->callSeconds)) ?></td>
                        <td class="aot-strong"><?= $a->score === null ? '—' : Html::encode(rtrim(rtrim(number_format($a->score, 1), '0'), '.')) . '%' ?></td>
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
