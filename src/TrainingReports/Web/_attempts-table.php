<?php

declare(strict_types=1);

use App\TrainingReports\Domain\PersonKey;
use App\TrainingReports\Web\ReportFormat;
use App\TrainingReports\Web\ReportViews;
use Yiisoft\Html\Html;

/**
 * One row per training: when, who (and in which role), where, which order, the trainee's Practice Order and its total,
 * the score, the call time and the status — and the existing result page (order comparison and the call's conversation) and receipt.
 * Technical details (ids, AI model, prompt version, provider measurements) stay off this table.
 *
 * @var Yiisoft\View\WebView $this
 * @var ReportViews $v
 * @var list<array<string, mixed>> $rows
 * @var bool $showPerson
 * @var bool $showStore false on a store's own page, where every row is that store
 * @var App\Shared\Application\Time\AppTimeZone $timeZone
 */

$int = static fn(mixed $x): int => is_int($x) ? $x : 0;
$str = static fn(mixed $x): string => is_string($x) ? $x : '';
$opt = static fn(mixed $x): ?string => is_string($x) && $x !== '' ? $x : null;
?>
<div class="table-wrap">
    <table class="table trp-table" data-trp-attempts>
        <thead>
            <tr>
                <?= $v->th('started', 'Training date', 'When the training started', false, 'started') ?>
                <?php if ($showPerson): ?><?= $v->th('person', 'Trainee', '', false, 'started') ?><?php endif; ?>
                <?php if ($showStore): ?><?= $v->th('store', 'Store', '', false, 'started') ?><?php endif; ?>
                <?= $v->th('order', 'Original order', 'The order the AI customer placed (from the restaurant\'s real orders)', false, 'started') ?>
                <?= ReportViews::plainTh('Practice order', 'The order the trainee entered in Order58 Practice Orders and its total; the original order\'s total is on the result page') ?>
                <?= ReportViews::plainTh('Attempt', "The trainee's try number at that order", true) ?>
                <?= $v->th('score', 'Score', 'Overall Match Score', true, 'started') ?>
                <?= $v->th('call', 'Call time', 'Time on the call with the AI customer (all calls of this training)', true, 'started') ?>
                <?= ReportViews::plainTh('Status') ?>
                <?= ReportViews::plainTh('Recording', 'Every few trainings of each trainee are recorded — both sides of the call — for review') ?>
                <th scope="col" class="trp-action"></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($rows as $row): ?>
                <?php
                $publicId = $str($row['publicId'] ?? null);
                $person = $row['person'] ?? null;
                $personHref = $person instanceof PersonKey ? $v->person($person) : null;
                $status = $str($row['status'] ?? null);
                $rawScore = $row['score'] ?? null;
                $score = is_float($rawScore) ? $rawScore : null;
                $rawSeconds = $row['seconds'] ?? null;
                $seconds = is_int($rawSeconds) ? $rawSeconds : null;
                $rawPractice = $row['practiceOrder'] ?? null;
                $practice = is_int($rawPractice) ? $rawPractice : null;
                $type = $opt($row['orderType'] ?? null);
                ?>
                <tr data-trp-attempt="<?= Html::encodeAttribute($publicId) ?>">
                    <td><?= Html::encode(ReportFormat::when($opt($row['startedAt'] ?? null), $timeZone, 'M j, Y')) ?><span class="trp-sub"><?= Html::encode(ReportFormat::when($opt($row['startedAt'] ?? null), $timeZone, 'g:i A')) ?></span></td>
                    <?php if ($showPerson): ?>
                        <td class="trp-name"><?php if ($personHref !== null): ?><a href="<?= Html::encodeAttribute($personHref) ?>"><?= Html::encode($str($row['personName'] ?? null)) ?></a><?php else: ?><?= Html::encode($str($row['personName'] ?? null)) ?><?php endif; ?><span class="trp-sub" title="The role this training was made in"><?= Html::encode(ucfirst(strtolower($str($row['actorType'] ?? null)))) ?></span></td>
                    <?php endif; ?>
                    <?php if ($showStore): ?><td class="trp-name"><a href="<?= Html::encodeAttribute($v->store($int($row['store'] ?? null))) ?>"><?= Html::encode($str($row['storeName'] ?? null)) ?></a></td><?php endif; ?>
                    <td>#<?= $int($row['order'] ?? null) ?><?php if ($type !== null): ?><span class="trp-sub"><?= Html::encode(ReportFormat::orderType($type)) ?></span><?php endif; ?></td>
                    <td><?php if ($practice === null): ?><span class="trp-na">—</span><?php else: ?><?= Html::encode(ReportFormat::money($opt($row['practiceTotal'] ?? null))) ?><span class="trp-sub">#<?= $practice ?></span><?php endif; ?></td>
                    <td class="num"><?= $int($row['attemptNo'] ?? null) ?></td>
                    <td class="num trp-strong" data-trp-score><?= $status === 'COMPLETED' ? ReportViews::maybe(ReportFormat::score($score)) : '<span class="trp-na">—</span>' ?></td>
                    <td class="num"><?= ReportViews::maybe(ReportFormat::duration($seconds === null ? null : (float) $seconds)) ?></td>
                    <td><span class="badge badge--<?= ReportFormat::statusBadge($status) ?>"><?= Html::encode(ReportFormat::status($status, $str($row['callStatus'] ?? null))) ?></span></td>
                    <td data-trp-recording="<?= Html::encodeAttribute($str($row['recording'] ?? null)) ?>">
                        <?php $recording = $str($row['recording'] ?? null); ?>
                        <?php if ($recording === 'available'): ?>
                            <a href="<?= Html::encodeAttribute($v->result($publicId)) ?>#aot-recording" title="Listen to the recorded call on the result page">&#9654; Listen</a>
                        <?php elseif ($recording === 'processing'): ?>
                            <span class="trp-sub" title="The call is running or its recording is still being saved">Processing</span>
                        <?php elseif ($recording === 'unavailable'): ?>
                            <span class="trp-sub" title="This training was selected for recording, but no usable recording was saved">Unavailable</span>
                        <?php else: ?>
                            <span class="trp-na">—</span>
                        <?php endif; ?>
                    </td>
                    <td class="trp-action">
                        <a href="<?= Html::encodeAttribute($v->result($publicId)) ?>" title="The order comparison and the call's conversation">View result</a>
                        <?php if ($status === 'COMPLETED'): ?>
                            <a href="<?= Html::encodeAttribute($v->receipt($publicId)) ?>">Receipt</a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
