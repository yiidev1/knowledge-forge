<?php

declare(strict_types=1);

use Yiisoft\Html\Html;

/**
 * "What to check": the rows of the comparison below that cost something, in plain words, first on the reader's own
 * result. Read from {@see \App\Training\Web\ResultFindings}; the comparison itself is unchanged and follows.
 *
 * @var list<array{kind: 'missed'|'added'|'different', what: string, field: ?string, expected: ?string, entered: ?string}> $findings
 */

// Quantities are stored with decimals ("2.000"); read as a person writes them. Anything else as it was recorded.
$say = static function (?string $v): string {
    $v = trim((string) $v);

    return $v === '' ? 'nothing' : (preg_match('/\A\d+\.\d+\z/', $v) === 1 ? rtrim(rtrim($v, '0'), '.') : $v);
};
$words = ['missed' => 'Missed', 'added' => 'Not ordered', 'different' => 'Different'];
?>
<section class="card tr-findings" data-tr-findings="<?= count($findings) ?>" aria-labelledby="tr-findings-title">
    <?php if ($findings === []): ?>
        <h2 class="tr-findings__title" id="tr-findings-title">Everything matches</h2>
        <p class="tr-findings__lead">The order you entered is what the customer asked for.</p>
    <?php else: ?>
        <h2 class="tr-findings__title" id="tr-findings-title"><?= count($findings) === 1 ? '1 thing to check' : count($findings) . ' things to check' ?></h2>
        <ul class="tr-findings__list">
            <?php foreach ($findings as $f): ?>
                <li class="tr-finding tr-finding--<?= Html::encodeAttribute($f['kind']) ?>">
                    <span class="tr-finding__kind"><?= Html::encode($words[$f['kind']]) ?></span>
                    <span>
                        <strong><?= Html::encode($f['what']) ?></strong><?php if ($f['kind'] === 'missed'): ?> — the customer ordered <?= Html::encode($f['expected'] === null ? 'it' : $say($f['expected'])) ?>, and it is not on your order.
                        <?php elseif ($f['kind'] === 'added'): ?> — the customer did not order this.
                        <?php else: ?><?= $f['field'] === null ? '' : ', ' . Html::encode(strtolower($f['field'])) ?> — the customer said <em><?= Html::encode($say($f['expected'])) ?></em>, you entered <em><?= Html::encode($say($f['entered'])) ?></em>.<?php endif; ?>
                    </span>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
