<?php

declare(strict_types=1);

namespace App\Tests\Web;

use App\Auth\Infrastructure\DbAdminUserRepository;
use App\Auth\Infrastructure\NativePasswordHasher;
use App\OrderTesting\Application\Comparison\ComparisonScorer;
use App\OrderTesting\Application\Comparison\DemoOrderNormalizer;
use App\OrderTesting\Application\Comparison\OrderComparator;
use App\OrderTesting\Application\Comparison\OrderNormalizer;
use App\OrderTesting\Application\Comparison\ScoringPolicies;
use App\OrderTesting\Infrastructure\DbDemoOrderRepository;
use App\Shared\Domain\Clock\SystemClock;
use App\Shared\Order58\Items\ItemCanonicalizer;
use App\Tests\Support\IntegrationDb;
use App\Tests\Support\WebTester;
use App\OrderTesting\Web\MoneyDisplay;
use App\Training\Application\Session\ExpectedOrderReader;
use App\Training\Application\Session\TrainingScorer;
use App\Training\Domain\OrderSource;
use App\Training\Domain\TrainingAttempt;
use PHPUnit\Framework\Assert;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

use function bin2hex;
use function gmdate;
use function hash;
use function is_array;
use function json_decode;
use function json_encode;
use function random_bytes;
use function str_repeat;
use function strtotime;

/**
 * The unified scoring (version 2) on the real pages, with synthetic data: Manage Orders, Practice Orders
 * and AI Order Training show the SAME score for the same submitted order, and an order submitted before
 * the go-live — or a training result saved before it — keeps the earlier method (version 1).
 *
 * The suite's server runs with `ORDER_SCORING_V2_SINCE="2026-12-08 00:00:00"` (tests/Web.suite.yml), so
 * which version a page uses is decided by each fixture's Order58 submission time, never by `.env`.
 *
 * The fixture, worked out by hand (weights: Customer 15, Order 20, Delivery address 15, Order items 50):
 *  - Customer: "Jamie Carter" on both → 100%.
 *  - Order: delivery, cash, note "Ring the bell" = "ring the bell, please" → 100%.
 *  - Address: same street ("Avenue" = "Ave"), city, state, ZIP; an apartment "Apt 5" the original does not
 *    have → counted as wrong: 90 of 100 → 90%.
 *  - Items: Wings ×2 entered as two lines of ×1 (combined → right), Soup right, an Ice Tea nobody ordered
 *    → (1 + 1 + 0) / 3 = 66.67%.
 *  - Overall 15 + 20 + 13.5 + 33.33 = 81.83 → 82% on every page.
 * Version 1 for the same documents (no line combining, note compared exactly, card/destination rules):
 * Customer 66.67, Order 100, Address 75, Items 33.33 → 57.87 → 58%. Its training figure (Items 90 + Order
 * 40): (33.33×90 + 100×40) / 130 = 53.8%.
 */
final class UnifiedScoringCest
{
    private const ADMIN = '__kf_unified_scoring_admin__';
    private const PASSWORD = 'UnifiedScoringPassw0rd!secure';

    private const STORE_ID = 987655989;
    private const STORE_NAME = 'Unified Scoring Fixture Store';
    private const ORDER = 16809901;
    private const DEMO_V2 = 16649901;
    private const DEMO_V1 = 16649902;
    private const PHONE = '15550100199';

    /** Must equal the value tests/Web.suite.yml gives the suite's server. */
    private const GO_LIVE = '2026-12-08 00:00:00';

    private ConnectionInterface $connection;

    public function _before(WebTester $I): void
    {
        $this->connection = IntegrationDb::connectOrSkip();
        $this->cleanup();

        (new DbAdminUserRepository($this->connection, new SystemClock()))
            ->create(self::ADMIN, (new NativePasswordHasher())->hash(self::PASSWORD));

        $this->seedStore();
        $this->seedOrder();
        // Submitted an hour after go-live (version 2) and a day before it (version 1).
        $this->seedDemoOrder(self::DEMO_V2, (int) strtotime(self::GO_LIVE . ' UTC') + 3600);
        $this->seedDemoOrder(self::DEMO_V1, (int) strtotime(self::GO_LIVE . ' UTC') - 86400);
    }

    public function _after(WebTester $I): void
    {
        $this->cleanup();
    }

    /** Manage Orders: the new order is scored by version 2, every section and the reasons on the page. */
    public function manageOrdersScoresANewOrderWithTheUnifiedMethod(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage($this->compareUrl(self::DEMO_V2));
        $I->seeResponseCodeIs(200);

        $I->see('82%', '.ot-score__value');
        $I->see('Unified scoring (v2)');
        $I->dontSee('Earlier scoring method (v1)');
        // Section badges: Address 90%, Items 67% (66.67 rounded once for display).
        $I->see('90%', '//section[contains(@class, "ot-book--demo")]//h3[contains(., "Delivery address")]');
        $I->see('67%', '//section[contains(@class, "ot-book--demo")]//h3[contains(., "Order items")]');
        // The unexpected apartment is counted, and says so; the unordered product is a serious mistake.
        $I->see('Not on the original (counted)', '.ot-book--demo');
        $I->see('A product was added that was not ordered.', '.ot-critical');
        $I->see('Customer details 15%, Order details 20%, Delivery address 15%, Order items 50%');
    }

    /** Manage Orders: an order submitted before the go-live keeps the earlier method (never rescored). */
    public function manageOrdersKeepsTheEarlierMethodForAnOlderOrder(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage($this->compareUrl(self::DEMO_V1));
        $I->seeResponseCodeIs(200);

        $I->see('58%', '.ot-score__value');
        $I->see('Earlier scoring method (v1)');
        $I->see('submitted before the unified scoring went live');
        $I->dontSee('Unified scoring (v2)');
        $I->dontSee('Not on the original (counted)');
    }

    /** Practice Orders (a practitioner's tries): the same 82% for the same submitted order. */
    public function practiceOrdersShowTheSameScore(WebTester $I): void
    {
        $attemptId = $this->seedPracticeAttempt();
        $this->connection->createCommand()->update(
            '{{%order_testing_demo_orders}}',
            ['matched_attempt_id' => $attemptId],
            ['store_source_id' => self::STORE_ID, 'demo_order_id' => self::DEMO_V2],
        )->execute();

        $this->signIn($I);
        $I->amOnPage('/order-testing/store/' . self::STORE_ID . '/order/' . self::ORDER . '/demo-orders/tries/ADMIN/' . $this->adminId());
        $I->seeResponseCodeIs(200);
        $I->see('82%', '.pr-summary__value');
    }

    /**
     * AI Order Training: a result saved through the same path as Finish shows the same 82% — on the
     * result page and in the training's results list — and saved version 2 with its breakdown.
     */
    public function aiOrderTrainingShowsTheSameScoreAndSavesItsVersion(WebTester $I): void
    {
        $publicId = $this->seedTrainingResult(saveAsHistorical: false);

        $row = (new Query($this->connection))->from('{{%ai_training_attempts}}')->where(['public_id' => $publicId])->one();
        Assert::assertIsArray($row);
        Assert::assertSame('82.0', (string) $row['score']);
        $result = json_decode((string) $row['result_json'], true);
        Assert::assertIsArray($result);
        Assert::assertSame(2, $result['version']);
        Assert::assertEqualsWithDelta(81.83, $result['overall'], 0.001);
        Assert::assertSame(['A product was added that was not ordered.'], $result['critical']);
        $shares = [];

        foreach ($result['sections'] as $section) {
            Assert::assertIsArray($section);
            $shares[(string) $section['title']] = [$section['percent'], $section['share']];
        }

        Assert::assertEquals(
            [ComparisonScorer::CUSTOMER => [100, 15], ComparisonScorer::ORDER => [100, 20], ComparisonScorer::ADDRESS => [90, 15], ComparisonScorer::ITEMS => [66.67, 50]],
            $shares,
        );

        $this->signIn($I);
        $I->amOnPage('/ai-training/attempt/' . $publicId . '/result');
        $I->seeResponseCodeIs(200);
        $I->see('82%', '.ot-score__value');
        $I->see('Unified scoring (v2)');
        $I->see('Not on the original (counted)', '.ot-book--demo');
        // Section-wise percentages are hidden for now (2026-12-10): only the overall score is shown — the sections
        // are still scored (the same 82%), and the field-level verdicts stay.
        $I->dontSeeElement('.ot-sscore');
        $I->dontSeeElement('.ot-score[title*="% at "]');

        $I->amOnPage('/ai-training/order/case/' . self::STORE_ID . '/' . self::ORDER . '/results');
        $I->seeResponseCodeIs(200);
        $I->see('82%');
        // Total Amount: the attempt's own Practice Order total (the demo order's `total_amount`, two decimals).
        $I->see('Total Amount', 'th');
        $demoTotal = (new Query($this->connection))->select(['d.total_amount'])->from(['a' => '{{%ai_training_attempts}}'])
            ->innerJoin(['d' => '{{%order_testing_demo_orders}}'], 'd.id = a.demo_order_id')->where(['a.public_id' => $publicId])->scalar();
        $I->see($demoTotal === null || $demoTotal === false ? '—' : '$' . (string) MoneyDisplay::amount((string) $demoTotal), '[data-aot-total]');
    }

    /** A training result saved before versions existed is shown with the earlier training method, unchanged. */
    public function aHistoricalTrainingResultKeepsTheEarlierMethod(WebTester $I): void
    {
        $publicId = $this->seedTrainingResult(saveAsHistorical: true);

        $this->signIn($I);
        $I->amOnPage('/ai-training/attempt/' . $publicId . '/result');
        $I->seeResponseCodeIs(200);
        $I->see('53.8%', '.ot-score__value');
        $I->see('Earlier scoring method (v1)');
        $I->dontSee('Unified scoring (v2)');
    }

    /* ---- fixtures ---------------------------------------------------------------------------------- */

    private function compareUrl(int $demoOrderId): string
    {
        return '/order-testing/store/' . self::STORE_ID . '/order/' . self::ORDER . '/demo/' . $demoOrderId;
    }

    private function signIn(WebTester $I): void
    {
        $I->amOnPage('/login');
        $I->submitForm('form', ['username' => self::ADMIN, 'password' => self::PASSWORD]);
    }

    private function adminId(): int
    {
        return (int) (new Query($this->connection))->select('id')->from('{{%admin_users}}')->where(['username' => self::ADMIN])->scalar();
    }

    /** @return array<string, mixed> */
    private static function line(int $id, int $productId, string $name, string $qty, string $price): array
    {
        return [
            'id' => $id,
            'qty' => $qty,
            'name' => $name,
            'price' => $price,
            'deleted' => '0',
            'order_id' => self::ORDER,
            'product_id' => $productId,
            'data' => ['product' => ['id' => $productId, 'sn' => '', 'name' => $name], 'additionals' => null, 'combinations' => null],
        ];
    }

    private function seedStore(): void
    {
        $now = gmdate('Y-m-d H:i:s');

        $this->connection->createCommand()->insert('{{%order58_stores}}', [
            'source_id' => self::STORE_ID,
            'name' => self::STORE_NAME,
            'active' => 1,
            'host' => 'kf-unified-scoring.order58.com',
            'sync_hash' => str_repeat('0', 64),
            'synced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        $this->connection->createCommand()->insert('{{%knowledge_bases}}', [
            'name' => self::STORE_NAME,
            'slug' => 'kf-unified-scoring-' . self::STORE_ID,
            'source_system' => 'order58',
            'source_store_id' => self::STORE_ID,
            'source_name' => self::STORE_NAME,
            'source_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }

    /** The original (Case Order) as the mirror holds it: street line redacted, the one-line address kept. */
    private function seedOrder(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $payload = (string) json_encode([
            'id' => (string) self::ORDER,
            'status' => 'completed',
            'type' => 'delivery',
            'payment_method' => 'cash',
            'total_amount' => '24.70000',
            'created_at' => (int) strtotime(self::GO_LIVE . ' UTC') - 7200,
            'data' => (string) json_encode([
                'reservation' => ['first_name' => 'Jamie', 'last_name' => 'Carter', 'phone' => self::PHONE, 'instruction' => 'Ring the bell'],
                'shipping' => ['destination_address' => '61 Test Avenue, Freeport, NY 11520, USA', 'city' => 'Freeport', 'state' => 'NY', 'zipcode' => '11520'],
            ]),
        ]);

        $this->connection->createCommand()->insert('{{%order58_orders}}', [
            'account_id' => self::STORE_ID,
            'source_order_id' => self::ORDER,
            'reservation_phone' => self::PHONE,
            'type' => 'delivery',
            'payment_method' => 'cash',
            'status' => 'completed',
            'total_amount' => '24.70000',
            'payload_json' => $payload,
            'content_hash' => hash('sha256', $payload),
            'synced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
            'items_status' => 'SYNCED',
            'items_synced_at' => $now,
        ])->execute();

        foreach ([self::line(1, 506941, 'Fried Chicken Wings (4)', '2', '11.35000'), self::line(2, 538451, 'Wonton Soup', '1', '2.00000')] as $position => $raw) {
            $this->connection->createCommand()->insert('{{%order58_order_items}}', [
                'store_account_id' => self::STORE_ID,
                'source_order_id' => self::ORDER,
                'source_item_id' => (int) $raw['id'],
                'name' => (string) $raw['name'],
                'qty' => (string) $raw['qty'],
                'price' => $raw['price'],
                'product_id' => $raw['product_id'],
                'deleted' => 0,
                'position' => $position,
                'comparison_json' => (string) json_encode((new ItemCanonicalizer())->canonicalize($raw)->toArray()),
                'content_hash' => hash('sha256', (string) json_encode($raw)),
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }
    }

    /** The submitted order (identical documents for both versions; only the submission time differs). */
    private function seedDemoOrder(int $demoOrderId, int $submittedAt): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $payload = (string) json_encode([
            'id' => $demoOrderId,
            'status' => 'completed',
            'type' => 'delivery',
            'payment_method' => 'cash',
            'total_amount' => '27.45000',
            'created_at' => $submittedAt,
            'items' => [
                self::line(11, 506941, 'Fried Chicken Wings (4)', '1', '11.35000'),
                self::line(12, 506941, 'Fried Chicken Wings (4)', '1', '11.35000'),
                self::line(13, 538451, 'Wonton Soup', '1', '2.00000'),
                self::line(14, 510391, 'Homemade Ice Tea', '1', '2.75000'),
            ],
            'data' => [
                'reservation' => ['first_name' => 'Jamie', 'last_name' => 'Carter', 'phone' => self::PHONE, 'instruction' => 'ring the bell, please'],
                'shipping' => ['street2' => 'Apt 5', 'city' => 'Freeport', 'state' => 'NY', 'postal_code' => '11520', 'destination_address' => '61 Test Ave, Freeport, NY 11520, USA'],
            ],
        ]);

        $this->connection->createCommand()->insert('{{%order_testing_demo_orders}}', [
            'public_id' => bin2hex(random_bytes(16)),
            'store_source_id' => self::STORE_ID,
            'source_order_id' => self::ORDER,
            'demo_order_id' => $demoOrderId,
            'customer_phone' => self::PHONE,
            'customer_first_name' => 'Jamie',
            'customer_last_name' => 'Carter',
            'order_type' => 'delivery',
            'payment_method' => 'cash',
            'status' => 'completed',
            'total_amount' => '27.45000',
            'address' => '61 Test Ave',
            'city' => 'Freeport',
            'state' => 'NY',
            'postal_code' => '11520',
            'order_created_at' => $submittedAt,
            'source_filename' => self::ORDER . '-' . $demoOrderId . '.json',
            'content_hash' => hash('sha256', $payload),
            'raw_payload' => $payload,
            'imported_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }

    private function seedPracticeAttempt(): int
    {
        $now = gmdate('Y-m-d H:i:s');

        $this->connection->createCommand()->insert('{{%order_testing_attempts}}', [
            'public_id' => bin2hex(random_bytes(16)),
            'store_source_id' => self::STORE_ID,
            'source_order_id' => self::ORDER,
            'initiated_by_type' => 'ADMIN',
            'initiated_by_id' => $this->adminId(),
            'status' => 'MATCHED',
            'started_at' => $now,
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600),
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        return (int) $this->connection->getLastInsertId();
    }

    /**
     * A completed training on this order, linked to the version 2 submission, saved exactly as Finish saves it:
     * the expected order read by the module's own reader, the score and breakdown from `TrainingScorer`. As
     * history: the shape results had before versions existed (no `version`), scored the earlier way.
     */
    private function seedTrainingResult(bool $saveAsHistorical): string
    {
        $now = gmdate('Y-m-d H:i:s');
        $read = (new ExpectedOrderReader($this->connection))->read(OrderSource::Case, self::STORE_ID, self::ORDER, 'seed');
        Assert::assertIsArray($read);
        $publicId = bin2hex(random_bytes(16));

        $this->connection->createCommand()->insert('{{%ai_training_attempts}}', [
            'public_id' => $publicId,
            'source' => 'case',
            'account_id' => self::STORE_ID,
            'source_order_id' => self::ORDER,
            'actor_type' => 'ADMIN',
            'actor_id' => $this->adminId(),
            'actor_name' => self::ADMIN,
            'status' => 'OPEN',
            'call_status' => 'ENDED',
            'expected_json' => (string) json_encode($read['expected']),
            'scenario_json' => (string) json_encode($read['scenario']),
            'state_json' => '{"next":0,"connects":1}',
            'transcript_json' => '[]',
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        $demoRow = (new Query($this->connection))->from('{{%order_testing_demo_orders}}')
            ->where(['store_source_id' => self::STORE_ID, 'demo_order_id' => self::DEMO_V2])->one();
        $attemptRow = (new Query($this->connection))->from('{{%ai_training_attempts}}')->where(['public_id' => $publicId])->one();
        Assert::assertTrue(is_array($demoRow) && is_array($attemptRow));
        $demo = DbDemoOrderRepository::fromRow($demoRow);
        $attempt = TrainingAttempt::fromRow($attemptRow);

        $scorer = new TrainingScorer(
            new OrderNormalizer(),
            new DemoOrderNormalizer(new OrderNormalizer()),
            new OrderComparator(),
            new ComparisonScorer(),
            new ScoringPolicies(self::GO_LIVE),
        );
        $policy = $scorer->policyFor($attempt, $demo);
        $scored = $scorer->score($scorer->comparison($attempt, $demo, $policy), $policy);
        $result = $saveAsHistorical
            ? ['overall' => 57.87, 'training' => 53.8]
            : TrainingScorer::breakdown($scored);

        $this->connection->createCommand()->update('{{%ai_training_attempts}}', [
            'status' => 'COMPLETED',
            'demo_order_id' => (int) $demoRow['id'],
            'score' => $saveAsHistorical ? 53.8 : $scored['score'],
            'result_json' => (string) json_encode($result),
            'finished_at' => $now,
        ], ['public_id' => $publicId])->execute();

        return $publicId;
    }

    /** Scoped to this suite's own fixtures, never a blanket delete. */
    private function cleanup(): void
    {
        $this->connection->createCommand()->delete('{{%ai_training_attempts}}', ['account_id' => self::STORE_ID])->execute();
        $this->connection->createCommand()->delete('{{%order_testing_demo_orders}}', ['store_source_id' => self::STORE_ID])->execute();
        $this->connection->createCommand()->delete('{{%order_testing_attempts}}', ['store_source_id' => self::STORE_ID])->execute();
        $this->connection->createCommand()->delete('{{%order58_order_items}}', ['store_account_id' => self::STORE_ID])->execute();
        $this->connection->createCommand()->delete('{{%order58_orders}}', ['account_id' => self::STORE_ID])->execute();
        $this->connection->createCommand()->delete('{{%admin_users}}', ['username' => self::ADMIN])->execute();
        $this->connection->createCommand()->delete('{{%knowledge_bases}}', ['source_store_id' => self::STORE_ID])->execute();
        $this->connection->createCommand()->delete('{{%order58_stores}}', ['source_id' => self::STORE_ID])->execute();
    }
}
