<?php

declare(strict_types=1);

use App\Shared\Application\Time\AppTimeZone;
use App\TrainingReports\Domain\PerformanceBands;
use App\TrainingReports\Domain\ReportFilters;
use App\TrainingReports\Web\ReportFormat;
use App\TrainingReports\Web\ReportViews;
use App\TrainingReports\Web\SvgChart;
use App\TrainingReports\Web\TrainingReportsAsset;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * Mistake Analysis: what differs between the original orders and the trainees' Practice Orders, from the stored
 * results of completed attempts — labelled as order differences, not as proven trainee mistakes.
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
 * @var App\TrainingReports\Web\ReportVisibility $visibility
 * @var array{attempts: int, categories: list<array{category: App\TrainingReports\Domain\MistakeCategory, occurrences: int, attempts: int, people: int, applicable: int}>, byStore: array<string, list<array{store: int, name: string, occurrences: int, attempts: int}>>, byPerson: array<string, list<array{key: App\TrainingReports\Domain\PersonKey, name: string, occurrences: int, attempts: int}>>, storeTop: array<int, ?App\TrainingReports\Domain\MistakeCategory>} $mistakes
 */

$assetManager->register(TrainingReportsAsset::class);
$this->setTitle('Mistake Analysis — AI Training Reports');
$this->setParameter('breadcrumbs', [['label' => 'AI Training Reports', 'route' => 'training-reports.overview'], ['label' => 'Mistake Analysis']]);
$v = new ReportViews($urlGenerator, $filters, $routeName, $routeArgs, $visibility);
$bars = [];
foreach ($mistakes['categories'] as $c) {
    if ($c['applicable'] > 0) {
        $bars[] = [
            'label' => $c['category']->label(),
            'value' => round($c['attempts'] / $c['applicable'] * 100, 1),
            'display' => ReportFormat::rate($c['attempts'], $c['applicable']),
            'href' => $c['attempts'] > 0 ? $v->attempts(['mistake' => $c['category']->value]) : null,
        ];
    }
}
?>
<div class="trp" data-trp-page="mistakes">
<?= $this->render(__DIR__ . '/_header', [
    'v' => $v,
    'filters' => $filters,
    'tab' => $tab,
    'title' => 'Mistake Analysis',
    'subtitle' => 'Differences between the original orders and the Practice Orders of ' . $mistakes['attempts'] . ' completed attempts, ' . Html::encode(ReportFormat::day($filters->range->from) . ' to ' . ReportFormat::day($filters->range->to)) . '.',
    'formAction' => $urlGenerator->generate($routeName, $routeArgs),
    'hidden' => [],
    'exportable' => true,
    'presets' => $presets,
    'storeOptions' => $storeOptions,
    'timeZone' => $timeZone,
    'showStore' => true,
]) ?>

<div class="alert alert--warning" role="note" data-trp-attribution>
    <span class="alert__icon" aria-hidden="true">!</span>
    <div>
        <strong>An order difference is not automatically the trainee's mistake.</strong>
        The AI customer can leave out a detail that was in the original order — Google Gemini, in particular, sometimes
        skips a special instruction until the order is read back (a known limitation). Open an attempt's <em>Result</em> to
        read the call's conversation before drawing a conclusion. Scores are never changed by this page.
    </div>
</div>

<?php if ($mistakes['attempts'] === 0): ?>
    <section class="card trp-panel"><p class="trp-empty">No completed attempts with a stored result match these filters in this period.</p></section>
<?php else: ?>
    <div class="trp-grid">
        <section class="card trp-panel" data-trp-chart="mistake-rates">
            <div class="trp-panel__head"><h2 class="trp-panel__title">Share of applicable attempts affected</h2></div>
            <?= SvgChart::bars($bars, 'Share of applicable attempts affected by each order difference', 100.0) ?>
        </section>
        <section class="card trp-panel">
            <div class="trp-panel__head"><h2 class="trp-panel__title">How these are counted</h2></div>
            <p class="trp-explain">Each difference is counted in exactly one row, from the result stored when the attempt was completed (never recalculated). Missing and added products are counted per product line and are also on the Serious mistakes list; wrong order type, payment and delivery address count once per attempt, as that list states them. Which detail of a product differed (quantity, size, option or instruction) is not stored separately — open the attempt's result to see it.</p>
            <p class="trp-explain">"% of applicable" divides by the completed attempts the difference could occur in: delivery address only on delivery orders, customer details only where the customer section was compared.</p>
        </section>
    </div>
    <section class="card trp-panel">
        <?= $this->render(__DIR__ . '/_mistakes-table', ['v' => $v, 'mistakes' => $mistakes, 'detailed' => true]) ?>
    </section>
<?php endif; ?>
</div>
