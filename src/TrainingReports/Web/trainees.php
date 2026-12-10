<?php

declare(strict_types=1);

use App\Shared\Application\Time\AppTimeZone;
use App\TrainingReports\Domain\PerformanceBand;
use App\TrainingReports\Domain\PerformanceBands;
use App\TrainingReports\Domain\ReportFilters;
use App\TrainingReports\Web\ReportFormat;
use App\TrainingReports\Web\ReportViews;
use App\TrainingReports\Web\ReportVisibility;
use App\TrainingReports\Web\TrainingReportsAsset;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * Trainee Performance: one row per person over the filtered trainings, sorted and paged on the server.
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
 * @var array{total: int, rows: list<array<string, mixed>>} $people
 */

$assetManager->register(TrainingReportsAsset::class);
$this->setTitle('Trainee Performance — AI Training Reports');
$this->setParameter('breadcrumbs', [['label' => 'AI Training Reports', 'route' => 'training-reports.overview'], ['label' => 'Trainee Performance']]);
$v = new ReportViews($urlGenerator, $filters, $routeName, $routeArgs, $visibility);
$pageCount = max(1, (int) ceil($people['total'] / $filters->perPage));
$hidden = array_filter([
    'sort' => $filters->sort,
    'dir' => $filters->sort !== '' ? $filters->dir : '',
    'band' => $filters->band?->value ?? '',
    'inactive' => $filters->withInactive ? '1' : '',
    'columns' => $filters->allColumns ? 'all' : '',
    'per_page' => $filters->perPage !== 25 ? (string) $filters->perPage : '',
], static fn(string $x): bool => $x !== '');
?>
<div class="trp" data-trp-page="trainees">
<?= $this->render(__DIR__ . '/_header', [
    'v' => $v,
    'filters' => $filters,
    'tab' => $tab,
    'title' => 'Trainee Performance',
    'subtitle' => 'How much each person trains and how accurately they take orders, ' . Html::encode(ReportFormat::day($filters->range->from) . ' – ' . ReportFormat::day($filters->range->to)) . '.',
    'formAction' => $urlGenerator->generate($routeName, $routeArgs),
    'hidden' => $hidden,
    'exportable' => true,
    'presets' => $presets,
    'storeOptions' => $storeOptions,
    'timeZone' => $timeZone,
    'showStore' => true,
]) ?>

<section class="card trp-panel">
    <div class="trp-toolbar">
        <div class="trp-toolbar__chips" aria-label="Performance" data-trp-bands>
            <span class="trp-toolbar__label">Performance:</span>
            <a class="filter-chip<?= $filters->band === null ? ' filter-chip--active' : '' ?>" href="<?= Html::encodeAttribute($v->here(['band' => null, 'page' => null])) ?>">Everyone</a>
            <?php foreach (PerformanceBand::cases() as $band): ?>
                <a class="filter-chip<?= $filters->band === $band ? ' filter-chip--active' : '' ?>" href="<?= Html::encodeAttribute($v->here(['band' => $band->value, 'page' => null])) ?>"><?= Html::encode($band->label()) ?></a>
            <?php endforeach; ?>
        </div>
        <div class="trp-actions">
            <a class="btn btn--ghost btn--sm" href="<?= Html::encodeAttribute($v->here(['inactive' => $filters->withInactive ? null : '1', 'page' => null])) ?>" data-trp-inactive
               title="Active agents and trainees who did not train in this period">
                <?= $filters->withInactive ? 'Hide trainees with no training' : 'Show trainees with no training' ?>
            </a>
            <a class="btn btn--ghost btn--sm" href="<?= Html::encodeAttribute($v->here(['columns' => $filters->allColumns ? null : 'all'])) ?>" data-trp-columns>
                <?= $filters->allColumns ? 'Fewer columns' : 'More columns' ?>
            </a>
        </div>
    </div>

    <?php if ($people['rows'] === []): ?>
        <p class="trp-empty">Nobody matches these filters in this period.</p>
    <?php else: ?>
        <?= $this->render(__DIR__ . '/_people-table', ['v' => $v, 'rows' => $people['rows'], 'wide' => $filters->allColumns, 'sortable' => true, 'timeZone' => $timeZone]) ?>
        <div class="trp-pager">
            <span><?= $people['total'] ?> <?= $people['total'] === 1 ? 'person' : 'people' ?></span>
            <?= $this->render(dirname(__DIR__, 2) . '/Web/Shared/_partial/pager', [
                'page' => $filters->page,
                'pageCount' => $pageCount,
                'pageUrl' => static fn(int $page): string => $v->here(['page' => $page > 1 ? $page : null]),
            ]) ?>
        </div>
    <?php endif; ?>
    <p class="trp-explain"><?= Html::encode($bands->describe()) ?> Scores are averaged over completed trainings only.</p>
</section>
</div>
