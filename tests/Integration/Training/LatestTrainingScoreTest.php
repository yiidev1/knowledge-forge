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

use function array_key_exists;
use function str_ends_with;

/**
 * The agent listing's Score column: one person's latest completed, scored attempt per order — the score saved
 * at completion, never the highest or an average, never somebody else's, and across their trainee and agent
 * eras alike.
 */
final class LatestTrainingScoreTest extends Unit
{
    private const STORE = 987655953;
    private const PERSON = 987655954;
    private const SOMEBODY_ELSE = 987655955;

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

    public function testASingleCompletedAttemptShowsItsScore(): void
    {
        $this->completed(1, 'AGENT', self::PERSON, 65.4);

        self::assertSame(['original|' . self::STORE . '|1' => 65.4], $this->scores([1]));
    }

    public function testTheLatestCompletedScoreWinsNotTheHighest(): void
    {
        $this->completed(2, 'AGENT', self::PERSON, 90.0);
        $this->completed(2, 'AGENT', self::PERSON, 40.0);

        self::assertSame(40.0, $this->scores([2])['original|' . self::STORE . '|2'] ?? null);
    }

    /** An open, awaiting or cancelled attempt — or a completed one without a score — never replaces it. */
    public function testOnlyACompletedScoredAttemptCounts(): void
    {
        $this->completed(3, 'AGENT', self::PERSON, 70.0);
        $this->completed(3, 'AGENT', self::PERSON, null);
        $this->insert(3, 'AGENT', self::PERSON, 'CANCELLED', 99.0);
        $this->insert(3, 'AGENT', self::PERSON, 'AWAITING', null);
        $this->insert(4, 'AGENT', self::PERSON, 'OPEN', null);

        $scores = $this->scores([3, 4]);

        self::assertSame(70.0, $scores['original|' . self::STORE . '|3'] ?? null);
        self::assertArrayNotHasKey('original|' . self::STORE . '|4', $scores, 'no completed attempt: no score');
    }

    public function testAZeroScoreIsAScore(): void
    {
        $this->completed(5, 'AGENT', self::PERSON, 80.0);
        $this->completed(5, 'AGENT', self::PERSON, 0.0);

        $scores = $this->scores([5]);

        self::assertTrue(array_key_exists('original|' . self::STORE . '|5', $scores));
        self::assertSame(0.0, $scores['original|' . self::STORE . '|5']);
    }

    public function testNobodyElsesScoreIsShown(): void
    {
        $this->completed(6, 'AGENT', self::PERSON, 30.0);
        $this->completed(6, 'AGENT', self::SOMEBODY_ELSE, 95.0);
        $this->completed(7, 'AGENT', self::SOMEBODY_ELSE, 50.0);

        $scores = $this->scores([6, 7]);

        self::assertSame(30.0, $scores['original|' . self::STORE . '|6'] ?? null);
        self::assertArrayNotHasKey('original|' . self::STORE . '|7', $scores);
        self::assertSame(95.0, $this->scores([6], self::SOMEBODY_ELSE)['original|' . self::STORE . '|6'] ?? null);
    }

    /** Trainee → agent on the same account: the trainee-era score is still theirs, and a later agent-era one wins. */
    public function testTraineeAndAgentErasAreOnePerson(): void
    {
        $this->completed(8, 'TRAINEE', self::PERSON, 42.5);
        $this->completed(9, 'TRAINEE', self::PERSON, 20.0);
        $this->completed(9, 'AGENT', self::PERSON, 88.0);

        foreach ([InitiatorType::Agent, InitiatorType::Trainee] as $nowActingAs) {
            $scores = $this->scores([8, 9], self::PERSON, $nowActingAs);

            self::assertSame(42.5, $scores['original|' . self::STORE . '|8'] ?? null, $nowActingAs->value);
            self::assertSame(88.0, $scores['original|' . self::STORE . '|9'] ?? null, $nowActingAs->value);
        }
    }

    /** Call Time comes from the SAME attempt as Score: the latest scored one's own total, never a sum. */
    public function testCallTimeBelongsToTheSameAttemptAsTheScore(): void
    {
        $this->completed(10, 'AGENT', self::PERSON, 90.0, 59);
        $this->completed(10, 'AGENT', self::PERSON, 40.0, 3725);
        $this->completed(11, 'AGENT', self::PERSON, 55.0, null);

        $keys = [['original', self::STORE, 10], ['original', self::STORE, 11]];
        $results = $this->repo->latestResultsFor($keys, AttemptOwnership::typesFor(InitiatorType::Agent), self::PERSON);

        self::assertSame(40.0, $results['original|' . self::STORE . '|10']['score'] ?? null);
        self::assertSame(3725, $results['original|' . self::STORE . '|10']['callSeconds'] ?? null);
        self::assertArrayHasKey('original|' . self::STORE . '|11', $results);
        self::assertNull($results['original|' . self::STORE . '|11']['callSeconds'], 'no connected call: no call time');
        self::assertSame([], $this->repo->latestResultsFor($keys, AttemptOwnership::typesFor(InitiatorType::Agent), self::SOMEBODY_ELSE));
    }

    /**
     * Last Order Result: the person's own most recently COMPLETED and evaluated attempt, by completion time (the
     * higher id first in the same second) — never an open, awaiting, cancelled or unevaluated one, never anyone else's.
     */
    public function testTheLastOrderResultIsTheLatestCompletedEvaluatedAttempt(): void
    {
        self::assertNull($this->repo->latestCompletedFor(['AGENT'], self::PERSON), 'nothing completed yet');

        $this->completed(12, 'AGENT', self::PERSON, 70.0);
        $latest = $this->completed(13, 'TRAINEE', self::PERSON, 20.0);
        $this->insert(14, 'AGENT', self::PERSON, 'CANCELLED', 99.0);
        $this->insert(15, 'AGENT', self::PERSON, 'AWAITING', null);
        $this->completed(16, 'AGENT', self::SOMEBODY_ELSE, 50.0);
        // Completed but never evaluated (no Practice Order linked): not a result.
        $this->connection->createCommand()->update('{{%ai_training_attempts}}', ['demo_order_id' => null], ['account_id' => self::STORE, 'source_order_id' => 12])->execute();

        $found = $this->repo->latestCompletedFor(AttemptOwnership::typesFor(InitiatorType::Agent), self::PERSON);
        self::assertSame($latest, $found?->publicId, 'the trainee-era attempt is the same person\'s');
        self::assertSame(50.0, $this->repo->latestCompletedFor(['AGENT'], self::SOMEBODY_ELSE)?->score);

        // Two finished in the same second: the higher id wins (deterministic).
        $same = $this->completed(17, 'AGENT', self::PERSON, 33.0, null, false);
        $this->connection->createCommand()->update('{{%ai_training_attempts}}', ['finished_at' => '2026-12-07 23:00:00'], ['public_id' => [$same, $latest]])->execute();
        self::assertSame($same, $this->repo->latestCompletedFor(AttemptOwnership::typesFor(InitiatorType::Agent), self::PERSON)?->publicId);

        // A store outside the reader's practice scope is skipped, never shown.
        self::assertNull($this->repo->latestCompletedFor(AttemptOwnership::typesFor(InitiatorType::Agent), self::PERSON, static fn(int $store): bool => $store !== self::STORE));
    }

    public function testNoOrdersMeansNoQuery(): void
    {
        self::assertSame([], $this->repo->latestScoresFor([], ['AGENT'], self::PERSON));
    }

    /**
     * @param list<int> $orders
     *
     * @return array<string, float>
     */
    private function scores(array $orders, int $actorId = self::PERSON, InitiatorType $as = InitiatorType::Agent): array
    {
        $keys = [];

        foreach ($orders as $order) {
            $keys[] = ['original', self::STORE, $order];
        }

        return $this->repo->latestScoresFor($keys, AttemptOwnership::typesFor($as), $actorId);
    }

    /** Opened and completed the way the session does it (with its Practice Order linked), each a minute after the one before. */
    private function completed(int $order, string $type, int $actorId, ?float $score, ?int $callSeconds = null, bool $tick = true): string
    {
        $now = $tick ? $this->tick() : (new DateTimeImmutable('2026-12-07 10:00:00', new DateTimeZone('UTC')))->modify('+' . $this->minute . ' minutes');
        $attempt = $this->repo->openOrCreate('original', self::STORE, $order, $type, $actorId, 'Person ' . $actorId, ['items' => []], ['items' => []], $now);
        $this->repo->complete($attempt->id, ['score' => $score, 'demo_order_id' => 1, 'call_seconds' => $callSeconds, 'finished_at' => $now->format('Y-m-d H:i:s')], $now);

        return $attempt->publicId;
    }

    private function insert(int $order, string $type, int $actorId, string $status, ?float $score): void
    {
        $now = $this->tick();
        $attempt = $this->repo->openOrCreate('original', self::STORE, $order, $type, $actorId, 'Person ' . $actorId, ['items' => []], ['items' => []], $now);
        $this->connection->createCommand()->update('{{%ai_training_attempts}}', [
            'status' => $status,
            'score' => $score,
            'finished_at' => $status === 'CANCELLED' ? $now->format('Y-m-d H:i:s') : null,
        ], ['id' => $attempt->id])->execute();
    }

    private function tick(): DateTimeImmutable
    {
        return (new DateTimeImmutable('2026-12-07 10:00:00', new DateTimeZone('UTC')))->modify('+' . ++$this->minute . ' minutes');
    }

    private function cleanup(): void
    {
        $this->connection->createCommand()->delete('{{%ai_training_attempts}}', ['account_id' => self::STORE])->execute();
    }
}
