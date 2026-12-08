<?php

declare(strict_types=1);

namespace App\Tests\Unit\Training;

use App\OrderTesting\Application\Comparison\ComparisonScorer;
use App\OrderTesting\Application\Comparison\DemoOrderNormalizer;
use App\OrderTesting\Application\Comparison\OrderComparator;
use App\OrderTesting\Application\Comparison\OrderNormalizer;
use App\OrderTesting\Application\Comparison\ScoringPolicies;
use App\OrderTesting\Application\Comparison\ScoringPolicy;
use App\OrderTesting\Domain\Comparison\ItemAvailability;
use App\OrderTesting\Domain\Comparison\NormalizedItem;
use App\OrderTesting\Domain\Comparison\OriginalItems;
use App\OrderTesting\Domain\Comparison\SectionScore;
use App\OrderTesting\Domain\DemoOrder;
use App\Shared\Order58\Items\CanonicalItem;
use App\Training\Application\Session\TrainingScorer;
use App\Training\Domain\OrderSource;
use App\Training\Domain\TrainingAttempt;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

use function dirname;
use function file_get_contents;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function round;

/**
 * AI Order Training scores through the same engine and the same policy as Manage Orders / Practice
 * Orders — no separate training formula for new results — and keeps a saved result's version.
 *
 * The orders are the synthetic regression pair (`_data/order-testing/regression/`), read the way each
 * module reads them: training from the attempt's stored snapshot, practice from the mirror.
 */
final class UnifiedTrainingScoreTest extends TestCase
{
    private const SINCE = '2026-12-08 12:00:00';
    private const AFTER = 1_796_731_200 + 60;   // a minute after go-live
    private const BEFORE = 1_796_731_200 - 60;  // a minute before

    /** The same submitted order gets the same score in training as on the Practice / Manage Orders page. */
    public function testTrainingAndPracticeGiveTheSameScore(): void
    {
        $fixture = self::fixture();
        $demo = self::demoOrder($fixture, self::AFTER);
        $scorer = self::scorer();
        $attempt = self::attempt($fixture, 'IN_CALL');

        $policy = $scorer->policyFor($attempt, $demo);
        self::assertSame(ScoringPolicy::V2, $policy->version);

        $training = $scorer->score($scorer->comparison($attempt, $demo, $policy), $policy);

        // The practice path: the mirrored original, its synced lines, the demo through the demo normalizer.
        $practice = (new ComparisonScorer())->score(
            (new OrderComparator())->compare(
                (new OrderNormalizer())->normalize($fixture['original']),
                (new DemoOrderNormalizer(new OrderNormalizer()))->normalize($demo),
                OriginalItems::of(ItemAvailability::Synced, self::originalItems($fixture)),
                $policy,
            ),
            $policy,
        );

        self::assertNotNull($practice->overall);
        self::assertSame($practice->overall, $training['full']->overall);
        // …and the same figure on the page: the whole percentage Manage Orders and Practice Orders print.
        self::assertSame((float) $practice->displayPercent(), $training['score']);
        self::assertSame(ScoringPolicy::V2, $training['version']);
    }

    /** What a new result saves: version, overall, the training figure, every section with its share. */
    public function testANewResultSavesItsVersionAndBreakdown(): void
    {
        $fixture = self::fixture();
        $demo = self::demoOrder($fixture, self::AFTER);
        $scorer = self::scorer();
        $attempt = self::attempt($fixture, 'IN_CALL');
        $policy = $scorer->policyFor($attempt, $demo);

        $breakdown = TrainingScorer::breakdown($scorer->score($scorer->comparison($attempt, $demo, $policy), $policy));

        self::assertSame(ScoringPolicy::V2, $breakdown['version']);
        self::assertIsFloat($breakdown['overall']);
        self::assertSame((float) SectionScore::display((float) $breakdown['overall']), $breakdown['training']);
        self::assertIsArray($breakdown['sections']);

        $titles = [];
        $shares = 0.0;

        foreach ($breakdown['sections'] as $section) {
            self::assertIsArray($section);
            $titles[] = $section['title'];
            $shares += (float) $section['share'];
        }

        self::assertSame([ComparisonScorer::CUSTOMER, ComparisonScorer::ORDER, ComparisonScorer::ADDRESS, ComparisonScorer::ITEMS], $titles);
        self::assertEqualsWithDelta(100.0, $shares, 0.02);
        self::assertIsArray($breakdown['critical']);
    }

    /** Before go-live (or with the setting empty) a new attempt still gets the earlier method. */
    public function testAnOrderSubmittedBeforeGoLiveKeepsTheEarlierMethod(): void
    {
        $fixture = self::fixture();
        $attempt = self::attempt($fixture, 'IN_CALL');

        self::assertSame(ScoringPolicy::V1, self::scorer()->policyFor($attempt, self::demoOrder($fixture, self::BEFORE))->version);
        self::assertSame(ScoringPolicy::V1, self::scorer('')->policyFor($attempt, self::demoOrder($fixture, self::AFTER))->version);
    }

    /**
     * A finished result is never rescored under a newer method: it is read with the version it saved,
     * and a result saved before versions existed is version 1 — whatever the go-live setting says.
     */
    public function testACompletedResultKeepsTheVersionItWasSavedWith(): void
    {
        $fixture = self::fixture();
        $demo = self::demoOrder($fixture, self::AFTER);
        $scorer = self::scorer();

        self::assertSame(ScoringPolicy::V1, $scorer->policyFor(self::attempt($fixture, 'COMPLETED', ['score' => 80.0]), $demo)->version);
        self::assertSame(ScoringPolicy::V1, $scorer->policyFor(self::attempt($fixture, 'COMPLETED', ['version' => 1]), $demo)->version);
        self::assertSame(ScoringPolicy::V2, $scorer->policyFor(self::attempt($fixture, 'COMPLETED', ['version' => 2]), $demo)->version);
    }

    /** Version 1's training figure is still Items 90 + Order details 40 of the engine's sections. */
    public function testTheEarlierTrainingFormulaIsUnchanged(): void
    {
        $fixture = self::fixture();
        $demo = self::demoOrder($fixture, self::BEFORE);
        $scorer = self::scorer();
        $attempt = self::attempt($fixture, 'IN_CALL');

        $scored = $scorer->score($scorer->comparison($attempt, $demo, ScoringPolicy::v1()), ScoringPolicy::v1());
        $items = $scored['full']->section(ComparisonScorer::ITEMS)?->percent;
        $order = $scored['full']->section(ComparisonScorer::ORDER)?->percent;

        self::assertNotNull($items);
        self::assertNotNull($order);
        self::assertSame(ScoringPolicy::V1, $scored['version']);
        self::assertSame(round(($items * 90 + $order * 40) / 130, 1), $scored['score']);
    }

    /* ---- helpers ------------------------------------------------------------------------------------ */

    private static function scorer(string $since = self::SINCE): TrainingScorer
    {
        return new TrainingScorer(
            new OrderNormalizer(),
            new DemoOrderNormalizer(new OrderNormalizer()),
            new OrderComparator(),
            new ComparisonScorer(),
            new ScoringPolicies($since),
        );
    }

    /** @return array{original: array<array-key, mixed>, originalItems: list<array<string, mixed>>, demo: array<array-key, mixed>, demoStreet: string} */
    private static function fixture(): array
    {
        $json = (string) file_get_contents(dirname(__DIR__, 2) . '/_data/order-testing/regression/15275271-16635331.json');
        $fixture = json_decode($json, true);
        self::assertIsArray($fixture);

        /** @var array{original: array<array-key, mixed>, originalItems: list<array<string, mixed>>, demo: array<array-key, mixed>, demoStreet: string} $fixture */
        return $fixture;
    }

    /**
     * @param array{originalItems: list<array<string, mixed>>} $fixture
     *
     * @return list<NormalizedItem>
     */
    private static function originalItems(array $fixture): array
    {
        $items = [];

        foreach ($fixture['originalItems'] as $item) {
            $items[] = NormalizedItem::fromCanonical(CanonicalItem::fromArray($item));
        }

        return $items;
    }

    /**
     * @param array{original: array<array-key, mixed>, originalItems: list<array<string, mixed>>} $fixture
     * @param array<string, mixed>|null                                                         $result
     */
    private static function attempt(array $fixture, string $status, ?array $result = null): TrainingAttempt
    {
        return new TrainingAttempt(
            id: 1,
            publicId: 'test-attempt',
            source: OrderSource::Original,
            accountId: 1731,
            sourceOrderId: 15275271,
            actorType: 'ADMIN',
            actorId: 1,
            actorName: 'Test Admin',
            status: $status,
            callStatus: 'ENDED',
            expected: ['payload' => (string) json_encode($fixture['original']), 'items' => $fixture['originalItems']],
            scenario: [],
            state: [],
            transcript: [],
            callSeconds: null,
            practiceAttemptId: null,
            demoOrderId: 16635331,
            score: $result === null ? null : 80.0,
            result: $result,
            failureReason: null,
            createdAt: new DateTimeImmutable('2026-12-08 12:00:00'),
            finishedAt: null,
        );
    }

    /** @param array{demo: array<array-key, mixed>, demoStreet: string} $fixture */
    private static function demoOrder(array $fixture, int $submittedAt): DemoOrder
    {
        $raw = $fixture['demo'];
        $data = $raw['data'] ?? [];
        $shipping = is_array($data) && is_array($data['shipping'] ?? null) ? $data['shipping'] : [];

        return new DemoOrder(
            storeSourceId: 1731,
            sourceOrderId: 15275271,
            demoOrderId: 16635331,
            customerPhone: null,
            customerFirstName: null,
            customerLastName: null,
            customerEmail: null,
            orderType: 'delivery',
            paymentMethod: 'credit card',
            status: 'completed',
            subtotal: null,
            shippingFee: null,
            tax: null,
            tip: null,
            totalAmount: null,
            address: $fixture['demoStreet'],
            city: is_string($shipping['city'] ?? null) ? $shipping['city'] : null,
            state: is_string($shipping['state'] ?? null) ? $shipping['state'] : null,
            postalCode: is_string($shipping['postal_code'] ?? null) ? $shipping['postal_code'] : null,
            orderCreatedAt: $submittedAt,
            orderUpdatedAt: null,
            sourceFilename: 'fixture.json',
            sourceMtime: null,
            contentHash: 'fixture',
            rawPayload: (string) json_encode($raw),
        );
    }
}
