<?php

declare(strict_types=1);

namespace App\Tests\Integration\Training;

use App\OrderTesting\Domain\InitiatorType;
use App\Tests\Support\IntegrationDb;
use App\Training\Application\AttemptOwnership;
use App\Training\Infrastructure\DbTrainingAttemptRepository;
use Codeception\Test\Unit;
use DateTimeImmutable;
use DateTimeZone;
use Yiisoft\Db\Connection\ConnectionInterface;

use function array_column;
use function bin2hex;
use function random_bytes;
use function str_repeat;
use function array_map;
use function str_ends_with;

/**
 * Testing Results (Agent and Trainee panels): the reader's own completed results grouped by order, newest practice
 * first, every attempt kept, paged by order group, and the Average Call Time over every eligible attempt.
 */
final class TestingResultsTest extends Unit
{
    private const STORE = 987655963;
    private const OTHER_STORE = 987655964;
    private const PERSON = 987655965;
    private const SOMEBODY_ELSE = 987655966;

    private ConnectionInterface $connection;
    private DbTrainingAttemptRepository $repo;
    private int $minute = 0;

    protected function _before(): void
    {
        $this->connection = IntegrationDb::connectOrSkip();

        if (!str_ends_with((string) $this->connection->createCommand('SELECT DATABASE()')->queryScalar(), '_test')) {
            self::markTestSkipped('Writes rows; run with DB_NAME set to a *_test database.');
        }

        $this->repo = new DbTrainingAttemptRepository($this->connection);
        $this->cleanup();
    }

    protected function _after(): void
    {
        if (isset($this->connection)) {
            $this->cleanup();
        }
    }

    /** Three orders, five attempts: three groups, every attempt on its own row, newest practice first. */
    public function testAttemptsAreGroupedByOrderAndNewestFirst(): void
    {
        $a = $this->completed(self::STORE, 71, 'TRAINEE', self::PERSON, 80.0, 120);
        $b = $this->completed(self::STORE, 61, 'TRAINEE', self::PERSON, 70.0, 180);
        $c1 = $this->completed(self::STORE, 51, 'TRAINEE', self::PERSON, 50.0, 240);
        $c2 = $this->completed(self::STORE, 51, 'AGENT', self::PERSON, 60.0, 120);   // the same person as an agent
        $c3 = $this->completed(self::STORE, 51, 'TRAINEE', self::PERSON, 90.0, 300);
        // The same order number on ANOTHER store is another order.
        $d = $this->completed(self::OTHER_STORE, 51, 'TRAINEE', self::PERSON, 40.0, 300);
        // Not results: cancelled, awaiting, someone else's.
        $this->insert(self::STORE, 41, 'TRAINEE', self::PERSON, 'CANCELLED');
        $this->insert(self::STORE, 42, 'TRAINEE', self::PERSON, 'AWAITING');
        $this->completed(self::STORE, 71, 'TRAINEE', self::SOMEBODY_ELSE, 99.0, 60);

        $page = $this->repo->testingResults(AttemptOwnership::typesFor(InitiatorType::Trainee), self::PERSON, null, 1, 25);

        self::assertSame(4, $page['total'], 'four order groups');
        self::assertSame(['OTHER|51', 'STORE|51', 'STORE|61', 'STORE|71'], array_map(fn(array $g): string => ($g['accountId'] === self::STORE ? 'STORE' : 'OTHER') . '|' . $g['sourceOrderId'], $page['groups']));
        self::assertSame([$d], array_column($page['groups'][0]['attempts'], 'attemptId'));
        self::assertSame([$c3, $c2, $c1], array_column($page['groups'][1]['attempts'], 'attemptId'), 'every attempt, newest first');
        self::assertSame([90.0, 60.0, 50.0], array_column($page['groups'][1]['attempts'], 'score'), 'each its own score — nothing averaged');
        self::assertSame([300, 120, 240], array_column($page['groups'][1]['attempts'], 'callSeconds'));
        self::assertSame([$b], array_column($page['groups'][2]['attempts'], 'attemptId'));
        self::assertSame([$a], array_column($page['groups'][3]['attempts'], 'attemptId'));

        // Nobody else's attempts, ever.
        $theirs = $this->repo->testingResults(['TRAINEE'], self::SOMEBODY_ELSE, null, 1, 25);
        self::assertSame(1, $theirs['total']);
        self::assertSame([99.0], array_column($theirs['groups'][0]['attempts'], 'score'));
    }

    /** The Trainee Panel's order-number search: that number's groups only, on every store that has it. */
    public function testResultsCanBeNarrowedToOneOrderNumber(): void
    {
        $this->completed(self::STORE, 51, 'TRAINEE', self::PERSON, 50.0, 60);
        $this->completed(self::OTHER_STORE, 51, 'TRAINEE', self::PERSON, 60.0, 60);
        $this->completed(self::STORE, 61, 'TRAINEE', self::PERSON, 70.0, 60);
        $this->completed(self::STORE, 71, 'TRAINEE', self::SOMEBODY_ELSE, 80.0, 60);

        $page = $this->repo->testingResults(['TRAINEE'], self::PERSON, null, 1, 25, 51);
        self::assertSame(2, $page['total']);
        self::assertSame([51, 51], array_column($page['groups'], 'sourceOrderId'));
        self::assertSame(0, $this->repo->testingResults(['TRAINEE'], self::PERSON, null, 1, 25, 71)['total'], "somebody else's order");
    }

    /** The figures above the trainee's lists: their own completed trainings, and the orders they left unfinished. */
    public function testTheSummaryIsTheirOwnTrainingSoFar(): void
    {
        self::assertSame(['trainings' => 0, 'averageScore' => null, 'averageCallSeconds' => null, 'unfinished' => 0], $this->repo->summaryFor(['TRAINEE'], self::PERSON, null));

        $this->completed(self::STORE, 1, 'TRAINEE', self::PERSON, 80.0, 100);
        $this->completed(self::STORE, 1, 'AGENT', self::PERSON, 91.5, 200);
        $this->completed(self::STORE, 2, 'TRAINEE', self::PERSON, 100.0, null);
        $this->completed(self::STORE, 3, 'TRAINEE', self::SOMEBODY_ELSE, 10.0, 900);
        $this->insert(self::STORE, 4, 'TRAINEE', self::PERSON, 'CANCELLED');
        $this->insert(self::STORE, 5, 'TRAINEE', self::PERSON, 'OPEN');       // opened, never called: not unfinished work
        $this->insert(self::STORE, 6, 'TRAINEE', self::PERSON, 'AWAITING');
        $this->connection->createCommand()->update('{{%ai_training_attempts}}', ['call_started_at' => '2026-12-08 10:00:00'], ['account_id' => self::STORE, 'source_order_id' => [4, 6]])->execute();

        self::assertSame(['trainings' => 3, 'averageScore' => 90.5, 'averageCallSeconds' => 150, 'unfinished' => 1], $this->repo->summaryFor(['AGENT', 'TRAINEE'], self::PERSON, null));
    }

    /** A page is a page of order groups: an order's attempts never split across pages. */
    public function testPagesAreOrderGroups(): void
    {
        $this->completed(self::STORE, 1, 'TRAINEE', self::PERSON, 10.0, 60);
        $this->completed(self::STORE, 2, 'TRAINEE', self::PERSON, 20.0, 60);
        $this->completed(self::STORE, 2, 'TRAINEE', self::PERSON, 30.0, 60);
        $this->completed(self::STORE, 3, 'TRAINEE', self::PERSON, 40.0, 60);

        $first = $this->repo->testingResults(['TRAINEE'], self::PERSON, null, 1, 2);
        $second = $this->repo->testingResults(['TRAINEE'], self::PERSON, null, 2, 2);

        self::assertSame(3, $first['total']);
        self::assertSame([3, 2], array_column($first['groups'], 'sourceOrderId'));
        self::assertCount(2, $first['groups'][1]['attempts']);
        self::assertSame([1], array_column($second['groups'], 'sourceOrderId'));
        self::assertSame([], $this->repo->testingResults(['TRAINEE'], self::PERSON, null, 3, 2)['groups']);
    }

    /** 2+3+4+2+5+5 minutes over six attempts = 3:30; missing or zero call times are left out; others' never count. */
    public function testAverageCallTimeIsOverEveryEligibleAttempt(): void
    {
        self::assertSame(['seconds' => null, 'attempts' => 0], $this->repo->averageCallTime(['TRAINEE'], self::PERSON, null));

        foreach ([120, 180, 240, 120, 300] as $i => $seconds) {
            $this->completed(self::STORE, 100 + $i, 'TRAINEE', self::PERSON, 50.0, $seconds);
        }
        $this->completed(self::STORE, 100, 'TRAINEE', self::PERSON, 50.0, 300);    // a second attempt of one order counts
        $this->completed(self::STORE, 106, 'TRAINEE', self::PERSON, 50.0, null);   // no call time: left out
        $this->completed(self::STORE, 107, 'TRAINEE', self::PERSON, 50.0, 0);      // zero: left out
        $this->insert(self::STORE, 108, 'TRAINEE', self::PERSON, 'CANCELLED', 999);
        $this->completed(self::STORE, 109, 'TRAINEE', self::SOMEBODY_ELSE, 50.0, 3000);

        self::assertSame(['seconds' => 210, 'attempts' => 6], $this->repo->averageCallTime(['TRAINEE'], self::PERSON, null));
    }

    /**
     * Total Amount: each attempt shows its OWN Practice Order's total; the group carries the ORIGINAL order's total —
     * two different figures, never mixed. Nothing recorded: null (shown as a dash).
     */
    public function testEachAttemptCarriesItsPracticeOrderTotalAndTheGroupTheOriginalTotal(): void
    {
        $now = '2026-12-08 10:00:00';
        $this->connection->createCommand()->insert('{{%ai_training_original_orders}}', [
            'account_id' => self::STORE, 'source_order_id' => 81, 'total_amount' => '40.00000', 'payload_json' => '{}',
            'content_hash' => str_repeat('a', 64), 'first_synced_at' => $now, 'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $demo = function (int $demoOrderId, ?string $total) use ($now): int {
            $this->connection->createCommand()->insert('{{%order_testing_demo_orders}}', [
                'public_id' => bin2hex(random_bytes(16)), 'store_source_id' => self::STORE, 'source_order_id' => 81, 'demo_order_id' => $demoOrderId,
                'total_amount' => $total, 'source_filename' => 'kf-test-' . $demoOrderId . '.json', 'content_hash' => str_repeat('b', 64),
                'raw_payload' => '{}', 'imported_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();

            return (int) $this->connection->getLastInsertID();
        };
        $first = $this->completed(self::STORE, 81, 'TRAINEE', self::PERSON, 70.0, 120);
        $second = $this->completed(self::STORE, 81, 'TRAINEE', self::PERSON, 90.0, 100);
        $this->connection->createCommand()->update('{{%ai_training_attempts}}', ['demo_order_id' => $demo(98765601, '38.50000')], ['public_id' => $first])->execute();
        $this->connection->createCommand()->update('{{%ai_training_attempts}}', ['demo_order_id' => $demo(98765602, null)], ['public_id' => $second])->execute();

        $page = $this->repo->testingResults(['TRAINEE'], self::PERSON, null, 1, 25);

        self::assertSame('40.00000', $page['groups'][0]['orderTotal'], 'the original order\'s own total');
        self::assertSame([$second, $first], array_column($page['groups'][0]['attempts'], 'attemptId'));
        self::assertSame([null, '38.50000'], array_column($page['groups'][0]['attempts'], 'totalAmount'), 'each attempt its own Practice Order total');
    }

    private function completed(int $store, int $order, string $type, int $actorId, ?float $score, ?int $callSeconds): string
    {
        $now = $this->tick();
        $attempt = $this->repo->openOrCreate('original', $store, $order, $type, $actorId, 'Person ' . $actorId, ['items' => []], ['items' => []], $now);
        $this->repo->complete($attempt->id, ['score' => $score, 'demo_order_id' => 1, 'call_seconds' => $callSeconds, 'finished_at' => $now->format('Y-m-d H:i:s')], $now);

        return $attempt->publicId;
    }

    private function insert(int $store, int $order, string $type, int $actorId, string $status, ?int $callSeconds = null): void
    {
        $now = $this->tick();
        $attempt = $this->repo->openOrCreate('original', $store, $order, $type, $actorId, 'Person ' . $actorId, ['items' => []], ['items' => []], $now);
        $this->connection->createCommand()->update('{{%ai_training_attempts}}', [
            'status' => $status,
            'call_seconds' => $callSeconds,
            'finished_at' => $status === 'CANCELLED' ? $now->format('Y-m-d H:i:s') : null,
        ], ['id' => $attempt->id])->execute();
    }

    private function tick(): DateTimeImmutable
    {
        return (new DateTimeImmutable('2026-12-08 10:00:00', new DateTimeZone('UTC')))->modify('+' . ++$this->minute . ' minutes');
    }

    private function cleanup(): void
    {
        $this->connection->createCommand()->delete('{{%ai_training_attempts}}', ['account_id' => [self::STORE, self::OTHER_STORE]])->execute();
        $this->connection->createCommand()->delete('{{%order_testing_demo_orders}}', ['store_source_id' => [self::STORE, self::OTHER_STORE]])->execute();
        $this->connection->createCommand()->delete('{{%ai_training_original_orders}}', ['account_id' => [self::STORE, self::OTHER_STORE]])->execute();
    }
}
