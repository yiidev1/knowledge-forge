<?php

declare(strict_types=1);

use App\Shared\Application\Time\AppTimeZone;
use App\TrainingReports\Domain\PerformanceBand;
use App\TrainingReports\Domain\PerformanceBands;
use App\TrainingReports\Domain\ReportFilters;
use App\TrainingReports\Web\ReportFormat;
use App\TrainingReports\Web\ReportViews;
use App\TrainingReports\Web\ReportVisibility;
use App\TrainingReports\Web\SvgChart;
use App\TrainingReports\Web\TrainingReportsAsset;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * One person's report: who they are, how they did in the selected period (attempts, average, highest and latest
 * score, call time, improvement, performance), their score progress, store by store, and their training history.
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
 * @var array{key: App\TrainingReports\Domain\PersonKey, name: string, username: string, role: string, status: string, firstAt: ?string, lastAt: ?string, attempts: int, completed: int, orders: int, stores: int, totalSeconds: int} $person
 * @var array<string, mixed>|null $row
 * @var array{attempts: int, completed: int, incomplete: int, cancelled: int, orders: int, people: int, stores: int, scored: int, avgScore: ?float, perfect: int, withResult: int, serious: int, withSerious: int, timed: int, avgSeconds: ?float, totalSeconds: int, calls: int, firstAvg: ?float, firstScored: int, repeatAvg: ?float, repeatScored: int, repeats: int} $summary
 * @var list<array{at: string, score: float, seconds: ?int, first: bool, provider: string}> $scores
 * @var list<array{store: int, name: string, people: int, attempts: int, orders: int, completed: int, incomplete: int, cancelled: int, scored: int, avgScore: ?float, best: ?float, worst: ?float, avgSeconds: ?float, totalSeconds: int, perfect: int, serious: int, withSerious: int, lastAt: ?string}> $stores
 * @var array{total: int, rows: list<array<string, mixed>>} $history
 */

$assetManager->register(TrainingReportsAsset::class);
$this->setTitle($person['name'] . ' — AI Training Reports');
$this->setParameter('breadcrumbs', [
    ['label' => 'AI Training Reports', 'route' => 'training-reports.overview'],
    ['label' => 'Trainee Performance', 'route' => 'training-reports.trainees'],
    ['label' => $person['name']],
]);
$v = new ReportViews($urlGenerator, $filters, $routeName, $routeArgs, $visibility);
$s = $summary;
$data = $row ?? [];
$num = static fn(mixed $x): ?float => is_float($x) ? $x : null;
$band = $data['band'] ?? null;
$band = $band instanceof PerformanceBand ? $band : $bands->classify($s['avgScore'], $s['scored']);
$improvement = $num($data['improvement'] ?? null);
$latest = $num($data['latestScore'] ?? null);
$best = $num($data['best'] ?? null);
$pageCount = max(1, (int) ceil($history['total'] / $filters->perPage));
$scorePoints = [];
foreach ($scores as $point) {
    $scorePoints[] = [
        'label' => ReportFormat::when($point['at'], $timeZone, 'M j'),
        'title' => ReportFormat::when($point['at'], $timeZone, 'M j, Y g:i A'),
        'value' => $point['score'],
    ];
}
$hidden = array_filter(['sort' => $filters->sort, 'dir' => $filters->sort !== '' ? $filters->dir : ''], static fn(string $x): bool => $x !== '');
$change = $improvement === null
    ? 'Needs two completed trainings'
    : ($improvement > 0 ? 'Up from the first training in the period' : ($improvement < 0 ? 'Down from the first training in the period' : 'Same as the first training in the period'));
?>
<div class="trp" data-trp-page="trainee">
<?= $this->render(__DIR__ . '/_header', [
    'v' => $v,
    'filters' => $filters,
    'tab' => $tab,
    'title' => $person['name'],
    'subtitle' => Html::encode(($person['username'] !== '' && $person['username'] !== $person['name'] ? $person['username'] . ' · ' : '') . $person['role'] . ' · ' . ReportFormat::day($filters->range->from) . ' – ' . ReportFormat::day($filters->range->to)),
    'formAction' => $urlGenerator->generate($routeName, $routeArgs),
    'hidden' => $hidden,
    'exportable' => true,
    'presets' => $presets,
    'storeOptions' => $storeOptions,
    'timeZone' => $timeZone,
    'showStore' => true,
    'showSearch' => false,
]) ?>

<section class="trp-kpis" data-trp-summary>
    <?= ReportViews::kpi('Attempts', ReportFormat::number($s['attempts']), $s['completed'] . ' completed') ?>
    <?= ReportViews::kpi('Average score', ReportFormat::score($s['avgScore']), '', 'The average score of completed trainings in this period.') ?>
    <?= ReportViews::kpi('Highest score', ReportFormat::score($best)) ?>
    <?= ReportViews::kpi('Latest score', ReportFormat::score($latest), '', 'The most recent completed training') ?>
    <?= ReportViews::kpi('Improvement', $improvement === null ? ReportFormat::NA : ReportFormat::delta($improvement, ' pts'), '', $change . '. Latest score minus the first score in the period; different orders can differ in difficulty.') ?>
    <?= ReportViews::kpi('Average call time', ReportFormat::duration($s['avgSeconds']), '', 'Per completed training. Unfinished trainings are not averaged.') ?>
    <?= ReportViews::kpi('Total call time', ReportFormat::duration($s['totalSeconds']), '', 'All training calls') ?>
    <div class="card stat" data-trp-performance title="<?= Html::encodeAttribute($band->isScored() ? 'From the average score' : 'Shown from ' . $bands->minCompleted . ' completed trainings') ?>">
        <div class="stat__label">Performance</div>
        <div class="stat__value"><span class="badge badge--<?= $band->badge() ?>" data-trp-band="<?= $band->value ?>"><?= Html::encode($band->label()) ?></span></div>
    </div>
</section>

<section class="card trp-panel" data-trp-history>
    <div class="trp-panel__head"><h2 class="trp-panel__title">Training history</h2><p class="trp-panel__note"><?= $history['total'] ?> <?= $history['total'] === 1 ? 'attempt' : 'attempts' ?> in this period</p></div>
    <?php if ($history['rows'] === []): ?>
        <p class="trp-empty">No training in this period.</p>
    <?php else: ?>
        <?= $this->render(__DIR__ . '/_attempts-table', ['v' => $v, 'rows' => $history['rows'], 'showPerson' => false, 'showStore' => true, 'timeZone' => $timeZone]) ?>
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

<section class="card trp-panel" data-trp-person-stores>
    <div class="trp-panel__head"><h2 class="trp-panel__title">Store by store</h2></div>
    <?php if ($stores === []): ?>
        <p class="trp-empty">No training in this period.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table trp-table">
                <thead><tr><th>Store</th><th class="num">Attempts</th><th class="num">Completed</th><th class="num">Average score</th><th class="num" title="Per completed training">Average call time</th><th>Last training</th></tr></thead>
                <tbody>
                    <?php foreach ($stores as $r): ?>
                        <tr>
                            <td class="trp-name"><a href="<?= Html::encodeAttribute($v->attempts(['person' => $person['key']->toString(), 'store' => $r['store']])) ?>" title="This trainee's trainings at this store"><?= Html::encode($r['name']) ?></a></td>
                            <td class="num"><?= $r['attempts'] ?></td>
                            <td class="num"><?= $r['completed'] ?></td>
                            <td class="num trp-strong"><?= ReportViews::maybe(ReportFormat::score($r['avgScore'])) ?></td>
                            <td class="num"><?= ReportViews::maybe(ReportFormat::duration($r['avgSeconds'])) ?></td>
                            <td><?= Html::encode(ReportFormat::when($r['lastAt'], $timeZone, 'M j, Y')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<details class="card trp-more" data-trp-more>
<summary>Score progress and all-time information</summary>
<div class="trp-grid trp-grid--wide-left">
    <section class="card trp-panel" data-trp-chart="score-trend">
        <div class="trp-panel__head"><h2 class="trp-panel__title">Score progress</h2><p class="trp-panel__note">Each completed training, oldest to newest</p></div>
        <?= SvgChart::line($scorePoints, 'Score by training') ?: '<p class="trp-empty">No completed training in this period.</p>' ?>
    </section>
    <section class="card trp-panel" data-trp-info>
        <div class="trp-panel__head"><h2 class="trp-panel__title">Trainee information</h2><p class="trp-panel__note">All time</p></div>
        <ul class="trp-list">
            <li><span>Username</span><strong><?= Html::encode($person['username'] !== '' ? $person['username'] : '—') ?></strong></li>
            <li><span>Role</span><strong><?= Html::encode($person['role']) ?></strong></li>
            <li><span>Account</span><strong><?= Html::encode($person['status']) ?></strong></li>
            <li><span>First training</span><strong><?= Html::encode(ReportFormat::when($person['firstAt'], $timeZone, 'M j, Y')) ?></strong></li>
            <li><span>Last training</span><strong><?= Html::encode(ReportFormat::when($person['lastAt'], $timeZone, 'M j, Y')) ?></strong></li>
            <li><span>Trainings (completed)</span><strong><?= $person['attempts'] ?> (<?= $person['completed'] ?>)</strong></li>
            <li><span>Different orders · stores</span><strong><?= $person['orders'] ?> · <?= $person['stores'] ?></strong></li>
            <li><span>Total call time</span><strong><?= Html::encode(ReportFormat::duration($person['totalSeconds'])) ?></strong></li>
        </ul>
    </section>
</div>
</details>
</div>
