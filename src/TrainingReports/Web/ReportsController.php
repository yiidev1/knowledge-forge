<?php

declare(strict_types=1);

namespace App\TrainingReports\Web;

use App\Shared\Application\Time\AppTimeZone;
use App\Shared\Domain\Clock\ClockInterface;
use App\TrainingReports\Domain\PerformanceBands;
use App\TrainingReports\Domain\PersonKey;
use App\TrainingReports\Domain\ReportDatePreset;
use App\TrainingReports\Domain\ReportFilters;
use App\TrainingReports\Domain\TimeSeries;
use App\TrainingReports\Infrastructure\DbTrainingReportReader;
use Generator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Router\CurrentRoute;
use Yiisoft\Yii\View\Renderer\WebViewRenderer;

use function array_reverse;
use function count;
use function is_int;

/**
 * AI Training Reports (administrators only): Overview, Trainee Performance (+ one person's report), Store Performance
 * (+ one store's report) and Training Attempts — read-only, management-level pages over the attempts AI Order Training
 * already stores, the lists exportable as CSV (`?export=csv`) with the same filters. Mistake Analysis and AI Provider
 * Performance are kept but hidden ({@see ReportVisibility}): while hidden they answer 404.
 *
 * Nothing here writes, recalculates a score or calls an AI provider. Drill-downs open the EXISTING result page
 * (order comparison and the call's conversation) and receipt of an attempt.
 */
final readonly class ReportsController
{
    public function __construct(
        private WebViewRenderer $viewRenderer,
        private DbTrainingReportReader $reader,
        private PerformanceBands $bands,
        private AppTimeZone $timeZone,
        private ClockInterface $clock,
        private CurrentRoute $currentRoute,
        private CsvExport $csv,
        private ReportVisibility $visibility,
    ) {}

    public function overview(ServerRequestInterface $request): ResponseInterface
    {
        $f = $this->filters($request);
        $previousRange = $f->previousRange($this->timeZone, $this->clock->now());

        return $this->page('overview', $f, 'overview', [
            'summary' => $this->reader->summary($f),
            'previous' => $this->reader->summary($f->withRange($previousRange)),
            'eligible' => $this->reader->eligiblePeople($f),
            'series' => TimeSeries::bucket($this->reader->hourly($f), $f->range, $this->timeZone),
            'best' => $this->reader->ranked($f, $this->bands, true),
            'attention' => $this->reader->ranked($f, $this->bands, false),
            'latest' => $this->reader->attempts($f->sortedBy('started', 'desc', 10))['rows'],
        ]);
    }

    public function trainees(ServerRequestInterface $request): ResponseInterface
    {
        $f = $this->filters($request);

        if ($this->wantsCsv($request)) {
            return $this->csv->respond('ai-training-trainee-performance-' . $f->range->from . '-to-' . $f->range->to, ReportExports::PEOPLE, ReportExports::people(
                $this->reader->people($f, $this->bands, true)['rows'],
                $this->timeZone,
            ));
        }

        $people = $this->reader->people($f, $this->bands);
        if ($people['rows'] === [] && $f->page > 1) {
            $f = $f->withPage(max(1, (int) ceil($people['total'] / $f->perPage)));
            $people = $this->reader->people($f, $this->bands);
        }

        return $this->page('trainees', $f, 'trainees', ['people' => $people]);
    }

    public function trainee(ServerRequestInterface $request): ResponseInterface
    {
        $key = PersonKey::of((string) $this->currentRoute->getArgument('group'), (int) $this->currentRoute->getArgument('id'));
        $person = $key === null ? null : $this->reader->person($key);

        // Outside the reports' scope while the scope filters are hidden: administrators' and operation users' own attempts.
        if ($key === null || $person === null || (!$this->visibility->scopeFilters && $key->group !== PersonKey::PERSON)) {
            return $this->missing('That person has no AI Order Training record.');
        }

        $f = $this->filters($request)->forPerson($key);

        if ($this->wantsCsv($request)) {
            return $this->csv->respond('ai-training-history-' . $key->group . '-' . $key->id . '-' . $f->range->from . '-to-' . $f->range->to, ReportExports::ATTEMPTS, ReportExports::attempts(
                $this->chunks($f),
                $this->timeZone,
            ));
        }

        $rows = $this->reader->people($f, $this->bands, true, false)['rows'];

        return $this->page('trainee', $f, 'trainees', [
            'person' => $person,
            'row' => $rows[0] ?? null,
            'summary' => $this->reader->summary($f),
            'scores' => array_reverse($this->reader->scores($f, 60)),
            'stores' => $this->reader->stores($f->sortedBy('attempts', 'desc', 100), true)['rows'],
            'history' => $this->reader->attempts($f),
        ]);
    }

    public function stores(ServerRequestInterface $request): ResponseInterface
    {
        $f = $this->filters($request);

        if ($this->wantsCsv($request)) {
            return $this->csv->respond('ai-training-store-performance-' . $f->range->from . '-to-' . $f->range->to, ReportExports::STORES, ReportExports::stores(
                $this->reader->stores($f, true)['rows'],
                $this->timeZone,
            ));
        }

        return $this->page('stores', $f, 'stores', ['stores' => $this->reader->stores($f)]);
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $id = (int) $this->currentRoute->getArgument('store');
        $f = $this->filters($request)->forStore($id);
        $name = $this->reader->storeName($id);
        $summary = $this->reader->summary($f);

        if ($name === null && $summary['attempts'] === 0) {
            return $this->missing('That store has no AI Order Training record.');
        }

        return $this->page('store', $f, 'stores', [
            'store' => $id,
            'storeName' => $name ?? 'Store ' . $id,
            'summary' => $summary,
            // The most recently active trainees here (the history below is the one that pages).
            'people' => $this->reader->people($f->sortedBy('last', 'desc', 25), $this->bands, false, false),
            'history' => $this->reader->attempts($f),
        ]);
    }

    public function attempts(ServerRequestInterface $request): ResponseInterface
    {
        $f = $this->filters($request);

        if ($this->wantsCsv($request)) {
            return $this->csv->respond('ai-training-attempts-' . $f->range->from . '-to-' . $f->range->to, ReportExports::ATTEMPTS, ReportExports::attempts(
                $this->chunks($f),
                $this->timeZone,
            ));
        }

        $attempts = $this->reader->attempts($f);
        if ($attempts['rows'] === [] && $f->page > 1) {
            $f = $f->withPage(max(1, (int) ceil($attempts['total'] / $f->perPage)));
            $attempts = $this->reader->attempts($f);
        }

        return $this->page('attempts', $f, 'attempts', ['attempts' => $attempts, 'personName' => $this->personName($f)]);
    }

    /** Hidden for now ({@see ReportVisibility}): 404 until offered again. */
    public function mistakes(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->visibility->mistakeAnalysis) {
            return $this->missing('This report is not available.');
        }

        $f = $this->filters($request);
        $mistakes = $this->reader->mistakes($f);

        if ($this->wantsCsv($request)) {
            return $this->csv->respond('ai-training-mistake-analysis-' . $f->range->from . '-to-' . $f->range->to, ReportExports::MISTAKES, ReportExports::mistakes($mistakes));
        }

        return $this->page('mistakes', $f, 'mistakes', ['mistakes' => $mistakes]);
    }

    /** Hidden for now ({@see ReportVisibility}): 404 until offered again. */
    public function providers(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->visibility->providerPerformance) {
            return $this->missing('This report is not available.');
        }

        $f = $this->filters($request);
        /** @var 'provider'|'model'|'prompt' $group */
        $group = $f->group === 'model' || $f->group === 'prompt' ? $f->group : 'provider';
        $rows = $this->reader->providers($f, $group);

        if ($this->wantsCsv($request)) {
            return $this->csv->respond('ai-training-provider-performance-' . $f->range->from . '-to-' . $f->range->to, ReportExports::PROVIDERS, ReportExports::providers($rows));
        }

        return $this->page('providers', $f, 'providers', ['rows' => $rows]);
    }

    // ------------------------------------------------------------------ internals

    /**
     * The request's filters. While a filter is hidden its default applies whatever the link says: the default scope
     * (agents and trainees, no Login as User attempts, every source) and no order-difference category.
     */
    private function filters(ServerRequestInterface $request): ReportFilters
    {
        $filters = ReportFilters::fromRequest($request->getQueryParams(), $this->timeZone, $this->clock->now());

        if (!$this->visibility->scopeFilters) {
            $filters = $filters->withDefaultScope();
        }

        return $this->visibility->mistakeAnalysis ? $filters : $filters->withoutMistake();
    }

    private function wantsCsv(ServerRequestInterface $request): bool
    {
        return ($request->getQueryParams()['export'] ?? null) === 'csv';
    }

    /**
     * The filtered attempts in keyset chunks, for an export.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function chunks(ReportFilters $f): Generator
    {
        $before = null;
        do {
            $chunk = $this->reader->attemptChunk($f, $before, 500);
            foreach ($chunk as $row) {
                yield $row;
                $id = $row['id'] ?? null;
                $before = is_int($id) ? $id : $before;
            }
        } while (count($chunk) === 500);
    }

    private function personName(ReportFilters $f): ?string
    {
        if ($f->person === null) {
            return null;
        }

        return $this->reader->names([$f->person])[$f->person->toString()]['name'] ?? $f->person->toString();
    }

    /** @param array<string, mixed> $params */
    private function page(string $view, ReportFilters $f, string $tab, array $params): ResponseInterface
    {
        $now = $this->clock->now();
        $presets = [];
        foreach (ReportDatePreset::cases() as $preset) {
            [$from, $to] = $preset->range($this->timeZone, $now);
            $presets[] = ['label' => $preset->label(), 'from' => $from, 'to' => $to, 'active' => $preset->matches($f->range, $this->timeZone, $now)];
        }

        return $this->viewRenderer
            ->withLayout('@src/Web/Shared/Layout/Admin/layout.php')
            ->render(__DIR__ . '/' . $view, $params + [
                'filters' => $f,
                'tab' => $tab,
                'routeName' => (string) $this->currentRoute->getName(),
                'routeArgs' => $this->currentRoute->getArguments(),
                'presets' => $presets,
                'storeOptions' => $this->reader->storeOptions(),
                'timeZone' => $this->timeZone,
                'bands' => $this->bands,
                'visibility' => $this->visibility,
            ]);
    }

    private function missing(string $message): ResponseInterface
    {
        return $this->viewRenderer
            ->withLayout('@src/Web/Shared/Layout/Admin/layout.php')
            ->render(__DIR__ . '/missing', ['message' => $message])
            ->withStatus(404);
    }
}
