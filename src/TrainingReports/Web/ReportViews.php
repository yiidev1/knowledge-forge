<?php

declare(strict_types=1);

namespace App\TrainingReports\Web;

use App\TrainingReports\Domain\PersonKey;
use App\TrainingReports\Domain\ReportFilters;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

use function abs;
use function round;

/**
 * Links and small pieces of markup shared by the report templates: every link keeps the current filters, the
 * drill-downs go to the existing AI Order Training pages, and nothing here decides a figure.
 */
final readonly class ReportViews
{
    public const TABS = [
        'overview' => ['Overview', 'training-reports.overview'],
        'trainees' => ['Trainee Performance', 'training-reports.trainees'],
        'stores' => ['Store Performance', 'training-reports.stores'],
        'attempts' => ['Training Attempts', 'training-reports.attempts'],
        'mistakes' => ['Mistake Analysis', 'training-reports.mistakes'],
        'providers' => ['AI Provider Performance', 'training-reports.providers'],
    ];

    /** The parameters a page keeps for itself and does not carry to another tab. */
    private const PAGE_ONLY = ['page' => null, 'sort' => null, 'dir' => null, 'band' => null, 'inactive' => null, 'mistake' => null, 'group' => null, 'person' => null, 'per_page' => null, 'columns' => null];

    /** @param array<string, string> $routeArgs */
    public function __construct(
        private UrlGeneratorInterface $urls,
        private ReportFilters $filters,
        private string $route,
        private array $routeArgs,
        private ReportVisibility $visibility = new ReportVisibility(),
    ) {}

    /** Whether the scope filters (who is included, Login as User attempts, order source) are offered. */
    public function showsScopeFilters(): bool
    {
        return $this->visibility->scopeFilters;
    }

    /** @return array<string, array{0: string, 1: string}> the tabs this installation offers */
    public function tabs(): array
    {
        return $this->visibility->tabs();
    }

    /** @param array<string, string|int|null> $override This page with other filter values. */
    public function here(array $override = []): string
    {
        return $this->urls->generate($this->route, $this->routeArgs, $this->filters->toQuery($override));
    }

    /** Another tab, with the shared filters. */
    public function tab(string $tab): string
    {
        return $this->urls->generate(self::TABS[$tab][1] ?? 'training-reports.overview', [], $this->filters->toQuery(self::PAGE_ONLY));
    }

    /** @param array<string, string|int|null> $override */
    public function attempts(array $override = []): string
    {
        return $this->urls->generate('training-reports.attempts', [], $this->filters->toQuery($override + self::PAGE_ONLY));
    }

    public function person(?PersonKey $key): ?string
    {
        return $key === null ? null : $this->urls->generate('training-reports.trainee', ['group' => $key->group, 'id' => (string) $key->id], $this->filters->toQuery(self::PAGE_ONLY));
    }

    public function store(int $store): string
    {
        return $this->urls->generate('training-reports.store', ['store' => (string) $store], $this->filters->toQuery(self::PAGE_ONLY + ['store' => null]));
    }

    /** The CSV of this page (the complete filtered data, not this page of it). */
    public function csv(): string
    {
        return $this->urls->generate($this->route, $this->routeArgs, $this->filters->toQuery(['page' => null]) + ['export' => 'csv']);
    }

    /** The attempt's existing result page (comparison, Serious mistakes, the conversation). */
    public function result(string $publicId): string
    {
        return $this->urls->generate('ai-training.result', ['attemptId' => $publicId]);
    }

    /** The attempt's existing receipt view. */
    public function receipt(string $publicId): string
    {
        return $this->urls->generate('ai-training.result.receipt', ['attemptId' => $publicId]);
    }

    /** Every attempt at that order (the existing per-order results list). */
    public function orderResults(string $source, int $store, int $order): string
    {
        return $this->urls->generate('ai-training.results', ['source' => $source, 'sourceId' => (string) $store, 'orderId' => (string) $order]);
    }

    /** A sortable column heading. */
    public function th(string $key, string $label, string $title = '', bool $numeric = false, string $defaultSort = ''): string
    {
        $active = $this->filters->sort === $key || ($this->filters->sort === '' && $key === $defaultSort);
        $asc = $this->filters->sort === $key && $this->filters->dir === 'asc';
        $next = $active && !$asc ? 'asc' : 'desc';
        $classes = [];
        if ($numeric) {
            $classes[] = 'num';
        }
        if ($active) {
            $classes[] = 'is-sorted';
            if ($asc) {
                $classes[] = 'is-asc';
            }
        }

        return '<th scope="col"' . ($classes !== [] ? ' class="' . implode(' ', $classes) . '"' : '')
            . ($title !== '' ? ' title="' . Html::encodeAttribute($title) . '"' : '')
            . ($active ? ' aria-sort="' . ($asc ? 'ascending' : 'descending') . '"' : '')
            . '><a href="' . Html::encodeAttribute($this->here(['sort' => $key, 'dir' => $next, 'page' => null])) . '">'
            . Html::encode($label) . '</a></th>';
    }

    /** A plain column heading with an explanation. */
    public static function plainTh(string $label, string $title = '', bool $numeric = false): string
    {
        return '<th scope="col"' . ($numeric ? ' class="num"' : '') . ($title !== '' ? ' title="' . Html::encodeAttribute($title) . '"' : '') . '>'
            . Html::encode($label) . '</th>';
    }

    /** One figure of a page's summary line (an admin `.stat`, laid out on one line by reports.css). */
    public static function kpi(string $label, string $value, string $hint = '', string $title = ''): string
    {
        return '<div class="card stat"' . ($title !== '' ? ' title="' . Html::encodeAttribute($title) . '"' : '') . '>'
            . '<div class="stat__label">' . Html::encode($label) . '</div>'
            . '<div class="stat__value">' . Html::encode($value) . '</div>'
            . ($hint !== '' ? '<div class="stat__hint">' . $hint . '</div>' : '')
            . '</div>';
    }

    /**
     * "vs previous period" for a KPI hint (escaped markup), in neutral words — a change is information, not a verdict.
     * `$short`: only the change itself, with the words as its tooltip.
     */
    public static function change(int|float|null $current, int|float|null $previous, string $suffix = '', bool $short = false): string
    {
        if ($current === null || $previous === null) {
            return '';
        }

        $diff = round((float) $current - (float) $previous, 1);
        if (abs($diff) < 0.05) {
            return $short ? '' : 'Same as the previous period';
        }

        if ($short) {
            return '<span title="Compared with the previous period of the same length">' . ($diff > 0 ? '↑ ' : '↓ ') . Html::encode(ReportFormat::number(abs($diff)) . $suffix) . '</span>';
        }

        return '<span class="trp-delta">' . ($diff > 0 ? '↑ ' : '↓ ') . Html::encode(ReportFormat::number(abs($diff)) . $suffix) . '</span> vs the previous period';
    }

    /** A value, or a faint "N/A". */
    public static function maybe(?string $value): string
    {
        return $value === null || $value === ReportFormat::NA ? '<span class="trp-na">N/A</span>' : Html::encode($value);
    }
}
