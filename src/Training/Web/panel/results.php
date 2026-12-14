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
 * One order's attempts in the Agent and Trainee Panels: the reader's own, in the order they were made, each with its
 * status, score and result — the same list as the staff page (`../results.php`), without the columns that only say
 * "you" to the person reading (trainee, role) and without recordings, which are the administrators'.
 *
 * @var Yiisoft\View\WebView $this
 * @var UrlGeneratorInterface $urlGenerator
 * @var Yiisoft\Assets\AssetManager $assetManager
 * @var TrainingSurface $surface
 * @var TrainingOrder $order
 * @var list<TrainingAttempt> $attempts
 * @var DateTimeImmutable $now
 * @var int $staleSeconds
 * @var string $providerFilter '' | 'openai' | 'gemini'
 * @var array<int, ?string> $demoTotals
 */

$assetManager->register(TrainingAsset::class);
$this->setTitle('Your attempts — order #' . $order->sourceOrderId);

$money = static function (?string $value): string {
    $shown = MoneyDisplay::amount($value);

    return $shown === null ? '—' : '$' . Html::encode($shown);
};
$indexUrl = $urlGenerator->generate($surface->indexRoute);
// The order on the training list, where its Start / Continue Training / Train Again button is.
$orderUrl = $indexUrl . '?' . http_build_query(['source' => $order->source->value, 'store' => $order->accountId, 'order' => $order->sourceOrderId]);
// Somebody who trained in both roles (a trainee who became an agent) sees which attempt was made as which.
$roles = [];
$open = false;
foreach ($attempts as $attempt) {
    $roles[$attempt->actorType] = true;
    $open = $open || ($attempt->isOpen() && $attempt->isStarted());
}
?>
<div class="aot tr-page" data-aot>
<header class="tr-head">
    <div>
        <a class="tr-back" href="<?= Html::encodeAttribute($indexUrl) ?>"><span aria-hidden="true">←</span> AI Order Training</a>
        <h1 class="tr-head__title">Your attempts on order #<?= Html::encode((string) $order->sourceOrderId) ?></h1>
        <p class="tr-head__lead"><?= Html::encode($order->storeName) ?><?php if ($order->totalAmount !== null): ?> · <span data-aot-order-total>Order total <?= $money($order->totalAmount) ?></span><?php endif; ?></p>
    </div>
    <a class="btn btn--primary" href="<?= Html::encodeAttribute($orderUrl) ?>" data-tr-train-order><?= $open ? 'Continue this order' : 'Train on this order' ?></a>
</header>

<section class="card aot-list tr-orders" aria-label="Attempts">
    <?php if ($attempts === []): ?>
        <div class="tr-empty"><h2>No training attempts yet</h2><p>An attempt starts when your first call with the AI customer connects.</p></div>
    <?php else: ?>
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
        <div class="table-wrap aot-table-wrap">
            <table class="table aot-table tr-table tr-table--attempts">
                <thead><tr><th scope="col">Attempt</th><th scope="col">Date</th><th scope="col">Status</th><th scope="col">Score</th><th scope="col">Call time</th><th scope="col" title="The total of the order you entered in that attempt">Your total</th><th scope="col"><span class="util-visually-hidden">Details</span></th></tr></thead>
                <tbody>
                <?php foreach ($attempts as $i => $a): ?>
                    <?php
                    // Numbered before filtering, so an attempt keeps its number whatever the filter.
                    if ($providerFilter !== '' && $a->aiProvider !== $providerFilter) {
                        continue;
                    }
                    $stage = $a->stage($now, $staleSeconds);
                    $at = $a->callStartedAt ?? $a->createdAt;
                    ?>
                    <tr>
                        <td data-label="Attempt" data-aot-provider="<?= Html::encodeAttribute($a->aiProvider) ?>"><span class="aot-strong">#<?= $i + 1 ?></span> <span class="tr-sub" title="<?= Html::encodeAttribute($a->aiModel ?? 'model not recorded') ?>"><?= Html::encode(TrainingAttempt::providerLabel($a->aiProvider)) ?></span><?php if (count($roles) > 1): ?><span class="tr-sub" data-tr-role>as <?= Html::encode(ucfirst(strtolower($a->actorType))) ?></span><?php endif; ?></td>
                        <td data-label="Date"><?= Html::encode($at->format('M j, Y')) ?> <span class="tr-sub"><?= Html::encode($at->format('g:i A')) ?> UTC</span></td>
                        <td data-label="Status"><span class="aot-stage aot-stage--<?= Html::encodeAttribute(strtolower($stage)) ?>"><?= Html::encode(TrainingAttempt::listLabel($stage)) ?></span></td>
                        <td data-label="Score" class="aot-strong"><?= $a->score === null ? '—' : Html::encode(rtrim(rtrim(number_format($a->score, 1), '0'), '.')) . '%' ?></td>
                        <td data-label="Call time"><?= $a->callSeconds === null ? '—' : Html::encode(sprintf('%d:%02d', intdiv($a->callSeconds, 60), $a->callSeconds % 60)) ?></td>
                        <td data-label="Your total" class="aot-nowrap aot-amount" data-aot-total><?= $money($a->demoOrderId === null ? null : ($demoTotals[$a->demoOrderId] ?? null)) ?></td>
                        <td class="tr-action"><a class="btn btn--secondary btn--sm" href="<?= Html::encodeAttribute($urlGenerator->generate($surface->resultRoute, ['attemptId' => $a->publicId])) ?>">View details<span class="util-visually-hidden"> of attempt <?= $i + 1 ?></span></a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
</div>
