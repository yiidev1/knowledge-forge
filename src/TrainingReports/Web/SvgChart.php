<?php

declare(strict_types=1);

namespace App\TrainingReports\Web;

use Yiisoft\Html\Html;

use function count;
use function implode;
use function max;
use function round;
use function sprintf;

/**
 * Small server-rendered SVG charts for the reports — no chart library, no script, nothing inline that the
 * content-security policy refuses (geometry is SVG attributes; colours come from `reports.css` classes).
 * Every bar and point carries a `<title>` with its exact value, and each chart an `aria-label`.
 * An empty data set renders nothing; the page shows its own "no data" text.
 */
final class SvgChart
{
    private const W = 640;
    private const H = 190;
    private const LEFT = 64;
    private const RIGHT = 8;
    private const TOP = 10;
    private const BOTTOM = 26;

    /**
     * Vertical columns over time (counts).
     *
     * @param list<array{label: string, title: string, value: ?float}> $points
     */
    public static function columns(array $points, string $label, string $unit = ''): string
    {
        if ($points === []) {
            return '';
        }

        $top = 0.0;
        foreach ($points as $p) {
            $top = max($top, (float) ($p['value'] ?? 0));
        }
        $top = self::niceMax($top);
        $n = count($points);
        $plotW = self::W - self::LEFT - self::RIGHT;
        $plotH = self::H - self::TOP - self::BOTTOM;
        $slot = $plotW / $n;
        $barW = max(1.0, $slot * 0.7);
        $out = [self::open($label), self::grid($top, $unit)];

        foreach ($points as $i => $p) {
            $value = (float) ($p['value'] ?? 0);
            $h = $top > 0 ? $value / $top * $plotH : 0.0;
            $x = self::LEFT + $i * $slot + ($slot - $barW) / 2;
            $y = self::TOP + $plotH - $h;
            $out[] = sprintf(
                '<rect class="trc-bar" x="%s" y="%s" width="%s" height="%s"><title>%s</title></rect>',
                self::n($x),
                self::n($y),
                self::n($barW),
                self::n(max($h, $value > 0 ? 1.0 : 0.0)),
                Html::encode($p['title'] . ': ' . self::value($p['value'], $unit)),
            );
        }

        $out[] = self::xLabels($points, $slot);
        $out[] = '</svg>';

        return implode('', $out);
    }

    /**
     * A line over time between fixed bounds (e.g. 0–100 %); a bucket without a value is a gap, not a zero.
     *
     * @param list<array{label: string, title: string, value: ?float}> $points
     */
    public static function line(array $points, string $label, string $unit = '%', ?float $fixedMax = 100.0): string
    {
        $values = [];
        foreach ($points as $p) {
            if ($p['value'] !== null) {
                $values[] = $p['value'];
            }
        }

        if ($values === []) {
            return '';
        }

        $top = $fixedMax ?? self::niceMax(max($values));
        $n = count($points);
        $plotW = self::W - self::LEFT - self::RIGHT;
        $plotH = self::H - self::TOP - self::BOTTOM;
        $slot = $plotW / $n;
        $out = [self::open($label), self::grid($top, $unit)];
        $segment = [];
        $paths = [];

        foreach ($points as $i => $p) {
            if ($p['value'] === null) {
                if ($segment !== []) {
                    $paths[] = $segment;
                }
                $segment = [];
                continue;
            }
            $x = self::LEFT + $i * $slot + $slot / 2;
            $y = self::TOP + $plotH - ($top > 0 ? min($p['value'], $top) / $top * $plotH : 0.0);
            $segment[] = [$x, $y, $p];
        }
        if ($segment !== []) {
            $paths[] = $segment;
        }

        foreach ($paths as $path) {
            $coords = [];
            foreach ($path as [$x, $y]) {
                $coords[] = self::n($x) . ',' . self::n($y);
            }
            if (count($coords) > 1) {
                $out[] = '<polyline class="trc-line" points="' . implode(' ', $coords) . '"/>';
            }
            foreach ($path as [$x, $y, $p]) {
                $out[] = sprintf(
                    '<circle class="trc-dot" cx="%s" cy="%s" r="3.5"><title>%s</title></circle>',
                    self::n($x),
                    self::n($y),
                    Html::encode($p['title'] . ': ' . self::value($p['value'], $unit)),
                );
            }
        }

        $out[] = self::xLabels($points, $slot);
        $out[] = '</svg>';

        return implode('', $out);
    }

    /**
     * Horizontal bars for a ranking or a breakdown; each row may link somewhere (drill-down).
     *
     * @param list<array{label: string, value: float, display: string, href?: ?string}> $rows
     */
    public static function bars(array $rows, string $label, ?float $fixedMax = null): string
    {
        if ($rows === []) {
            return '';
        }

        $top = $fixedMax ?? 0.0;
        if ($fixedMax === null) {
            foreach ($rows as $r) {
                $top = max($top, $r['value']);
            }
        }
        $rowH = 28;
        $labelW = 250;
        $valueW = 90;
        $plotW = self::W - $labelW - $valueW;
        $height = count($rows) * $rowH + 4;
        $out = [sprintf(
            '<svg class="trc-chart trc-chart--bars" viewBox="0 0 %d %d" role="img" aria-label="%s" preserveAspectRatio="xMinYMin meet">',
            self::W,
            $height,
            Html::encodeAttribute($label),
        )];

        foreach ($rows as $i => $r) {
            $y = 2 + $i * $rowH;
            $w = $top > 0 ? $r['value'] / $top * $plotW : 0.0;
            $text = mb_strlen($r['label']) > 34 ? mb_substr($r['label'], 0, 33) . '…' : $r['label'];
            $row = sprintf(
                '<text class="trc-label" x="0" y="%s">%s</text>'
                . '<rect class="trc-track" x="%d" y="%s" width="%d" height="14" rx="3"/>'
                . '<rect class="trc-bar" x="%d" y="%s" width="%s" height="14" rx="3"><title>%s</title></rect>'
                . '<text class="trc-value" x="%d" y="%s">%s</text>',
                self::n($y + 15),
                Html::encode($text),
                $labelW,
                self::n($y + 4),
                $plotW,
                $labelW,
                self::n($y + 4),
                self::n(max($w, $r['value'] > 0 ? 2.0 : 0.0)),
                Html::encode($r['label'] . ': ' . $r['display']),
                $labelW + $plotW + 8,
                self::n($y + 15),
                Html::encode($r['display']),
            );
            $href = $r['href'] ?? null;
            $out[] = $href !== null ? '<a href="' . Html::encodeAttribute($href) . '">' . $row . '</a>' : $row;
        }

        $out[] = '</svg>';

        return implode('', $out);
    }

    private static function open(string $label): string
    {
        return sprintf(
            '<svg class="trc-chart" viewBox="0 0 %d %d" role="img" aria-label="%s" preserveAspectRatio="xMinYMin meet">',
            self::W,
            self::H,
            Html::encodeAttribute($label),
        );
    }

    private static function grid(float $top, string $unit): string
    {
        $plotH = self::H - self::TOP - self::BOTTOM;
        $out = [];
        foreach ([0.0, 0.5, 1.0] as $share) {
            $y = self::TOP + $plotH - $share * $plotH;
            $out[] = sprintf(
                '<line class="trc-grid" x1="%d" y1="%s" x2="%d" y2="%s"/><text class="trc-axis" x="%d" y="%s" text-anchor="end">%s</text>',
                self::LEFT,
                self::n($y),
                self::W - self::RIGHT,
                self::n($y),
                self::LEFT - 6,
                self::n($y + 4),
                Html::encode(self::value($top * $share, $unit)),
            );
        }

        return implode('', $out);
    }

    /** @param list<array{label: string, title: string, value: ?float}> $points */
    private static function xLabels(array $points, float $slot): string
    {
        $n = count($points);
        $every = max(1, (int) ceil($n / 8));
        $out = [];
        foreach ($points as $i => $p) {
            if ($i % $every !== 0) {
                continue;
            }
            $out[] = sprintf(
                '<text class="trc-axis" x="%s" y="%d" text-anchor="middle">%s</text>',
                self::n(self::LEFT + $i * $slot + $slot / 2),
                self::H - 8,
                Html::encode($p['label']),
            );
        }

        return implode('', $out);
    }

    private static function niceMax(float $value): float
    {
        if ($value <= 0) {
            return 1.0;
        }
        $magnitude = 10 ** floor(log10($value));
        foreach ([1, 2, 2.5, 5, 10] as $step) {
            if ($value <= $step * $magnitude) {
                return $step * $magnitude;
            }
        }

        return 10 * $magnitude;
    }

    private static function value(?float $value, string $unit): string
    {
        if ($value === null) {
            return 'no data';
        }

        return match ($unit) {
            '%' => rtrim(rtrim(number_format($value, 1), '0'), '.') . '%',
            's' => ReportFormat::duration($value),
            default => rtrim(rtrim(number_format($value, 1), '0'), '.'),
        };
    }

    private static function n(float $value): string
    {
        return (string) round($value, 1);
    }
}
