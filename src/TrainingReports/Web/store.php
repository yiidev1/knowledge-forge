<?php

declare(strict_types=1);

use App\Shared\Application\Time\AppTimeZone;
use App\TrainingReports\Domain\PerformanceBands;
use App\TrainingReports\Domain\ReportFilters;
use App\TrainingReports\Web\ReportFormat;
use App\TrainingReports\Web\ReportViews;
use App\TrainingReports\Web\ReportVisibility;
use App\TrainingReports\Web\TrainingReportsAsset;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * One store's report: its figures, the trainees who practised its orders, and its training history.
 *
 * @var Yiisoft\View\WebView $this
 * @var Yiisoft\Assets\AssetManager $assetManager
 * @var UrlGeneratorInterface $urlGenerator
 * @var ReportFilters $filters
 * @var string $tab
 * @var string $routeName
 * @var array<string, string> $routeArgs
 * @var list<array{label: string, from: string, to: string, active: bool}> $presets
 * @var list<array{id: int, label: string}> $storeOptions
 * @var AppTimeZone $timeZone
 * @var PerformanceBands $bands
 * @var ReportVisibility $visibility
 * @var int $store
 * @var string $storeName
 * @var array{attempts: int, completed: int, incomplete: int, cancelled: int, orders: int, people: int, stores: int, scored: int, avgScore: ?float, perfect: int, withResult: int, serious: int, withSerious: int, timed: int, avgSeconds: ?float, totalSeconds: int, calls: int, firstAvg: ?float, firstScored: int, repeatAvg: ?float, repeatScored: int, repeats: int} $summary
 * @var array{total: int, rows: list<array<string, mixed>>} $people
 * @var array{total: int, rows: list<array<string, mixed>>} $history
 */

$assetManager->register(TrainingReportsAsset::class);
$this->setTitle($storeName . ' — AI Training Reports');
$this->setParameter('breadcrumbs', [
    ['label' => 'AI Training Reports', 'route' => 'training-reports.overview'],
    ['label' => 'Store Performance', 'route' => 'training-reports.stores'],
    ['label' => $storeName],
]);
$v = new ReportViews($urlGenerator, $filters, $routeName, $routeArgs, $visibility);
$s = $summary;
$pageCount = max(1, (int) ceil($history['total'] / $filters->perPage));
$hidden = array_filter(['sort' => $filters->sort, 'dir' => $filters->sort !== '' ? $filters->dir : ''], static fn(string $x): bool => $x !== '');
?>
<div class="trp" data-trp-page="store">
<?= $this->render(__DIR__ . '/_header', [
    'v' => $v,
    'filters' => $filters,
    'tab' => $tab,
    'title' => $storeName,
    'subtitle' => 'Store ' . $store . ' · ' . Html::encode(ReportFormat::day($filters->range->from) . ' – ' . ReportFormat::day($filters->range->to)),
    'formAction' => $urlGenerator->generate($routeName, $routeArgs),
    'hidden' => $hidden,
    'exportable' => false,
    'presets' => $presets,
    'storeOptions' => $storeOptions,
    'timeZone' => $timeZone,
    'showStore' => false,
]) ?>

<section class="trp-kpis trp-kpis--compact" data-trp-kpis>
    <?= ReportViews::kpi('Trainees', ReportFormat::number($s['people'])) ?>
    <?= ReportViews::kpi('Attempts', ReportFormat::number($s['attempts']), Html::encode('On ' . $s['orders'] . ' different ' . ($s['orders'] === 1 ? 'order' : 'orders'))) ?>
    <?= ReportViews::kpi('Completed', ReportFormat::number($s['completed']), Html::encode(ReportFormat::rate($s['completed'], $s['attempts'])) . ' of attempts') ?>
    <?= ReportViews::kpi('Average score', ReportFormat::score($s['avgScore']), 'Completed trainings') ?>
    <?= ReportViews::kpi('Average call time', ReportFormat::duration($s['avgSeconds']), 'Per completed training') ?>
    <?= ReportViews::kpi('Total call time', ReportFormat::duration($s['totalSeconds']), 'All training calls') ?>
</section>

<section class="card trp-panel" data-trp-store-people>
    <div class="trp-panel__head"><h2 class="trp-panel__title">Trainees at this store</h2><p class="trp-panel__note"><?= $people['total'] ?> <?= $people['total'] === 1 ? 'person' : 'people' ?></p></div>
    <?= $people['rows'] === [] ? '<p class="trp-empty">Nobody trained on this store\'s orders in this period.</p>' : $this->render(__DIR__ . '/_people-table', ['v' => $v, 'rows' => $people['rows'], 'wide' => false, 'sortable' => false, 'timeZone' => $timeZone]) ?>
    <?php if ($people['total'] > count($people['rows'])): ?>
        <p class="trp-explain">The <?= count($people['rows']) ?> most recently active are shown. <a href="<?= Html::encodeAttribute($urlGenerator->generate('training-reports.trainees', [], $filters->toQuery(['page' => null, 'sort' => null, 'dir' => null]))) ?>">All trainees at this store</a></p>
    <?php endif; ?>
</section>

<section class="card trp-panel" data-trp-history>
    <div class="trp-panel__head"><h2 class="trp-panel__title">Training history</h2><p class="trp-panel__note"><?= $history['total'] ?> <?= $history['total'] === 1 ? 'attempt' : 'attempts' ?></p></div>
    <?php if ($history['rows'] === []): ?>
        <p class="trp-empty">No trainings on this store's orders in this period.</p>
    <?php else: ?>
        <?= $this->render(__DIR__ . '/_attempts-table', ['v' => $v, 'rows' => $history['rows'], 'showPerson' => true, 'showStore' => false, 'timeZone' => $timeZone]) ?>
        <div class="trp-pager">
            <span>Page <?= $filters->page ?> of <?= $pageCount ?></span>
            <?= $this->render(dirname(__DIR__, 2) . '/Web/Shared/_partial/pager', [
                'page' => $filters->page,
                'pageCount' => $pageCount,
                'pageUrl' => static fn(int $page): string => $v->here(['page' => $page > 1 ? $page : null]),
            ]) ?>
        </div>
    <?php endif; ?>
</section>
</div>
