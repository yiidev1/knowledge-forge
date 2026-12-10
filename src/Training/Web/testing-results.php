<?php

declare(strict_types=1);

use App\OrderTesting\Web\MoneyDisplay;
use App\Training\Web\TrainingAsset;
use App\Training\Web\TrainingSurface;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * Testing Results (Agent and Trainee panels): the reader's own completed trainings, one group per order practised
 * (Order No. and Store once, each attempt on its own row), newest practice first, with the Average Call Time of all
 * of them. View Details opens the attempt's existing result page in a dialog on this page.
 *
 * @var Yiisoft\View\WebView $this
 * @var UrlGeneratorInterface $urlGenerator
 * @var Yiisoft\Assets\AssetManager $assetManager
 * @var TrainingSurface $surface
 * @var list<array{source: string, accountId: int, sourceOrderId: int, storeName: string, orderTotal: ?string, attempts: list<array{attemptId: string, score: ?float, callSeconds: ?int, practicedAt: DateTimeImmutable, totalAmount: ?string}>}> $groups
 * @var int $total order groups
 * @var int $page
 * @var int $pageCount
 * @var array{seconds: ?int, attempts: int} $average
 */

$assetManager->register(TrainingAsset::class);

$this->setTitle('Testing Results');
$this->setParameter('breadcrumbs', [['label' => 'Testing Results']]);

// The listing's own call-time format: MM:SS, H:MM:SS from an hour.
$clock = static fn(int $s): string => $s >= 3600
    ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60)
    : sprintf('%02d:%02d', intdiv($s, 60), $s % 60);
$indexUrl = $urlGenerator->generate('agent.ai-training.testing-results');
$pageUrl = static fn(int $p): string => $indexUrl . ($p > 1 ? '?' . http_build_query(['page' => $p]) : '');
// An amount as the comparison pages print it (two decimals, rounded on the stored digits), in dollars; none: a dash.
$money = static function (?string $value): string {
    $shown = MoneyDisplay::amount($value);

    return $shown === null ? '—' : '$' . Html::encode($shown);
};
?>
<div class="aot" data-aot>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Testing Results</h1>
        <p class="page-header__subtitle">Your completed AI Order Training results, newest first.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--secondary" href="<?= Html::encodeAttribute($urlGenerator->generate($surface->indexRoute)) ?>">AI Order Training</a>
    </div>
</div>

<div class="card aot-average" data-aot-average>
    <span class="aot-average__label">Average Call Time</span>
    <strong class="aot-average__value" data-aot-average-value><?= Html::encode($clock($average['seconds'] ?? 0)) ?></strong>
    <span class="aot-average__note"><?= $average['attempts'] === 0
        ? 'No completed training with a recorded call yet.'
        : Html::encode('Across ' . $average['attempts'] . ' completed ' . ($average['attempts'] === 1 ? 'training' : 'trainings')) ?></span>
</div>

<div class="card">
    <?php if ($groups === []): ?>
        <p class="aot-empty" data-aot-results-empty>No completed training results yet. Finish a training in AI Order Training and its result appears here.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table aot-testing-results" data-aot-testing-results>
                <thead>
                    <tr><th>Order No.</th><th>Store</th><th>Score</th><th title="The total of the Practice Order you entered in that attempt (the original order's total is under its number)">Total Amount</th><th>Call Time</th><th>Practice Date &amp; Time</th><th><span class="util-visually-hidden">View Details</span></th></tr>
                </thead>
                <?php foreach ($groups as $group): ?>
                    <?php $n = count($group['attempts']); ?>
                    <tbody class="aot-testing-results__group" data-aot-result-group="<?= Html::encodeAttribute($group['source'] . '|' . $group['accountId'] . '|' . $group['sourceOrderId']) ?>">
                    <?php foreach ($group['attempts'] as $i => $a): ?>
                        <tr data-aot-result-row="<?= Html::encodeAttribute($a['attemptId']) ?>">
                            <?php if ($i === 0): ?>
                                <td class="aot-strong" rowspan="<?= $n ?>" data-label="Order No.">
                                    #<?= Html::encode((string) $group['sourceOrderId']) ?>
                                    <?php if ($n > 1): ?><span class="aot-testing-results__count" data-aot-attempt-count><?= $n ?> attempts</span><?php endif; ?>
                                    <?php if ($group['orderTotal'] !== null): ?><span class="aot-testing-results__count" data-aot-order-total>Order total <?= $money($group['orderTotal']) ?></span><?php endif; ?>
                                </td>
                                <td rowspan="<?= $n ?>" data-label="Store"><?= Html::encode($group['storeName']) ?></td>
                            <?php endif; ?>
                            <td class="aot-strong" data-label="Score" data-aot-result-score><?= $a['score'] === null ? '—' : Html::encode(rtrim(rtrim(number_format($a['score'], 1), '0'), '.')) . '%' ?></td>
                            <td class="aot-nowrap aot-amount" data-label="Total Amount" data-aot-result-total><?= $money($a['totalAmount']) ?></td>
                            <td class="aot-nowrap" data-label="Call Time" data-aot-result-call><?= $a['callSeconds'] === null ? '—' : Html::encode($clock($a['callSeconds'])) ?></td>
                            <td class="aot-nowrap" data-label="Practice Date &amp; Time" data-aot-result-date><?= Html::encode($a['practicedAt']->format('M j, Y g:i A')) ?> UTC</td>
                            <td class="aot-nowrap">
                                <?php $detail = $urlGenerator->generate('agent.ai-training.result', ['attemptId' => $a['attemptId']]); ?>
                                <a class="btn btn--secondary btn--sm aot-view-details" href="<?= Html::encodeAttribute($detail) ?>"
                                   data-aot-result-open="<?= Html::encodeAttribute($detail . '?embed=1') ?>"
                                   aria-label="<?= Html::encodeAttribute('View details of order #' . $group['sourceOrderId'] . ', ' . $a['practicedAt']->format('M j, Y g:i A')) ?>">
                                    <span aria-hidden="true">👁</span> View Details
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                <?php endforeach; ?>
            </table>
        </div>
    <?php endif; ?>
    <?= $this->render(dirname(__DIR__, 2) . '/Web/Shared/_partial/pager', [
        'page' => $page,
        'pageCount' => $pageCount,
        'pageUrl' => $pageUrl,
    ]) ?>
</div>
</div>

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
