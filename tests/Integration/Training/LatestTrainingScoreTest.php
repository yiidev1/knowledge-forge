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

    /** Opened and completed the way the session does it, each a minute after the one before. */
    private function completed(int $order, string $type, int $actorId, ?float $score): void
    {
        $now = $this->tick();
        $attempt = $this->repo->openOrCreate('original', self::STORE, $order, $type, $actorId, 'Person ' . $actorId, ['items' => []], ['items' => []], $now);
        $this->repo->complete($attempt->id, ['score' => $score, 'finished_at' => $now->format('Y-m-d H:i:s')], $now);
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
