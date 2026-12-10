<?php

declare(strict_types=1);

use App\Shared\Application\Time\AppTimeZone;
use App\TrainingReports\Domain\PerformanceBands;
use App\TrainingReports\Domain\ReportFilters;
use App\TrainingReports\Web\ReportFormat;
use App\TrainingReports\Web\ReportViews;
use App\TrainingReports\Web\TrainingReportsAsset;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * AI Provider Performance: OpenAI vs Gemini (by model and prompt version if asked) — the AI customer's conversation
 * measurements kept apart from the trainees' order accuracy, with the sample sizes and the order mix behind each.
 * Read from stored data only: this page makes no AI call and estimates no cost.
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
 * @var list<array<string, mixed>> $rows
 */

$assetManager->register(TrainingReportsAsset::class);
$this->setTitle('AI Provider Performance — AI Training Reports');
$this->setParameter('breadcrumbs', [['label' => 'AI Training Reports', 'route' => 'training-reports.overview'], ['label' => 'AI Provider Performance']]);
$v = new ReportViews($urlGenerator, $filters, $routeName, $routeArgs, $visibility);
$int = static fn(mixed $x): int => is_int($x) ? $x : 0;
$float = static fn(mixed $x): ?float => is_float($x) ? $x : (is_int($x) ? (float) $x : null);
$str = static fn(mixed $x): string => is_string($x) ? $x : '';
$label = static function (array $r) use ($str): string {
    $parts = [ReportFormat::provider($str($r['provider'] ?? null))];
    if (array_key_exists('model', $r) && $r['model'] !== null) {
        $parts[] = $str($r['model']) !== '' ? $str($r['model']) : 'model not recorded';
    }
    if (array_key_exists('prompt', $r) && $r['prompt'] !== null) {
        $parts[] = $str($r['prompt']) !== '' ? $str($r['prompt']) : 'prompt not recorded';
    }

    return implode(' · ', $parts);
};
$hidden = $filters->group !== 'provider' ? ['group' => $filters->group] : [];
?>
<div class="trp" data-trp-page="providers">
<?= $this->render(__DIR__ . '/_header', [
    'v' => $v,
    'filters' => $filters,
    'tab' => $tab,
    'title' => 'AI Provider Performance',
    'subtitle' => 'The AI customer — OpenAI and Google Gemini — from stored training data, ' . Html::encode(ReportFormat::day($filters->range->from) . ' to ' . ReportFormat::day($filters->range->to)) . '. No AI call is made by this page.',
    'formAction' => $urlGenerator->generate($routeName, $routeArgs),
    'hidden' => $hidden,
    'exportable' => true,
    'presets' => $presets,
    'storeOptions' => $storeOptions,
    'timeZone' => $timeZone,
    'showStore' => true,
]) ?>

<div class="filter-bar" aria-label="Group by" data-trp-group>
    <?php foreach (ReportFilters::GROUPS as $value => $text): ?>
        <a class="filter-chip<?= $filters->group === $value ? ' filter-chip--active' : '' ?>" href="<?= Html::encodeAttribute($v->here(['group' => $value === 'provider' ? null : $value])) ?>">By <?= Html::encode(strtolower($text)) ?></a>
    <?php endforeach; ?>
</div>

<?php if ($rows === []): ?>
    <section class="card trp-panel"><p class="trp-empty">No attempts match these filters in this period.</p></section>
<?php else: ?>
    <section class="card trp-panel" data-trp-conversation>
        <div class="trp-panel__head">
            <h2 class="trp-panel__title">Conversation performance (the AI customer)</h2>
            <p class="trp-panel__note">Measured by the trainee's browser during each call</p>
        </div>
        <div class="table-wrap">
            <table class="table trp-table">
                <thead>
                    <tr>
                        <?= ReportViews::plainTh('AI customer') ?>
                        <?= ReportViews::plainTh('Calls', 'Calls of the attempts (Call Again counts each call)', true) ?>
                        <?= ReportViews::plainTh('Measured calls', 'Calls whose measurements were saved when they ended', true) ?>
                        <?= ReportViews::plainTh('Response samples', 'Answers timed: from the employee\'s last sound to the customer becoming audible', true) ?>
                        <?= ReportViews::plainTh('Avg response', '', true) ?>
                        <?= ReportViews::plainTh('Median', '', true) ?>
                        <?= ReportViews::plainTh('P95', '95% of answers came faster than this', true) ?>
                        <?= ReportViews::plainTh('Avg connect', 'Time to connect a call', true) ?>
                        <?= ReportViews::plainTh('Provider errors', 'Calls that saved a provider or connection error', true) ?>
                        <?= ReportViews::plainTh('Reconnects', '', true) ?>
                        <?= ReportViews::plainTh('Interruptions', 'Times the customer\'s speech was cut off by the employee talking', true) ?>
                        <?= ReportViews::plainTh('Tool failures', '', true) ?>
                        <?= ReportViews::plainTh('Reported tokens', 'Token usage as the browser received it (calls with usage / measured calls). Not a cost: prices are not stored.', true) ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr data-trp-provider="<?= Html::encodeAttribute($str($r['provider'] ?? null)) ?>">
                            <td><?= Html::encode($label($r)) ?></td>
                            <td class="num"><?= $int($r['calls'] ?? null) ?></td>
                            <td class="num"><?= $int($r['metricCalls'] ?? null) ?></td>
                            <td class="num" data-trp-latency-n><?= $int($r['latencyN'] ?? null) ?></td>
                            <td class="num"><?= ReportViews::maybe(ReportFormat::ms($float($r['latencyAvg'] ?? null))) ?></td>
                            <td class="num" data-trp-latency-median><?= ReportViews::maybe(ReportFormat::ms($float($r['latencyMedian'] ?? null))) ?></td>
                            <td class="num"><?= ReportViews::maybe(ReportFormat::ms($float($r['latencyP95'] ?? null))) ?></td>
                            <td class="num"><?= ReportViews::maybe(ReportFormat::ms($float($r['connectMs'] ?? null))) ?></td>
                            <td class="num"><?= $int($r['errors'] ?? null) ?></td>
                            <td class="num"><?= $int($r['reconnects'] ?? null) ?></td>
                            <td class="num"><?= $int($r['interruptions'] ?? null) ?></td>
                            <td class="num"><?= $int($r['toolFailures'] ?? null) ?></td>
                            <td class="num"><?= $int($r['tokenCalls'] ?? null) > 0 ? Html::encode(ReportFormat::number($int($r['tokens'] ?? null))) . '<span class="trp-sub">' . $int($r['tokenCalls'] ?? null) . ' / ' . $int($r['metricCalls'] ?? null) . ' calls</span>' : '<span class="trp-na">N/A</span>' ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="trp-explain">Response time is measured in the trainee's browser per answer, so the microphone, the network and the employee's own pauses are part of it. Measurements exist only for calls that ended normally enough to save them; older calls have none. API cost is not shown: the system does not store prices or invoices, and estimating it would be guessing.</p>
    </section>

    <section class="card trp-panel" data-trp-endings>
        <div class="trp-panel__head"><h2 class="trp-panel__title">How calls ended</h2><p class="trp-panel__note">The latest call of each attempt</p></div>
        <div class="table-wrap">
            <table class="table trp-table">
                <thead><tr><th>AI customer</th><th class="trp-wrap">Endings</th></tr></thead>
                <tbody>
                    <?php foreach ($rows as $r): ?>
                        <?php $endings = is_array($r['endings'] ?? null) ? $r['endings'] : []; ?>
                        <tr>
                            <td><?= Html::encode($label($r)) ?></td>
                            <td class="trp-wrap">
                                <?php if ($endings === []): ?><span class="trp-na">None recorded</span><?php endif; ?>
                                <?php foreach ($endings as $reason => $n): ?>
                                    <span class="trp-chip"><?= Html::encode(ReportFormat::ending((string) $reason)) ?>: <?= is_int($n) ? $n : 0 ?></span>
                                <?php endforeach; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="trp-explain">"Connection lost", "Provider or connection error", "No answer" and "Time limit reached" are the endings that were not a normal goodbye.</p>
    </section>

    <section class="card trp-panel" data-trp-accuracy>
        <div class="trp-panel__head">
            <h2 class="trp-panel__title">Trainees' results with each AI customer</h2>
            <p class="trp-panel__note">The score measures the trainee's order entry, not the provider</p>
        </div>
        <div class="table-wrap">
            <table class="table trp-table">
                <thead>
                    <tr>
                        <?= ReportViews::plainTh('AI customer') ?>
                        <?= ReportViews::plainTh('Attempts', '', true) ?>
                        <?= ReportViews::plainTh('Trainees', '', true) ?>
                        <?= ReportViews::plainTh('Stores', '', true) ?>
                        <?= ReportViews::plainTh('Completed', '', true) ?>
                        <?= ReportViews::plainTh('Incomplete', 'Not finished, or cancelled after the call started', true) ?>
                        <?= ReportViews::plainTh('Avg score', 'Average stored score of completed attempts', true) ?>
                        <?= ReportViews::plainTh('With serious mistakes', 'Completed attempts with at least one Serious mistake', true) ?>
                        <?= ReportViews::plainTh('Avg call', '', true) ?>
                        <?= ReportViews::plainTh('Delivery share', 'Order mix: share of delivery orders', true) ?>
                        <?= ReportViews::plainTh('Avg items', 'Order mix: average product lines per order', true) ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td><?= Html::encode($label($r)) ?></td>
                            <td class="num"><?= $int($r['attempts'] ?? null) ?></td>
                            <td class="num"><?= $int($r['people'] ?? null) ?></td>
                            <td class="num"><?= $int($r['stores'] ?? null) ?></td>
                            <td class="num"><?= $int($r['completed'] ?? null) ?></td>
                            <td class="num"><?= $int($r['incomplete'] ?? null) + $int($r['cancelled'] ?? null) ?></td>
                            <td class="num"><?= ReportViews::maybe(ReportFormat::score($float($r['avgScore'] ?? null))) ?><span class="trp-sub">of <?= $int($r['scored'] ?? null) ?></span></td>
                            <td class="num"><?= ReportViews::maybe(ReportFormat::rate($int($r['withSerious'] ?? null), $int($r['withResult'] ?? null))) ?></td>
                            <td class="num"><?= ReportViews::maybe(ReportFormat::duration($float($r['avgSeconds'] ?? null))) ?></td>
                            <td class="num"><?= ReportViews::maybe(ReportFormat::rate($int($r['delivery'] ?? null), $int($r['attempts'] ?? null))) ?></td>
                            <td class="num"><?= ReportViews::maybe($float($r['avgItems'] ?? null) === null ? null : ReportFormat::number((float) $float($r['avgItems'] ?? null))) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="trp-explain">Compare providers only with enough attempts on each side and a similar order mix (delivery share, items per order, stores). A difference in score can come from the trainees and orders as much as from the AI customer. Known limitation: Google Gemini sometimes leaves out a special instruction until the read-back.</p>
    </section>
<?php endif; ?>
</div>
