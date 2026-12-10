<?php

declare(strict_types=1);

namespace App\Tests\Integration\TrainingReports;

use App\Shared\Application\Time\AppTimeZone;
use App\Tests\Support\IntegrationDb;
use App\Tests\Support\TrainingReportsFixture as F;
use App\TrainingReports\Domain\MistakeCategory;
use App\TrainingReports\Domain\PerformanceBand;
use App\TrainingReports\Domain\PerformanceBands;
use App\TrainingReports\Domain\PersonKey;
use App\TrainingReports\Domain\ReportFilters;
use App\TrainingReports\Domain\TimeSeries;
use App\TrainingReports\Infrastructure\DbTrainingReportReader;
use Codeception\Test\Unit;
use DateTimeImmutable;
use Yiisoft\Db\Connection\ConnectionInterface;

use function array_column;
use function array_map;
use function str_ends_with;

/**
 * AI Training Reports against a fully known history ({@see F}): every figure is checked against a value worked out
 * by hand from the fixture table, not against the code's own output. Also: nothing is written by a report.
 */
final class TrainingReportReaderTest extends Unit
{
    private ConnectionInterface $connection;
    private DbTrainingReportReader $reader;
    private F $fixture;
    private AppTimeZone $zone;
    private PerformanceBands $bands;

    protected function _before(): void
    {
        $this->connection = IntegrationDb::connectOrSkip();

        if (!str_ends_with((string) $this->connection->createCommand('SELECT DATABASE()')->queryScalar(), '_test')) {
            self::markTestSkipped('Writes rows; run with DB_NAME set to a *_test database.');
        }

        $this->reader = new DbTrainingReportReader($this->connection);
        $this->fixture = new F($this->connection);
        $this->fixture->seed();
        $this->zone = new AppTimeZone('America/New_York');
        // The band boundaries are checked with a minimum of 3 so the small fixture reaches every band; the approved
        // default (5) has its own test below.
        $this->bands = new PerformanceBands(minCompleted: 3);
    }

    protected function _after(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    /** The headline figures: drafts, administrators and other periods left out; nothing missing counted as zero. */
    public function testSummaryCountsEachAttemptOnceAndNeverTurnsMissingIntoZero(): void
    {
        $s = $this->reader->summary($this->filters());

        self::assertSame(7, $s['attempts'], 'A1-A4, A6-A8: the draft A5, the administrator A9 and A10/A11 (other periods) are out');
        self::assertSame(5, $s['completed']);
        self::assertSame(1, $s['incomplete']);
        self::assertSame(1, $s['cancelled']);
        self::assertSame(4, $s['orders'], 'S1/101 (three people), S1/102, S2/201, S2/202');
        self::assertSame(3, $s['people'], 'P1 as a trainee and as an agent is ONE person');
        self::assertSame(2, $s['stores']);
        self::assertSame(4, $s['scored'], 'A7 is completed without a score and is not averaged');
        self::assertSame(60.0, $s['avgScore'], '(80 + 100 + 60 + 0) / 4 — the zero score counts, the missing one does not');
        self::assertSame(1, $s['perfect']);
        self::assertSame(4, $s['withResult']);
        self::assertSame(5, $s['serious'], 'A3: 2 entries, A6: 3 entries');
        self::assertSame(2, $s['withSerious']);
        self::assertSame(4, $s['timed'], 'completed trainings with a call time: A1, A2, A3, A7 (A6 has none)');
        self::assertSame(117.5, $s['avgSeconds'], '(120 + 90 + 200 + 60) / 4 — the average covers completed trainings, as Testing Results does');
        self::assertSame(515, $s['totalSeconds'], 'the total covers every call, finished or not: 120 + 90 + 200 + 30 + 60 + 15');
        self::assertSame(8, $s['calls'], 'A2 had two calls');
        self::assertSame(30.0, $s['firstAvg'], 'first attempts: A3 60 and A6 0 — A1 is NOT P1\'s first at 101 (A10, before the period, was)');
        self::assertSame(2, $s['firstScored']);
        self::assertSame(90.0, $s['repeatAvg'], 'repeats: A1 80, A2 100');
        self::assertSame(2, $s['repeats'], 'A1 and A2 — A6 is another person\'s first attempt at the same order');
    }

    public function testThePreviousPeriodIsTheSameLengthJustBefore(): void
    {
        $f = $this->filters();
        $previous = $f->previousRange($this->zone, new DateTimeImmutable('2031-12-15'));

        self::assertSame(['2031-10-02', '2031-10-31'], [$previous->from, $previous->to]);
        $s = $this->reader->summary($f->withRange($previous));
        self::assertSame(1, $s['attempts'], 'A10');
        self::assertSame(70.0, $s['avgScore']);
    }

    /** @dataProvider filterCases */
    public function testEveryFilterNarrowsTheAttempts(array $params, int $expected): void
    {
        self::assertSame($expected, $this->reader->attempts($this->filters($params))['total'], json_encode($params));
        self::assertSame($expected, $this->reader->summary($this->filters($params))['attempts'], 'summary agrees: ' . json_encode($params));
    }

    /** @return iterable<string, array{0: array<string, string>, 1: int}> */
    public static function filterCases(): iterable
    {
        yield 'everyone' => [['role' => 'all'], 8];
        yield 'administrators' => [['role' => 'admin'], 1];
        yield 'agents (the role at the attempt)' => [['role' => 'agent'], 2];
        yield 'store' => [['store' => (string) F::S2], 3];
        yield 'order number: everyone who practised it' => [['order' => '101'], 3];
        yield 'order type' => [['type' => 'delivery'], 1];
        yield 'completed' => [['status' => 'completed'], 5];
        yield 'incomplete' => [['status' => 'incomplete'], 1];
        yield 'cancelled' => [['status' => 'cancelled'], 1];
        yield 'first attempts (sequence not reset by the period)' => [['attempt' => 'first'], 5];
        yield 'repeat attempts' => [['attempt' => 'repeat'], 2];
        yield 'score from' => [['score_min' => '50'], 3];
        yield 'score to' => [['score_max' => '70'], 2];
        yield 'name search' => [['q' => 'Alice'], 4];
        yield 'username search' => [['q' => 'trf_bob'], 2];
        yield 'prompt version (any call)' => [['prompt' => 'gemini-customer-test.1'], 1];
        yield 'prompt version not recorded' => [['prompt' => 'none'], 5];
        yield 'model' => [['model' => 'gemini-4-live'], 3];
        yield 'provider' => [['provider' => 'gemini'], 3];
        yield 'login as user: left out by default' => [[], 7];
        yield 'login as user: included on request' => [['as_user' => 'include'], 8];
        yield 'login as user: only those' => [['as_user' => 'only'], 1];
        yield 'an unknown value keeps the default' => [['as_user' => 'exclude'], 7];
        yield 'combined: completed OpenAI at S1' => [['status' => 'completed', 'provider' => 'openai', 'store' => (string) F::S1], 2];
    }

    /** @dataProvider mistakeCases */
    public function testAMistakeCategoryFiltersItsAttempts(string $category, int $expected): void
    {
        self::assertSame($expected, $this->reader->attempts($this->filters(['mistake' => $category]))['total']);
    }

    /** @return iterable<string, array{0: string, 1: int}> */
    public static function mistakeCases(): iterable
    {
        yield 'missing products' => ['missing_products', 2];
        yield 'added products' => ['extra_products', 1];
        yield 'product details' => ['product_details', 1];
        yield 'order type' => ['order_type', 1];
        yield 'payment' => ['payment', 1];
        yield 'address' => ['address', 0];
        yield 'customer' => ['customer', 1];
    }

    public function testThePersonFilterIgnoresTheRoleFilter(): void
    {
        self::assertSame(4, $this->reader->attempts($this->filters(['person' => 'person:' . F::P1]))['total']);
        self::assertSame(1, $this->reader->attempts($this->filters(['person' => 'admin:' . F::ADMIN_ACTOR]))['total']);
    }

    public function testPeopleRowsAreExact(): void
    {
        $page = $this->reader->people($this->filters(), $this->bands);
        self::assertSame(3, $page['total']);
        $rows = $page['rows'];
        self::assertSame(['TRF Carol', 'TRF Bob', 'TRF Alice'], array_column($rows, 'name'), 'latest training first by default');

        $p1 = $rows[2];
        self::assertSame(4, $p1['attempts']);
        self::assertSame(3, $p1['completed']);
        self::assertSame(1, $p1['incomplete']);
        self::assertSame(3, $p1['orders']);
        self::assertSame(2, $p1['repeats']);
        self::assertSame(80.0, $p1['avgScore']);
        self::assertSame(100.0, $p1['best']);
        self::assertSame(60.0, $p1['worst']);
        self::assertSame(80.0, $p1['firstScore'], 'earliest completed in the period: A1');
        self::assertSame(60.0, $p1['latestScore'], 'latest completed: A3');
        self::assertSame(-20.0, $p1['improvement']);
        self::assertSame(60.0, $p1['firstAvg']);
        self::assertSame(1, $p1['perfect']);
        self::assertSame(2, $p1['serious']);
        self::assertSame(136.7, $p1['avgSeconds'], '(120 + 90 + 200) / 3 — the unfinished A4 (30 s) is not averaged');
        self::assertSame(440, $p1['totalSeconds'], 'but it is part of the total');
        self::assertSame(2, $p1['stores']);
        self::assertSame('Trainee', $p1['role']);
        self::assertSame(PerformanceBand::NeedsImprovement, $p1['band']);

        $p2 = $rows[1];
        self::assertSame(0.0, $p2['avgScore'], 'a real zero');
        self::assertNull($p2['improvement'], 'one completed score: no change to show');
        self::assertSame(3, $p2['serious']);
        self::assertSame(60.0, $p2['avgSeconds'], 'A6 has no call time and is left out, not counted as 0');
        self::assertSame(PerformanceBand::InsufficientData, $p2['band']);

        $p3 = $rows[0];
        self::assertNull($p3['avgScore']);
        self::assertSame(PerformanceBand::NoTraining, $p3['band']);
        self::assertSame('Inactive', $p3['status']);
    }

    public function testPeopleSortPageAndBand(): void
    {
        $byAvg = $this->reader->people($this->filters(['sort' => 'avg', 'dir' => 'desc']), $this->bands)['rows'];
        self::assertSame(['TRF Alice', 'TRF Bob', 'TRF Carol'], array_column($byAvg, 'name'), 'no score sorts last, not as the lowest');

        $page2 = $this->reader->people($this->filters(['sort' => 'name', 'dir' => 'asc', 'per_page' => '25', 'page' => '1']), $this->bands)['rows'];
        self::assertSame(['TRF Alice', 'TRF Bob', 'TRF Carol'], array_column($page2, 'name'));

        foreach (['needs_improvement' => ['TRF Alice'], 'insufficient' => ['TRF Bob'], 'no_training' => ['TRF Carol'], 'excellent' => []] as $band => $names) {
            self::assertSame($names, array_column($this->reader->people($this->filters(['band' => $band]), $this->bands)['rows'], 'name'), $band);
        }
    }

    public function testPeopleWithNoTrainingAreListedOnRequestWithEmptyFigures(): void
    {
        $page = $this->reader->people($this->filters(['inactive' => '1', 'q' => 'Dora']), $this->bands);

        self::assertSame(1, $page['total']);
        self::assertSame('TRF Dora', $page['rows'][0]['name']);
        self::assertSame(0, $page['rows'][0]['attempts']);
        self::assertNull($page['rows'][0]['avgScore'], 'N/A, never 0 %');
        self::assertSame(PerformanceBand::NoTraining, $page['rows'][0]['band']);
    }

    public function testRegisteredTraineesAreTheActiveAgentsAndTrainees(): void
    {
        $with = $this->reader->eligiblePeople($this->filters());
        $this->fixture->cleanup();
        $without = $this->reader->eligiblePeople($this->filters());

        self::assertSame(3, (int) $with - (int) $without, 'P1, P2 and P4 — P3 is inactive');
        self::assertNull($this->reader->eligiblePeople($this->filters(['role' => 'admin'])));
    }

    /** The approved default: a band and a place on the short lists need 5 completed, scored attempts. */
    public function testTheApprovedMinimumIsFiveCompletedAttempts(): void
    {
        $default = new PerformanceBands();
        self::assertSame(5, $default->minCompleted);

        $rows = $this->reader->people($this->filters(), $default)['rows'];
        self::assertSame(PerformanceBand::InsufficientData, $rows[2]['band'], 'P1 has 3 completed attempts');
        self::assertSame([], $this->reader->ranked($this->filters(), $default, true));
        self::assertSame([], $this->reader->ranked($this->filters(), $default, false));
        self::assertSame([], $this->reader->people($this->filters(['band' => 'needs_improvement']), $default)['rows']);
    }

    /** A Login as User attempt is not the trainee's own work: out of every figure unless asked for. */
    public function testLoginAsUserAttemptsAreLeftOutUnlessIncluded(): void
    {
        $default = $this->reader->people($this->filters(['q' => 'trf_bob']), $this->bands)['rows'][0];
        self::assertSame([2, 1, 0.0], [$default['attempts'], $default['scored'], $default['avgScore']]);

        $included = $this->reader->people($this->filters(['q' => 'trf_bob', 'as_user' => 'include']), $this->bands)['rows'][0];
        self::assertSame([3, 2, 50.0], [$included['attempts'], $included['scored'], $included['avgScore']], 'A12 (100) counts only when included');

        self::assertSame(1, $this->reader->summary($this->filters(['as_user' => 'only']))['attempts']);
        self::assertSame(4, $this->reader->stores($this->filters())['rows'][0]['attempts'], 'S1 without A12');
        self::assertSame(5, $this->reader->stores($this->filters(['as_user' => 'include']))['rows'][0]['attempts']);
    }

    public function testTheRankedListsNeedEnoughCompletedAttempts(): void
    {
        self::assertSame(['TRF Alice'], array_column($this->reader->ranked($this->filters(), $this->bands, true), 'name'), 'P2 has one completed score');
        self::assertSame(['TRF Alice'], array_column($this->reader->ranked($this->filters(), $this->bands, false), 'name'), '80 % is below Good');
        self::assertSame([], $this->reader->ranked($this->filters(), new PerformanceBands(minCompleted: 4), true));
    }

    public function testStoreRowsAreExact(): void
    {
        $rows = $this->reader->stores($this->filters())['rows'];
        self::assertSame([F::S1, F::S2], array_column($rows, 'store'), 'most attempts first');
        [$s1, $s2] = $rows;

        self::assertSame([4, 2, 2, 4, 3, 60.0, 100.0, 0.0, 90.0, 270, 1, 3], [$s1['attempts'], $s1['people'], $s1['orders'], $s1['completed'], $s1['scored'], $s1['avgScore'], $s1['best'], $s1['worst'], $s1['avgSeconds'], $s1['totalSeconds'], $s1['perfect'], $s1['serious']]);
        self::assertSame([3, 2, 2, 1, 1, 1, 60.0, 200.0, 245, 2], [$s2['attempts'], $s2['people'], $s2['orders'], $s2['completed'], $s2['incomplete'], $s2['cancelled'], $s2['avgScore'], $s2['avgSeconds'], $s2['totalSeconds'], $s2['serious']]);
        self::assertSame('TRF Store One', $s1['name']);
    }

    /**
     * The totals add up exactly: a store's total call time is the sum of its trainees' totals, in seconds, and so is the
     * period's — so the exact HH:MM:SS displays add up too (minutes rounded per row would not: 2:32 + 24:55 = 27:27, yet
     * "3 min" + "25 min" ≠ "27 min").
     */
    public function testTotalCallTimesAddUpExactly(): void
    {
        foreach ([[], ['store' => (string) F::S1], ['store' => (string) F::S2], ['as_user' => 'include']] as $params) {
            $f = $this->filters($params);
            $people = array_sum(array_column($this->reader->people($f, $this->bands, true)['rows'], 'totalSeconds'));
            $stores = array_sum(array_column($this->reader->stores($f, true)['rows'], 'totalSeconds'));

            self::assertSame($this->reader->summary($f)['totalSeconds'], $people, 'people: ' . json_encode($params));
            self::assertSame($this->reader->summary($f)['totalSeconds'], $stores, 'stores: ' . json_encode($params));
        }

        self::assertSame('00:08:35', \App\TrainingReports\Web\ReportFormat::duration($this->reader->summary($this->filters())['totalSeconds']));
    }

    public function testAttemptRowsCarryTheSequenceAndTheirOrders(): void
    {
        $rows = $this->reader->attempts($this->filters(['sort' => 'started', 'dir' => 'asc']))['rows'];
        $byId = [];
        foreach ($rows as $row) {
            $byId[$row['id']] = $row;
        }
        $ids = $this->fixture->ids;

        self::assertSame(2, $byId[$ids['A1']]['attemptNo'], 'A10, before the period, was #1');
        self::assertSame(3, $byId[$ids['A2']]['attemptNo'], 'as an agent, still the same person');
        self::assertSame(1, $byId[$ids['A6']]['attemptNo'], 'another person at the same order starts at 1');
        self::assertSame('25.50000', $byId[$ids['A1']]['orderTotal']);
        self::assertSame('openai-customer-test.1', $byId[$ids['A1']]['prompt']);
        self::assertSame('gemini-customer-test.2', $byId[$ids['A2']]['prompt'], 'the latest call\'s prompt');
        self::assertSame(2, $byId[$ids['A2']]['calls']);
        self::assertNull($byId[$ids['A8']]['serious'], 'not completed: no serious-mistake figure');
        $person = $byId[$ids['A2']]['person'];
        self::assertSame('person:' . F::P1, $person instanceof PersonKey ? $person->toString() : null, 'an AGENT attempt belongs to the same person');
        self::assertSame([$ids['A1'], $ids['A2'], $ids['A3'], $ids['A4'], $ids['A6'], $ids['A7'], $ids['A8']], array_column($rows, 'id'));

        $paged = $this->reader->attempts($this->filters(['per_page' => '25', 'page' => '1', 'sort' => 'score', 'dir' => 'desc']))['rows'];
        self::assertSame([100.0, 80.0, 60.0, 0.0], array_slice(array_column($paged, 'score'), 0, 4), 'missing scores last');
    }

    public function testExportChunksReturnEveryRowOnce(): void
    {
        $f = $this->filters();
        $seen = [];
        $before = null;
        do {
            $chunk = $this->reader->attemptChunk($f, $before, 3);
            foreach ($chunk as $row) {
                $seen[] = $row['id'];
                $before = $row['id'];
            }
        } while (count($chunk) === 3);

        self::assertSame(7, count($seen));
        self::assertSame(7, count(array_unique($seen)));
    }

    public function testMistakeAnalysisIsExactAndNeverDoubleCounts(): void
    {
        $m = $this->reader->mistakes($this->filters());
        self::assertSame(4, $m['attempts'], 'completed attempts with a stored result');
        $by = [];
        foreach ($m['categories'] as $c) {
            $by[$c['category']->value] = [$c['occurrences'], $c['attempts'], $c['people'], $c['applicable']];
        }

        self::assertSame([3, 2, 2, 4], $by['missing_products'], 'A3: 1, A6: 2 product lines');
        self::assertSame([1, 1, 1, 4], $by['extra_products']);
        self::assertSame([1, 1, 1, 4], $by['product_details']);
        self::assertSame([1, 1, 1, 4], $by['order_type']);
        self::assertSame([1, 1, 1, 4], $by['payment']);
        self::assertSame([0, 0, 0, 1], $by['address'], 'only the delivery attempt could have it');
        self::assertSame([1, 1, 1, 2], $by['customer'], 'only where the customer section was compared');
        self::assertSame(MistakeCategory::MissingProducts, $m['storeTop'][F::S1]);
        self::assertSame('TRF Store One', $m['byStore']['missing_products'][0]['name']);
        self::assertSame('TRF Bob', $m['byPerson']['missing_products'][0]['name']);
    }

    public function testProviderFiguresKeepConversationAndAccuracyApart(): void
    {
        $rows = $this->reader->providers($this->filters(), 'provider');
        self::assertSame(['gemini', 'openai'], array_column($rows, 'provider'));
        [$gemini, $openai] = $rows;

        self::assertSame([4, 3, 0, 4, 800.0, 700.0, 1100.0, 500, 1, 2000.0], [$gemini['calls'], $gemini['metricCalls'], $gemini['errors'], $gemini['latencyN'], $gemini['latencyAvg'], $gemini['latencyMedian'], $gemini['latencyP95'], $gemini['tokens'], $gemini['tokenCalls'], $gemini['connectMs']]);
        self::assertSame([4, 3, 1, 4, 2500.0, 2000.0, 4000.0, 1000, 1, 2], [$openai['calls'], $openai['metricCalls'], $openai['errors'], $openai['latencyN'], $openai['latencyAvg'], $openai['latencyMedian'], $openai['latencyP95'], $openai['tokens'], $openai['tokenCalls'], $openai['interruptions']]);
        self::assertSame([3, 2, 2, 50.0], [$gemini['attempts'], $gemini['completed'], $gemini['scored'], $gemini['avgScore']]);
        self::assertSame([4, 3, 2, 70.0, 1], [$openai['attempts'], $openai['completed'], $openai['scored'], $openai['avgScore'], $openai['delivery']]);
        self::assertSame(['order_submitted' => 3, 'disconnected' => 1], $openai['endings']);
        self::assertSame(2.0, $openai['avgItems']);

        $prompts = $this->reader->providers($this->filters(), 'prompt');
        self::assertSame(
            ['gemini|gemini-4-live|', 'gemini|gemini-4-live|gemini-customer-test.2', 'openai|gpt-realtime-2.1|', 'openai|gpt-realtime-2.1|openai-customer-test.1'],
            array_map(static fn(array $r): string => $r['provider'] . '|' . $r['model'] . '|' . $r['prompt'], $prompts),
        );
    }

    public function testTrendBucketsAreLocalDaysWithGapsForQuietDays(): void
    {
        $f = $this->filters();
        $series = TimeSeries::bucket($this->reader->hourly($f), $f->range, $this->zone);

        self::assertSame('day', $series['unit']);
        self::assertCount(30, $series['buckets']);
        $nov5 = $series['buckets'][4];
        self::assertSame(1, $nov5['attempts']);
        self::assertSame(80.0, $nov5['avgScore']);
        self::assertNull($series['buckets'][0]['avgScore'], 'a day without attempts has no average, not 0 %');
        self::assertSame(0, $series['buckets'][0]['attempts']);
    }

    public function testOptionsAndIdentity(): void
    {
        self::assertContains(['id' => F::S1, 'label' => 'TRF Store One (' . F::S1 . ')'], $this->reader->storeOptions());
        self::assertContains('gemini-customer-test.2', $this->reader->promptOptions($this->filters()));
        self::assertContains('gpt-realtime-2.1', $this->reader->modelOptions($this->filters()));

        $person = $this->reader->person(PersonKey::of('person', F::P1) ?? throw new \LogicException());
        self::assertNotNull($person);
        self::assertSame(['TRF Alice', 'trf_alice', 'Trainee', 'Active', 6, 5], [$person['name'], $person['username'], $person['role'], $person['status'], $person['attempts'], $person['completed']], 'all time: A1-A4, A10, A11');
        self::assertNull($this->reader->person(PersonKey::of('person', 987655999) ?? throw new \LogicException()));
    }

    public function testReportsWriteNothing(): void
    {
        $before = $this->snapshot();
        $f = $this->filters();
        $this->reader->summary($f);
        $this->reader->people($f, $this->bands);
        $this->reader->stores($f);
        $this->reader->attempts($f);
        $this->reader->mistakes($f);
        $this->reader->providers($f, 'prompt');

        self::assertSame($before, $this->snapshot());
    }

    /** @param array<string, string> $params */
    private function filters(array $params = []): ReportFilters
    {
        return ReportFilters::fromRequest(['from' => F::FROM, 'to' => F::TO] + $params, $this->zone, new DateTimeImmutable('2031-12-15'));
    }

    private function snapshot(): string
    {
        return (string) $this->connection->createCommand(
            'SELECT MD5(GROUP_CONCAT(CONCAT_WS(\'|\', id, status, score, call_seconds, result_json, state_json, updated_at) ORDER BY id)) FROM {{%ai_training_attempts}} WHERE account_id IN (' . F::S1 . ', ' . F::S2 . ')',
        )->queryScalar();
    }
}
