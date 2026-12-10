<?php

declare(strict_types=1);

use App\TrainingReports\Domain\MistakeCategory;
use App\TrainingReports\Domain\PersonKey;
use App\TrainingReports\Web\ReportFormat;
use App\TrainingReports\Web\ReportViews;
use Yiisoft\Html\Html;

/**
 * The order-difference categories over the filtered completed attempts (stored results only).
 *
 * @var Yiisoft\View\WebView $this
 * @var ReportViews $v
 * @var array{attempts: int, categories: list<array{category: MistakeCategory, occurrences: int, attempts: int, people: int, applicable: int}>, byStore: array<string, list<array{store: int, name: string, occurrences: int, attempts: int}>>, byPerson: array<string, list<array{key: PersonKey, name: string, occurrences: int, attempts: int}>>, storeTop: array<int, ?MistakeCategory>} $mistakes
 * @var bool $detailed with the most affected stores and trainees
 */
?>
<div class="table-wrap">
    <table class="table trp-table" data-trp-mistakes>
        <thead>
            <tr>
                <?= ReportViews::plainTh('Order difference') ?>
                <?= ReportViews::plainTh('Occurrences', 'Products for the product categories; one per attempt for order type, payment and address; one per field for customer details', true) ?>
                <?= ReportViews::plainTh('Attempts affected', '', true) ?>
                <?= ReportViews::plainTh('% of applicable', 'Attempts affected ÷ completed attempts it could apply to', true) ?>
                <?= ReportViews::plainTh('Trainees affected', '', true) ?>
                <?php if ($detailed): ?>
                    <?= ReportViews::plainTh('Most affected stores') ?>
                    <?= ReportViews::plainTh('Most affected trainees') ?>
                <?php endif; ?>
                <?= ReportViews::plainTh('') ?>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($mistakes['categories'] as $c): ?>
                <?php $key = $c['category']->value; ?>
                <tr data-trp-mistake="<?= $key ?>">
                    <td class="trp-wrap">
                        <?= Html::encode($c['category']->label()) ?>
                        <?php if ($c['category']->isSerious()): ?> <span class="badge badge--error" title="On the result page's Serious mistakes list">Serious</span><?php endif; ?>
                        <span class="trp-sub"><?= Html::encode($c['category']->help()) ?></span>
                    </td>
                    <td class="num" data-trp-occurrences><?= $c['occurrences'] ?></td>
                    <td class="num" data-trp-affected><?= $c['attempts'] ?></td>
                    <td class="num"><?= ReportViews::maybe(ReportFormat::rate($c['attempts'], $c['applicable'])) ?><span class="trp-sub">of <?= $c['applicable'] ?></span></td>
                    <td class="num"><?= $c['people'] ?></td>
                    <?php if ($detailed): ?>
                        <td class="trp-wrap">
                            <?php foreach ($mistakes['byStore'][$key] ?? [] as $s): ?>
                                <a href="<?= Html::encodeAttribute($v->store($s['store'])) ?>"><?= Html::encode($s['name']) ?></a> (<?= $s['occurrences'] ?>)<br>
                            <?php endforeach; ?>
                        </td>
                        <td class="trp-wrap">
                            <?php foreach ($mistakes['byPerson'][$key] ?? [] as $p): ?>
                                <a href="<?= Html::encodeAttribute((string) $v->person($p['key'])) ?>"><?= Html::encode($p['name']) ?></a> (<?= $p['occurrences'] ?>)<br>
                            <?php endforeach; ?>
                        </td>
                    <?php endif; ?>
                    <td>
                        <?php if ($c['attempts'] > 0): ?>
                            <a class="btn btn--ghost btn--sm" href="<?= Html::encodeAttribute($v->attempts(['mistake' => $key])) ?>">View attempts</a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
