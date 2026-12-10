<?php

declare(strict_types=1);

namespace App\Tests\Unit\TrainingReports;

use App\Shared\Application\Time\AppTimeZone;
use App\TrainingReports\Domain\MistakeCategory;
use App\TrainingReports\Domain\PerformanceBand;
use App\TrainingReports\Domain\PerformanceBands;
use App\TrainingReports\Domain\PersonKey;
use App\TrainingReports\Domain\ReportDatePreset;
use App\TrainingReports\Domain\ReportFilters;
use App\TrainingReports\Web\CsvExport;
use App\TrainingReports\Web\ReportFormat;
use App\TrainingReports\Web\ReportViews;
use App\TrainingReports\Web\ReportVisibility;
use App\TrainingReports\Web\SvgChart;
use Codeception\Test\Unit;
use DateTimeImmutable;
use DateTimeZone;

/**
 * AI Training Reports: the proposed bands, the filters, the categories, and how figures, charts and exports print.
 */
final class TrainingReportsDomainTest extends Unit
{
    // ------------------------------------------------------------------ bands

    public function testTheApprovedBandsNeedFiveCompletedAttempts(): void
    {
        $bands = new PerformanceBands();

        self::assertSame([95.0, 85.0, 70.0, 5], [$bands->excellent, $bands->good, $bands->needsImprovement, $bands->minCompleted]);
        self::assertSame(PerformanceBand::InsufficientData, $bands->classify(100.0, 4), 'four perfect attempts are not yet enough');
        self::assertSame(PerformanceBand::Excellent, $bands->classify(95.0, 5));
        self::assertSame(5, PerformanceBands::fromConfig(PerformanceBands::DEFAULT_BANDS, PerformanceBands::DEFAULT_MIN_COMPLETED)->minCompleted);
        self::assertStringContainsString('5 or more completed attempts', $bands->describe());
        self::assertSame('Not enough attempts yet', PerformanceBand::InsufficientData->label());
    }

    public function testBandsNeedEnoughCompletedAttemptsAndKeepNoDataApart(): void
    {
        $bands = new PerformanceBands(minCompleted: 3);

        self::assertSame(PerformanceBand::NoTraining, $bands->classify(null, 0));
        self::assertSame(PerformanceBand::InsufficientData, $bands->classify(100.0, 1), 'one perfect attempt ranks nobody');
        self::assertSame(PerformanceBand::InsufficientData, $bands->classify(10.0, 2), 'nor does a poor one');
        self::assertSame(PerformanceBand::Excellent, $bands->classify(95.0, 3));
        self::assertSame(PerformanceBand::Good, $bands->classify(94.99, 3));
        self::assertSame(PerformanceBand::Good, $bands->classify(85.0, 3));
        self::assertSame(PerformanceBand::NeedsImprovement, $bands->classify(84.9, 3));
        self::assertSame(PerformanceBand::NeedsImprovement, $bands->classify(70.0, 3));
        self::assertSame(PerformanceBand::RequiresTraining, $bands->classify(69.9, 3));
        self::assertSame(PerformanceBand::RequiresTraining, $bands->classify(0.0, 5), 'a real zero is scored');
        self::assertFalse(PerformanceBand::InsufficientData->isScored());
    }

    public function testBandsComeFromConfigurationOrFallBackToTheDefaults(): void
    {
        $custom = PerformanceBands::fromConfig('90, 80, 60', 5);
        self::assertSame([90.0, 80.0, 60.0, 5], [$custom->excellent, $custom->good, $custom->needsImprovement, $custom->minCompleted]);

        foreach (['', 'abc', '95,85', '80,85,70', '101,85,70', '95,85,0'] as $bad) {
            $fallback = PerformanceBands::fromConfig($bad, 0);
            self::assertSame([95.0, 85.0, 70.0, 1], [$fallback->excellent, $fallback->good, $fallback->needsImprovement, $fallback->minCompleted], $bad);
        }
        self::assertStringContainsString('Excellent 95%+', (new PerformanceBands())->describe());
    }

    // ------------------------------------------------------------------ filters

    public function testFiltersReadOnlyUsableValues(): void
    {
        $f = ReportFilters::fromRequest([
            'from' => '2031-11-01', 'to' => '2031-11-30', 'role' => 'admin', 'q' => '  Alice  ', 'store' => '12', 'order' => 'x1',
            'type' => 'delivery', 'source' => 'case', 'provider' => 'gemini', 'model' => 'gemini-4-live', 'prompt' => '<script>',
            'status' => 'cancelled', 'attempt' => 'repeat', 'score_min' => '90', 'score_max' => '10', 'as_user' => 'only',
            'mistake' => 'payment', 'band' => 'good', 'inactive' => '1', 'sort' => 'avg', 'dir' => 'asc', 'page' => '3',
            'per_page' => '7', 'group' => 'prompt', 'person' => 'person:42', 'columns' => 'all',
        ], $this->zone(), $this->now());

        self::assertSame(['2031-11-01', '2031-11-30'], [$f->range->from, $f->range->to]);
        self::assertSame('admin', $f->role);
        self::assertSame('Alice', $f->search);
        self::assertSame(12, $f->store);
        self::assertNull($f->order, 'not a number');
        self::assertSame(['delivery', 'case', 'gemini', 'gemini-4-live'], [$f->orderType, $f->source, $f->provider, $f->model]);
        self::assertNull($f->prompt, 'not a stored version shape');
        self::assertSame([10, 90], [$f->scoreMin, $f->scoreMax], 'a reversed range is swapped');
        self::assertSame(MistakeCategory::Payment, $f->mistake);
        self::assertSame(PerformanceBand::Good, $f->band);
        self::assertSame(25, $f->perPage, 'only the offered page sizes');
        self::assertSame(['avg', 'asc', 3, 'prompt'], [$f->sort, $f->dir, $f->page, $f->group]);
        self::assertSame('person:42', $f->person?->toString());
        self::assertTrue($f->withInactive);
        self::assertTrue($f->allColumns);
    }

    public function testUnknownValuesAreIgnoredAndTheDefaultIsTheLastThirtyDays(): void
    {
        $f = ReportFilters::fromRequest(['role' => 'boss', 'status' => 'x', 'score_min' => '150', 'sort' => 'DROP TABLE', 'from' => 'yesterday'], $this->zone(), $this->now());

        self::assertSame('', $f->role, 'agents and trainees');
        self::assertNull($f->status);
        self::assertNull($f->scoreMin);
        self::assertSame('', $f->sort);
        self::assertTrue($f->range->wasAdjusted);
        self::assertSame(30, $f->range->days());
    }

    public function testLoginAsUserAttemptsAreLeftOutUnlessChosen(): void
    {
        self::assertNull(ReportFilters::fromRequest([], $this->zone(), $this->now())->asUser, 'default: left out');
        self::assertNull(ReportFilters::fromRequest(['as_user' => 'exclude'], $this->zone(), $this->now())->asUser, 'not a choice any more');
        self::assertSame('include', ReportFilters::fromRequest(['as_user' => 'include'], $this->zone(), $this->now())->asUser);
        self::assertSame('only', ReportFilters::fromRequest(['as_user' => 'only'], $this->zone(), $this->now())->asUser);
        self::assertSame('', ReportFilters::fromRequest([], $this->zone(), $this->now())->role, 'administrators left out by default');
    }

    public function testTheDefaultScopeOverridesStaleParameters(): void
    {
        $stale = ReportFilters::fromRequest(['role' => 'all', 'as_user' => 'include', 'source' => 'case', 'person' => 'admin:5', 'store' => '7', 'provider' => 'gemini'], $this->zone(), $this->now());
        $scoped = $stale->withDefaultScope();

        self::assertSame(['', null, null, null], [$scoped->role, $scoped->asUser, $scoped->source, $scoped->person]);
        self::assertSame([7, 'gemini'], [$scoped->store, $scoped->provider], 'the other filters stay');
        self::assertFalse(
            ReportFilters::fromRequest(['role' => 'all', 'as_user' => 'only', 'source' => 'case'], $this->zone(), $this->now())->withDefaultScope()->hasAdvanced(),
            'hidden filters never open More filters',
        );

        $own = ReportFilters::fromRequest(['person' => 'person:5'], $this->zone(), $this->now())->withDefaultScope();
        self::assertSame('person:5', $own->person?->toString(), 'an agent or trainee stays');
        self::assertFalse((new ReportVisibility())->scopeFilters, 'hidden by default');
    }

    public function testTheOrderDifferenceFilterCanBeDropped(): void
    {
        $f = ReportFilters::fromRequest(['mistake' => 'payment', 'store' => '7'], $this->zone(), $this->now());

        self::assertSame(MistakeCategory::Payment, $f->mistake);
        self::assertNull($f->withoutMistake()->mistake);
        self::assertSame(7, $f->withoutMistake()->store, 'the other filters stay');
    }

    public function testTheHiddenReportsAreOffTheTabsUntilOfferedAgain(): void
    {
        self::assertSame(['overview', 'trainees', 'stores', 'attempts'], array_keys((new ReportVisibility())->tabs()));
        self::assertSame(
            ['overview', 'trainees', 'stores', 'attempts', 'mistakes', 'providers'],
            array_keys((new ReportVisibility(mistakeAnalysis: true, providerPerformance: true))->tabs()),
        );
    }

    public function testAChangeIsStatedNeutrally(): void
    {
        self::assertStringContainsString('↑ 2', ReportViews::change(5, 3));
        self::assertStringContainsString('↓ 10 pts', ReportViews::change(50.0, 60.0, ' pts'));
        self::assertStringNotContainsString('trp-delta--down', ReportViews::change(50.0, 60.0));
        self::assertSame('Same as the previous period', ReportViews::change(4, 4));
        self::assertSame('', ReportViews::change(null, 4));
    }

    public function testFilterLinksKeepThePeriodAndOnlyNonDefaults(): void
    {
        $f = ReportFilters::fromRequest(['from' => '2031-11-01', 'to' => '2031-11-30', 'provider' => 'openai', 'page' => '2'], $this->zone(), $this->now());

        self::assertSame(['from' => '2031-11-01', 'to' => '2031-11-30', 'provider' => 'openai', 'page' => '2'], $f->toQuery());
        self::assertSame(['from' => '2031-11-01', 'to' => '2031-11-30', 'provider' => 'openai', 'sort' => 'avg', 'dir' => 'desc'], $f->toQuery(['page' => null, 'sort' => 'avg', 'dir' => 'desc']));
        self::assertSame('2031-10-01', $f->toQuery(['from' => '2031-10-01'])['from']);
    }

    public function testThePreviousPeriodHasTheSameLength(): void
    {
        $f = ReportFilters::fromRequest(['from' => '2031-11-10', 'to' => '2031-11-16'], $this->zone(), $this->now());
        $previous = $f->previousRange($this->zone(), $this->now());

        self::assertSame(['2031-11-03', '2031-11-09'], [$previous->from, $previous->to]);
    }

    public function testPresetsIncludeYesterday(): void
    {
        $now = new DateTimeImmutable('2031-11-15 03:00:00', new DateTimeZone('UTC')); // still Nov 14 in New York
        self::assertSame(['2031-11-13', '2031-11-13'], ReportDatePreset::Yesterday->range($this->zone(), $now));
        self::assertSame(['2031-11-14', '2031-11-14'], ReportDatePreset::Today->range($this->zone(), $now));
        self::assertSame(['2031-10-01', '2031-10-31'], ReportDatePreset::LastMonth->range($this->zone(), $now));
    }

    public function testPeopleAreOnePersonAcrossTheAgentAndTraineeRoles(): void
    {
        self::assertSame('person:5', PersonKey::forActor('AGENT', 5)?->toString());
        self::assertSame('person:5', PersonKey::forActor('TRAINEE', 5)?->toString());
        self::assertSame('admin:5', PersonKey::forActor('ADMIN', 5)?->toString());
        self::assertSame('operation:5', PersonKey::forActor('OPERATION', 5)?->toString());
        self::assertSame(['AGENT', 'TRAINEE'], PersonKey::of('person', 5)?->actorTypes());
        self::assertNull(PersonKey::parse('person:abc'));
        self::assertNull(PersonKey::parse('root:1'));
        self::assertNull(PersonKey::of('person', 0));
    }

    // ------------------------------------------------------------------ categories

    public function testCategoriesFollowTheStoredSeriousMistakeWording(): void
    {
        self::assertSame('Wrong order type%', MistakeCategory::OrderType->seriousPattern());
        self::assertSame('Wrong payment method%', MistakeCategory::Payment->seriousPattern());
        self::assertSame('Wrong or missing delivery address%', MistakeCategory::Address->seriousPattern());
        self::assertNull(MistakeCategory::MissingProducts->seriousPattern(), 'counted per product line from the item section');
        self::assertTrue(MistakeCategory::MissingProducts->isSerious());
        self::assertFalse(MistakeCategory::ProductDetails->isSerious());
        self::assertFalse(MistakeCategory::Customer->isSerious());

        foreach (MistakeCategory::cases() as $category) {
            self::assertStringStartsWith("(a.status = 'COMPLETED' AND ", $category->condition());
            self::assertStringNotContainsString('EXISTS', $category->condition(), 'MySQL 8 evaluates EXISTS over JSON_TABLE as false');
        }
    }

    // ------------------------------------------------------------------ printing

    public function testMissingValuesPrintNotApplicableNeverZero(): void
    {
        self::assertSame('N/A', ReportFormat::score(null));
        self::assertSame('0%', ReportFormat::score(0.0));
        self::assertSame('85.5%', ReportFormat::score(85.5));
        self::assertSame('N/A', ReportFormat::rate(3, 0), 'nothing to divide by');
        self::assertSame('50%', ReportFormat::rate(1, 2));
        self::assertSame('N/A', ReportFormat::duration(null));
        self::assertSame('00:00:00', ReportFormat::duration(0));
        self::assertSame('00:02:05', ReportFormat::duration(125.0));
        self::assertSame('01:01:01', ReportFormat::duration(3661));
        self::assertSame('02:05:00', ReportFormat::duration(7500));
        self::assertSame('120:00:00', ReportFormat::duration(432000), 'hours past 99 keep every digit');
        self::assertSame('00:03:03', ReportFormat::duration(1647 / 9), 'an average is rounded to the nearest second');
        // Exact, so the parts add up to the whole (minute rounding showed 3 + 25 = 28 against a total of 27).
        self::assertSame(['00:02:32', '00:24:55', '00:27:27'], [ReportFormat::duration(152), ReportFormat::duration(1495), ReportFormat::duration(1647)]);
        self::assertSame('+30 pts', ReportFormat::delta(30.0, ' pts'));
        self::assertSame('−20 pts', ReportFormat::delta(-20.0, ' pts'));
        self::assertSame('$1,234.57', ReportFormat::money('1234.56700'));
        self::assertSame('—', ReportFormat::money(null));
        self::assertSame('1.25 s', ReportFormat::ms(1250.0));
    }

    public function testCsvCellsCannotRunAsFormulas(): void
    {
        self::assertSame("'=HYPERLINK(\"x\")", CsvExport::cell('=HYPERLINK("x")'));
        self::assertSame("'+1+2", CsvExport::cell('+1+2'));
        self::assertSame("'@SUM(A1)", CsvExport::cell('@SUM(A1)'));
        self::assertSame('-20', CsvExport::cell(-20), 'a negative number stays a number');
        self::assertSame('-20.5', CsvExport::cell('-20.5'));
        self::assertSame('', CsvExport::cell(null));
        self::assertSame('Alice', CsvExport::cell('Alice'));
    }

    public function testAnExportIsADownloadNeverCachedNeverSniffed(): void
    {
        $factory = new \GuzzleHttp\Psr7\HttpFactory();
        $response = (new CsvExport($factory, $factory))->respond('ai-training-attempts-2031-11-01-to-2031-11-30', ['A', 'B'], [['=1+1', 2], [null, 'x']]);

        self::assertSame('text/csv; charset=UTF-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('attachment; filename="ai-training-attempts-2031-11-01-to-2031-11-30.csv"', $response->getHeaderLine('Content-Disposition'));
        self::assertSame('no-store, private', $response->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame("\xEF\xBB\xBFA,B\n'=1+1,2\n,x\n", (string) $response->getBody());
    }

    public function testChartsEscapeTextAndRenderNothingWithoutData(): void
    {
        self::assertSame('', SvgChart::columns([], 'x'));
        self::assertSame('', SvgChart::line([['label' => 'a', 'title' => 'a', 'value' => null]], 'x'), 'no value at all: nothing to draw');
        self::assertSame('', SvgChart::bars([], 'x'));

        $svg = SvgChart::bars([['label' => '<b>Store</b>', 'value' => 3.0, 'display' => '3 attempts', 'href' => '/x?a=1&b=2']], 'Store "list"');
        self::assertStringContainsString('&lt;b&gt;Store&lt;/b&gt;', $svg);
        self::assertStringNotContainsString('<b>', $svg);
        self::assertStringContainsString('href="/x?a=1&amp;b=2"', $svg);
        self::assertStringContainsString('aria-label="Store &quot;list&quot;"', $svg);
        self::assertStringNotContainsString('style=', $svg, 'colours come from the stylesheet (CSP)');

        $line = SvgChart::line([
            ['label' => 'a', 'title' => 'A', 'value' => 50.0],
            ['label' => 'b', 'title' => 'B', 'value' => null],
            ['label' => 'c', 'title' => 'C', 'value' => 70.0],
        ], 'Average');
        self::assertSame(2, substr_count($line, '<circle'), 'a gap is not drawn as zero');
        self::assertStringNotContainsString('<polyline', $line, 'two single points, no line through the gap');
    }

    private function zone(): AppTimeZone
    {
        return new AppTimeZone('America/New_York');
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2031-12-15 12:00:00', new DateTimeZone('UTC'));
    }
}
