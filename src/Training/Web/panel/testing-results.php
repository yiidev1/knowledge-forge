<?php

declare(strict_types=1);

use App\OrderTesting\Web\MoneyDisplay;
use App\Training\Web\TrainingAsset;
use App\Training\Web\TrainingSurface;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * Testing Results in the Agent Panel, "My Training Results" in the Trainee Panel: the reader's own completed
 * trainings, one group per order, newest practice first, with their averages, an order-number search and the
 * View Details dialog.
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
 * @var string $title what the reader's own menu calls this page ({@see \App\Training\Web\TrainingPanel::resultsTitle()})
 * @var int|null $orderFilter
 * @var array{trainings: int, averageScore: ?float, averageCallSeconds: ?int, unfinished: int} $summary
 */

$assetManager->register(TrainingAsset::class);
$this->setTitle($title);

$clock = static fn(int $s): string => $s >= 3600
    ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60)
    : sprintf('%02d:%02d', intdiv($s, 60), $s % 60);
$percent = static fn(float $v): string => rtrim(rtrim(number_format($v, 1), '0'), '.') . '%';
$indexUrl = $urlGenerator->generate('agent.ai-training.testing-results');
$trainUrl = $urlGenerator->generate($surface->indexRoute);
$pageUrl = static function (int $p) use ($indexUrl, $orderFilter): string {
    $params = ($orderFilter === null ? [] : ['order' => $orderFilter]) + ($p > 1 ? ['page' => $p] : []);

    return $indexUrl . ($params === [] ? '' : '?' . http_build_query($params));
};
$money = static function (?string $value): string {
    $shown = MoneyDisplay::amount($value);

    return $shown === null ? '—' : '$' . Html::encode($shown);
};
?>
<div class="aot tr-page" data-aot>
<header class="tr-head">
    <div>
        <h1 class="tr-head__title"><?= Html::encode($title) ?></h1>
        <p class="tr-head__lead">Every training you completed, newest first. Open one to see what matched and what to check.</p>
    </div>
    <a class="btn btn--primary" href="<?= Html::encodeAttribute($trainUrl) ?>">Practice an order</a>
</header>

<dl class="tr-stats" data-tr-stats>
    <div><dt>Trainings completed</dt><dd data-tr-stat="trainings"><?= number_format($summary['trainings']) ?></dd></div>
    <div><dt>Average score</dt><dd data-tr-stat="score"><?= $summary['averageScore'] === null ? '—' : Html::encode($percent($summary['averageScore'])) ?></dd></div>
    <div data-aot-average><dt>Average call time</dt><dd data-aot-average-value><?= Html::encode($clock($average['seconds'] ?? 0)) ?></dd></div>
</dl>

<section class="card aot-list tr-orders" aria-label="Completed trainings">
    <?php if ($summary['trainings'] > 0): ?>
        <form class="tr-filters tr-filters--one" method="get" action="<?= Html::encodeAttribute($indexUrl) ?>" data-tr-results-filter>
            <div class="field">
                <label class="field__label" for="tr-result-order">Order number</label>
                <input class="field__control" type="search" id="tr-result-order" name="order" inputmode="numeric" pattern="[0-9]*" autocomplete="off"
                       title="Digits only, for example 17161771" placeholder="Search, e.g. 17161771" value="<?= Html::encodeAttribute($orderFilter === null ? '' : (string) $orderFilter) ?>">
            </div>
            <div class="tr-filters__actions">
                <button class="btn btn--primary" type="submit">Search</button>
                <?php if ($orderFilter !== null): ?><a class="btn btn--secondary" href="<?= Html::encodeAttribute($indexUrl) ?>">Show all results</a><?php endif; ?>
            </div>
        </form>
    <?php endif; ?>

    <?php if ($groups === [] && $orderFilter !== null): ?>
        <div class="tr-empty" data-tr-empty role="status">
            <h2>No completed training on order #<?= Html::encode((string) $orderFilter) ?></h2>
            <p>Check the number, or look for the order in AI Order Training.</p>
        </div>
    <?php elseif ($groups === []): ?>
        <div class="tr-empty" data-aot-results-empty>
            <h2>No completed training results yet.</h2>
            <p>Finish a training and its result appears here.</p>
            <a class="btn btn--primary" href="<?= Html::encodeAttribute($trainUrl) ?>">Choose an order</a>
        </div>
    <?php else: ?>
        <div class="table-wrap aot-table-wrap">
            <table class="table aot-table aot-testing-results tr-table tr-table--results" data-aot-testing-results>
                <thead>
                    <tr><th scope="col">Order</th><th scope="col">Restaurant</th><th scope="col">Score</th><th scope="col">Call time</th><th scope="col" title="The total of the order you entered in that training">Your total</th><th scope="col">Practiced</th><th scope="col"><span class="util-visually-hidden">Details</span></th></tr>
                </thead>
                <?php foreach ($groups as $group): ?>
                    <?php $n = count($group['attempts']); ?>
                    <tbody class="aot-testing-results__group" data-aot-result-group="<?= Html::encodeAttribute($group['source'] . '|' . $group['accountId'] . '|' . $group['sourceOrderId']) ?>">
                    <?php foreach ($group['attempts'] as $i => $a): ?>
                        <tr data-aot-result-row="<?= Html::encodeAttribute($a['attemptId']) ?>">
                            <?php if ($i === 0): ?>
                                <td rowspan="<?= $n ?>" data-label="Order">
                                    <span class="aot-strong">#<?= Html::encode((string) $group['sourceOrderId']) ?></span>
                                    <?php if ($n > 1): ?><span class="aot-testing-results__count" data-aot-attempt-count><?= $n ?> attempts</span><?php endif; ?>
                                </td>
                                <td rowspan="<?= $n ?>" data-label="Restaurant"><?= Html::encode($group['storeName']) ?></td>
                            <?php endif; ?>
                            <td data-label="Score"><span class="tr-score"><span class="aot-strong" data-aot-result-score><?= $a['score'] === null ? '—' : Html::encode($percent($a['score'])) ?></span><?php if ($a['score'] !== null): ?><progress class="tr-meter" max="100" value="<?= Html::encodeAttribute((string) $a['score']) ?>" aria-hidden="true"></progress><?php endif; ?></span></td>
                            <td class="aot-nowrap" data-label="Call time" data-aot-result-call><?= $a['callSeconds'] === null ? '—' : Html::encode($clock($a['callSeconds'])) ?></td>
                            <td class="aot-nowrap aot-amount" data-label="Your total" data-aot-result-total><?= $money($a['totalAmount']) ?></td>
                            <td data-label="Practiced" data-aot-result-date><?= Html::encode($a['practicedAt']->format('M j, Y')) ?> <span class="tr-sub"><?= Html::encode($a['practicedAt']->format('g:i A')) ?> UTC</span></td>
                            <td class="tr-action">
                                <?php $detail = $urlGenerator->generate('agent.ai-training.result', ['attemptId' => $a['attemptId']]); ?>
                                <a class="btn btn--secondary btn--sm aot-view-details" href="<?= Html::encodeAttribute($detail) ?>"
                                   data-aot-result-open="<?= Html::encodeAttribute($detail . '?embed=1') ?>">View details<span class="util-visually-hidden"> of order #<?= Html::encode($group['sourceOrderId'] . ', ' . $a['practicedAt']->format('M j, Y g:i A')) ?></span></a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                <?php endforeach; ?>
            </table>
        </div>
    <?php endif; ?>
    <?= $this->render(dirname(__DIR__, 3) . '/Web/Shared/_partial/pager', ['page' => $page, 'pageCount' => $pageCount, 'pageUrl' => $pageUrl]) ?>
</section>
</div>

<?= $this->render(dirname(__DIR__) . '/_result-dialog') ?>
