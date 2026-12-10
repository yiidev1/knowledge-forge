<?php

declare(strict_types=1);

use App\TrainingReports\Domain\PerformanceBand;
use App\TrainingReports\Domain\PersonKey;
use App\TrainingReports\Web\ReportFormat;
use App\TrainingReports\Web\ReportViews;
use Yiisoft\Html\Html;

/**
 * One row per person. By default the management columns: who, how much training, how accurate, how long, their
 * performance and when they last trained. "More columns" adds role, account status, highest / lowest / latest score,
 * the change and unfinished attempts. A missing value prints N/A, never 0 %.
 *
 * @var Yiisoft\View\WebView $this
 * @var ReportViews $v
 * @var list<array<string, mixed>> $rows
 * @var bool $wide the extra columns too
 * @var bool $sortable
 * @var App\Shared\Application\Time\AppTimeZone $timeZone
 */

$int = static fn(mixed $x): int => is_int($x) ? $x : 0;
$float = static fn(mixed $x): ?float => is_float($x) ? $x : (is_int($x) ? (float) $x : null);
$str = static fn(mixed $x): string => is_string($x) ? $x : '';
$opt = static fn(mixed $x): ?string => is_string($x) && $x !== '' ? $x : null;
$th = static fn(string $key, string $label, string $title = '', bool $num = false): string => $sortable
    ? $v->th($key, $label, $title, $num, 'last')
    : ReportViews::plainTh($label, $title, $num);
?>
<div class="table-wrap">
    <table class="table trp-table" data-trp-people>
        <thead>
            <tr>
                <?= $th('name', 'Trainee') ?>
                <?php if ($wide): ?>
                    <?= ReportViews::plainTh('Role', 'Current role in the user list') ?>
                    <?= ReportViews::plainTh('Account', 'Account status in the user list') ?>
                <?php endif; ?>
                <?= $th('attempts', 'Attempts', 'Trainings started or completed', true) ?>
                <?= $th('completed', 'Completed', '', true) ?>
                <?php if ($wide): ?><?= ReportViews::plainTh('Incomplete', 'Started but not finished, or cancelled', true) ?><?php endif; ?>
                <?= $th('orders', 'Unique orders', 'Different orders practised', true) ?>
                <?= $th('avg', 'Average score', 'Average score of completed trainings', true) ?>
                <?php if ($wide): ?>
                    <?= $th('best', 'Highest', '', true) ?>
                    <?= $th('worst', 'Lowest', '', true) ?>
                    <?= $th('latest', 'Latest', 'Score of the most recent completed training', true) ?>
                    <?= $th('improvement', 'Change', 'Latest score minus first score in the period (points)', true) ?>
                <?php endif; ?>
                <?= $th('avg_call', 'Average call time', 'Per completed training (hours:minutes:seconds)', true) ?>
                <?= $th('total_call', 'Total call time', 'All training calls, finished or not (hours:minutes:seconds)', true) ?>
                <?= ReportViews::plainTh('Performance', 'Based on the average score, once someone has enough completed trainings') ?>
                <?= $th('last', 'Last training') ?>
                <?= ReportViews::plainTh('') ?>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($rows as $row): ?>
                <?php
                $key = $row['key'] ?? null;
                $band = $row['band'] ?? null;
                $href = $key instanceof PersonKey ? $v->person($key) : null;
                $username = $str($row['username'] ?? null);
                $name = $str($row['name'] ?? null);
                ?>
                <tr data-trp-person="<?= Html::encodeAttribute($key instanceof PersonKey ? $key->toString() : '') ?>">
                    <td class="trp-name">
                        <?php if ($href !== null): ?><a href="<?= Html::encodeAttribute($href) ?>"><?= Html::encode($name) ?></a><?php else: ?><?= Html::encode($name) ?><?php endif; ?>
                        <?php if ($username !== '' && $username !== $name): ?><span class="trp-sub"><?= Html::encode($username) ?></span><?php endif; ?>
                    </td>
                    <?php if ($wide): ?>
                        <td><?= Html::encode($str($row['role'] ?? null)) ?></td>
                        <td><?= Html::encode($str($row['status'] ?? null)) ?></td>
                    <?php endif; ?>
                    <td class="num"><?= $int($row['attempts'] ?? null) ?></td>
                    <td class="num"><?= $int($row['completed'] ?? null) ?></td>
                    <?php if ($wide): ?><td class="num"><?= $int($row['incomplete'] ?? null) + $int($row['cancelled'] ?? null) ?></td><?php endif; ?>
                    <td class="num"><?= $int($row['orders'] ?? null) ?></td>
                    <td class="num trp-strong" data-trp-avg><?= ReportViews::maybe(ReportFormat::score($float($row['avgScore'] ?? null))) ?></td>
                    <?php if ($wide): ?>
                        <td class="num"><?= ReportViews::maybe(ReportFormat::score($float($row['best'] ?? null))) ?></td>
                        <td class="num"><?= ReportViews::maybe(ReportFormat::score($float($row['worst'] ?? null))) ?></td>
                        <td class="num"><?= ReportViews::maybe(ReportFormat::score($float($row['latestScore'] ?? null))) ?></td>
                        <td class="num" data-trp-change><?= ReportViews::maybe(ReportFormat::delta($float($row['improvement'] ?? null), ' pts')) ?></td>
                    <?php endif; ?>
                    <td class="num"><?= ReportViews::maybe(ReportFormat::duration($float($row['avgSeconds'] ?? null))) ?></td>
                    <td class="num"><?= Html::encode(ReportFormat::duration($int($row['totalSeconds'] ?? null))) ?></td>
                    <td><?php if ($band instanceof PerformanceBand): ?><span class="badge badge--<?= $band->badge() ?>" data-trp-band="<?= $band->value ?>"><?= Html::encode($band->label()) ?></span><?php endif; ?></td>
                    <td><?= Html::encode(ReportFormat::when($opt($row['lastAt'] ?? null), $timeZone, 'M j, Y')) ?></td>
                    <td class="trp-action"><?php if ($href !== null): ?><a class="btn btn--ghost btn--sm" href="<?= Html::encodeAttribute($href) ?>">View report</a><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
