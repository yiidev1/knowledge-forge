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
 * Training Attempts: every filtered training on its own row (history is never merged), sorted and paged on the server.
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
 * @var array{total: int, rows: list<array<string, mixed>>} $attempts
 * @var ?string $personName
 */

$assetManager->register(TrainingReportsAsset::class);
$this->setTitle('Training Attempts — AI Training Reports');
$this->setParameter('breadcrumbs', [['label' => 'AI Training Reports', 'route' => 'training-reports.overview'], ['label' => 'Training Attempts']]);
$v = new ReportViews($urlGenerator, $filters, $routeName, $routeArgs, $visibility);
$pageCount = max(1, (int) ceil($attempts['total'] / $filters->perPage));
$hidden = array_filter([
    'sort' => $filters->sort,
    'dir' => $filters->sort !== '' ? $filters->dir : '',
    'mistake' => $filters->mistake?->value ?? '',
    'person' => $filters->person?->toString() ?? '',
    'per_page' => $filters->perPage !== 25 ? (string) $filters->perPage : '',
], static fn(string $x): bool => $x !== '');
?>
<div class="trp" data-trp-page="attempts">
<?= $this->render(__DIR__ . '/_header', [
    'v' => $v,
    'filters' => $filters,
    'tab' => $tab,
    'title' => 'Training Attempts',
    'subtitle' => 'Every training on its own row, ' . Html::encode(ReportFormat::day($filters->range->from) . ' – ' . ReportFormat::day($filters->range->to)) . '. To see everyone who practised one order, enter its number under More filters.',
    'formAction' => $urlGenerator->generate($routeName, $routeArgs),
    'hidden' => $hidden,
    'exportable' => true,
    'presets' => $presets,
    'storeOptions' => $storeOptions,
    'timeZone' => $timeZone,
    'showStore' => true,
]) ?>

<?php if ($filters->mistake !== null || $filters->person !== null): ?>
    <div class="trp-chips" data-trp-chips>
        <?php if ($filters->mistake !== null): ?>
            <span class="trp-chip" data-trp-chip="mistake">Order difference: <?= Html::encode($filters->mistake->label()) ?><a href="<?= Html::encodeAttribute($v->here(['mistake' => null, 'page' => null])) ?>" aria-label="Remove">×</a></span>
        <?php endif; ?>
        <?php if ($filters->person !== null): ?>
            <span class="trp-chip" data-trp-chip="person">Trainee: <?= Html::encode($personName ?? $filters->person->toString()) ?><a href="<?= Html::encodeAttribute($v->here(['person' => null, 'page' => null])) ?>" aria-label="Remove">×</a></span>
        <?php endif; ?>
    </div>
<?php endif; ?>

<section class="card trp-panel">
    <?php if ($attempts['rows'] === []): ?>
        <p class="trp-empty">No trainings match these filters in this period.</p>
    <?php else: ?>
        <?= $this->render(__DIR__ . '/_attempts-table', ['v' => $v, 'rows' => $attempts['rows'], 'showPerson' => true, 'showStore' => true, 'timeZone' => $timeZone]) ?>
        <div class="trp-pager">
            <span><?= $attempts['total'] ?> <?= $attempts['total'] === 1 ? 'attempt' : 'attempts' ?></span>
            <?= $this->render(dirname(__DIR__, 2) . '/Web/Shared/_partial/pager', [
                'page' => $filters->page,
                'pageCount' => $pageCount,
                'pageUrl' => static fn(int $page): string => $v->here(['page' => $page > 1 ? $page : null]),
            ]) ?>
        </div>
    <?php endif; ?>
</section>
</div>
