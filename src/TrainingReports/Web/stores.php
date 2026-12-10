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
 * Store Performance: one row per restaurant — how much training happens there and how it goes.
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
 * @var array{total: int, rows: list<array{store: int, name: string, people: int, attempts: int, orders: int, completed: int, incomplete: int, cancelled: int, scored: int, avgScore: ?float, best: ?float, worst: ?float, avgSeconds: ?float, totalSeconds: int, perfect: int, serious: int, withSerious: int, lastAt: ?string}>} $stores
 */

$assetManager->register(TrainingReportsAsset::class);
$this->setTitle('Store Performance — AI Training Reports');
$this->setParameter('breadcrumbs', [['label' => 'AI Training Reports', 'route' => 'training-reports.overview'], ['label' => 'Store Performance']]);
$v = new ReportViews($urlGenerator, $filters, $routeName, $routeArgs, $visibility);
$pageCount = max(1, (int) ceil($stores['total'] / $filters->perPage));
$hidden = array_filter(['sort' => $filters->sort, 'dir' => $filters->sort !== '' ? $filters->dir : ''], static fn(string $x): bool => $x !== '');
?>
<div class="trp" data-trp-page="stores">
<?= $this->render(__DIR__ . '/_header', [
    'v' => $v,
    'filters' => $filters,
    'tab' => $tab,
    'title' => 'Store Performance',
    'subtitle' => 'Training at each restaurant, ' . Html::encode(ReportFormat::day($filters->range->from) . ' – ' . ReportFormat::day($filters->range->to)) . '.',
    'formAction' => $urlGenerator->generate($routeName, $routeArgs),
    'hidden' => $hidden,
    'exportable' => true,
    'presets' => $presets,
    'storeOptions' => $storeOptions,
    'timeZone' => $timeZone,
    'showStore' => true,
]) ?>

<section class="card trp-panel">
    <?php if ($stores['rows'] === []): ?>
        <p class="trp-empty">No store has trainings matching these filters in this period.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table trp-table" data-trp-stores>
                <thead>
                    <tr>
                        <?= $v->th('name', 'Store', '', false, 'attempts') ?>
                        <?= $v->th('people', 'Trainees', 'Different people who trained on this store\'s orders', true, 'attempts') ?>
                        <?= $v->th('attempts', 'Attempts', '', true, 'attempts') ?>
                        <?= $v->th('completed', 'Completed', '', true, 'attempts') ?>
                        <?= $v->th('avg', 'Average score', 'Average score of completed trainings', true, 'attempts') ?>
                        <?= $v->th('avg_call', 'Average call time', 'Per completed training (hours:minutes:seconds)', true, 'attempts') ?>
                        <?= $v->th('last', 'Last training', '', false, 'attempts') ?>
                        <?= ReportViews::plainTh('') ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($stores['rows'] as $r): ?>
                        <tr data-trp-store="<?= $r['store'] ?>">
                            <td class="trp-name"><a href="<?= Html::encodeAttribute($v->store($r['store'])) ?>"><?= Html::encode($r['name']) ?></a></td>
                            <td class="num"><?= $r['people'] ?></td>
                            <td class="num"><?= $r['attempts'] ?></td>
                            <td class="num"><?= $r['completed'] ?></td>
                            <td class="num trp-strong" data-trp-avg><?= ReportViews::maybe(ReportFormat::score($r['avgScore'])) ?></td>
                            <td class="num"><?= ReportViews::maybe(ReportFormat::duration($r['avgSeconds'])) ?></td>
                            <td><?= Html::encode(ReportFormat::when($r['lastAt'], $timeZone, 'M j, Y')) ?></td>
                            <td class="trp-action"><a class="btn btn--ghost btn--sm" href="<?= Html::encodeAttribute($v->store($r['store'])) ?>">View store</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="trp-pager">
            <span><?= $stores['total'] ?> <?= $stores['total'] === 1 ? 'store' : 'stores' ?></span>
            <?= $this->render(dirname(__DIR__, 2) . '/Web/Shared/_partial/pager', [
                'page' => $filters->page,
                'pageCount' => $pageCount,
                'pageUrl' => static fn(int $page): string => $v->here(['page' => $page > 1 ? $page : null]),
            ]) ?>
        </div>
    <?php endif; ?>
</section>
</div>
