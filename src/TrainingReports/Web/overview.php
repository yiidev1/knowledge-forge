<?php

declare(strict_types=1);

use App\Shared\Application\Time\AppTimeZone;
use App\TrainingReports\Domain\PerformanceBand;
use App\TrainingReports\Domain\PerformanceBands;
use App\TrainingReports\Domain\PersonKey;
use App\TrainingReports\Domain\ReportFilters;
use App\TrainingReports\Web\ReportFormat;
use App\TrainingReports\Web\ReportViews;
use App\TrainingReports\Web\ReportVisibility;
use App\TrainingReports\Web\SvgChart;
use App\TrainingReports\Web\TrainingReportsAsset;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * Overview: the period at a glance for management — eight headline figures on one line and the newest trainings. The three
 * trends and the two short lists (highest averages, and people who could benefit from more practice) are there when
 * wanted, folded away. Nothing technical, nothing alarming.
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
 * @var array{attempts: int, completed: int, incomplete: int, cancelled: int, orders: int, people: int, stores: int, scored: int, avgScore: ?float, perfect: int, withResult: int, serious: int, withSerious: int, timed: int, avgSeconds: ?float, totalSeconds: int, calls: int, firstAvg: ?float, firstScored: int, repeatAvg: ?float, repeatScored: int, repeats: int} $summary
 * @var array{attempts: int, completed: int, incomplete: int, cancelled: int, orders: int, people: int, stores: int, scored: int, avgScore: ?float, perfect: int, withResult: int, serious: int, withSerious: int, timed: int, avgSeconds: ?float, totalSeconds: int, calls: int, firstAvg: ?float, firstScored: int, repeatAvg: ?float, repeatScored: int, repeats: int} $previous
 * @var ?int $eligible
 * @var array{unit: string, buckets: list<array{label: string, title: string, attempts: int, completed: int, avgScore: ?float, avgSeconds: ?float, serious: int}>} $series
 * @var list<array<string, mixed>> $best
 * @var list<array<string, mixed>> $attention
 * @var list<array<string, mixed>> $latest the newest trainings of the period
 */

$assetManager->register(TrainingReportsAsset::class);
$this->setTitle('AI Training Reports');
$this->setParameter('breadcrumbs', [['label' => 'AI Training Reports']]);
$v = new ReportViews($urlGenerator, $filters, $routeName, $routeArgs, $visibility);
$s = $summary;
$p = $previous;
$per = ['day' => 'day', 'week' => 'week', 'month' => 'month'][$series['unit']] ?? 'day';

$columns = array_map(static fn(array $b): array => ['label' => $b['label'], 'title' => $b['title'], 'value' => (float) $b['attempts']], $series['buckets']);
$scoreLine = array_map(static fn(array $b): array => ['label' => $b['label'], 'title' => $b['title'], 'value' => $b['avgScore']], $series['buckets']);
$timeLine = array_map(static fn(array $b): array => ['label' => $b['label'], 'title' => $b['title'], 'value' => $b['avgSeconds']], $series['buckets']);

// A short list of people: name (to their report), completed attempts, average score.
$personList = static function (array $rows) use ($v): string {
    if ($rows === []) {
        return '';
    }
    $out = '<ul class="trp-list">';
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $key = $row['key'] ?? null;
        $band = $row['band'] ?? null;
        $rawName = $row['name'] ?? null;
        $scored = $row['scored'] ?? null;
        $avg = $row['avgScore'] ?? null;
        $href = $key instanceof PersonKey ? $v->person($key) : null;
        $name = Html::encode(is_string($rawName) ? $rawName : '—');
        $out .= '<li><span>' . ($href !== null ? '<a href="' . Html::encodeAttribute($href) . '">' . $name . '</a>' : $name)
            . '<span class="trp-sub">' . (is_int($scored) ? $scored : 0) . ' completed trainings'
            . ($band instanceof PerformanceBand ? ' · ' . Html::encode($band->label()) : '') . '</span></span>'
            . '<strong>' . Html::encode(ReportFormat::score(is_float($avg) ? $avg : null)) . '</strong></li>';
    }

    return $out . '</ul>';
};
?>
<div class="trp" data-trp-page="overview">
<?= $this->render(__DIR__ . '/_header', [
    'v' => $v,
    'filters' => $filters,
    'tab' => $tab,
    'title' => 'AI Training Reports',
    'subtitle' => Html::encode(ReportFormat::day($filters->range->from) . ' – ' . ReportFormat::day($filters->range->to)),
    'formAction' => $urlGenerator->generate($routeName, $routeArgs),
    'hidden' => [],
    'exportable' => false,
    'presets' => $presets,
    'storeOptions' => $storeOptions,
    'timeZone' => $timeZone,
    'showStore' => true,
]) ?>

<section class="trp-kpis" aria-label="Summary" data-trp-kpis>
    <?= ReportViews::kpi('Training attempts', ReportFormat::number($s['attempts']), Html::encode('on ' . $s['orders'] . ($s['orders'] === 1 ? ' order' : ' orders')), 'Started or completed trainings, each counted once. An order practised again counts again here.') ?>
    <?= ReportViews::kpi('Completed', ReportFormat::number($s['completed']), Html::encode(ReportFormat::rate($s['completed'], $s['attempts'])), 'Trainings finished and scored against the order the trainee entered, and their share of all attempts.') ?>
    <?= ReportViews::kpi('Incomplete', ReportFormat::number($s['incomplete'] + $s['cancelled']), '', 'Trainings started but not finished yet, or cancelled.') ?>
    <?= ReportViews::kpi('Average score', ReportFormat::score($s['avgScore']), ReportViews::change($s['avgScore'], $p['avgScore'], ' pts', true), 'The average Overall Match Score of completed trainings. Unfinished trainings are not counted.') ?>
    <?= ReportViews::kpi('Average call time', ReportFormat::duration($s['avgSeconds']), '', 'The average time on the call with the AI customer for a completed training (all its calls together). Unfinished trainings are not averaged.') ?>
    <?= ReportViews::kpi('Total call time', ReportFormat::duration($s['totalSeconds']), '', 'The exact time on all training calls in this period, finished or not (hours:minutes:seconds).') ?>
    <?= ReportViews::kpi('Active trainees', ReportFormat::number($s['people']), ReportViews::change($s['people'], $p['people'], '', true), 'People who started or completed at least one training in this period.') ?>
    <?= ReportViews::kpi('Registered trainees', $eligible === null ? ReportFormat::NA : ReportFormat::number($eligible), '', 'Active agent and trainee accounts in the user list (as of the last user sync).') ?>
</section>

<section class="card trp-panel" data-trp-latest>
    <div class="trp-panel__head"><h2 class="trp-panel__title">Latest trainings</h2><?php if ($s['attempts'] > count($latest)): ?><a href="<?= Html::encodeAttribute($v->attempts()) ?>">All <?= Html::encode(ReportFormat::number($s['attempts'])) ?> training attempts</a><?php endif; ?></div>
    <?php if ($latest === []): ?>
        <p class="trp-empty">No training matches these filters in this period.</p>
    <?php else: ?>
        <?php // Its column headings sort the complete list, on the Training Attempts tab.?>
        <?= $this->render(__DIR__ . '/_attempts-table', ['v' => new ReportViews($urlGenerator, $filters, 'training-reports.attempts', [], $visibility), 'rows' => $latest, 'showPerson' => true, 'showStore' => true, 'timeZone' => $timeZone]) ?>
    <?php endif; ?>
</section>

<details class="card trp-more" data-trp-trends>
<summary>Trends, top performers and who could benefit from more practice</summary>
<div class="trp-grid">
    <section class="card trp-panel" data-trp-chart="attempts">
        <div class="trp-panel__head"><h2 class="trp-panel__title">Training activity</h2><p class="trp-panel__note">Attempts per <?= $per ?></p></div>
        <?= $s['attempts'] > 0 ? SvgChart::columns($columns, 'Training attempts per ' . $per) : '<p class="trp-empty">No training in this period.</p>' ?>
    </section>
    <section class="card trp-panel" data-trp-chart="score">
        <div class="trp-panel__head"><h2 class="trp-panel__title">Average score</h2><p class="trp-panel__note">Per <?= $per ?>, completed trainings</p></div>
        <?= SvgChart::line($scoreLine, 'Average score per ' . $per) ?: '<p class="trp-empty">No completed training in this period.</p>' ?>
    </section>
</div>

<div class="trp-grid trp-grid--3">
    <section class="card trp-panel" data-trp-chart="duration">
        <div class="trp-panel__head"><h2 class="trp-panel__title">Average call time</h2><p class="trp-panel__note">Per <?= $per ?>, completed trainings</p></div>
        <?= SvgChart::line($timeLine, 'Average call time per ' . $per, 's', null) ?: '<p class="trp-empty">No call times in this period.</p>' ?>
    </section>
    <section class="card trp-panel" data-trp-best>
        <div class="trp-panel__head"><h2 class="trp-panel__title">Top performers</h2><p class="trp-panel__note">Highest average score</p></div>
        <?= $personList($best) ?: '<p class="trp-empty">Nobody has ' . $bands->minCompleted . ' or more completed trainings in this period yet.</p>' ?>
    </section>
    <section class="card trp-panel" data-trp-attention>
        <div class="trp-panel__head"><h2 class="trp-panel__title">Could benefit from more practice</h2><p class="trp-panel__note">Average below <?= Html::encode(ReportFormat::score($bands->good)) ?></p></div>
        <?= $personList($attention) ?: '<p class="trp-empty">No one with ' . $bands->minCompleted . ' or more completed trainings averages below ' . Html::encode(ReportFormat::score($bands->good)) . ' in this period.</p>' ?>
    </section>
</div>
<p class="trp-explain"><?= Html::encode($bands->describe()) ?> The lists include only people with at least <?= $bands->minCompleted ?> completed trainings in the period.</p>
</details>
</div>
