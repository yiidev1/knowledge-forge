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
use Yiisoft\Db\Query\Query;

use function array_map;
use function sort;
use function str_ends_with;

/**
 * A trainee becomes an agent on the same Order58 account: their trainee-era attempts are still theirs to
 * read, still recorded as TRAINEE, and never visible to anybody else.
 */
final class AttemptOwnershipHistoryTest extends Unit
{
    private const STORE = 987655979;
    private const ORDER = 15275399;
    private const PERSON = 987655970;
    private const SOMEBODY_ELSE = 987655971;

    private ConnectionInterface $connection;
    private DbTrainingAttemptRepository $repo;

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

    public function testTheSameAccountSeesBothRolesAttemptsAndNobodyElses(): void
    {
        $asTrainee = $this->attempt('TRAINEE', self::PERSON);
        $asAgent = $this->attempt('AGENT', self::PERSON);
        $theirs = $this->attempt('AGENT', self::SOMEBODY_ELSE);

        foreach ([InitiatorType::Agent, InitiatorType::Trainee] as $nowActingAs) {
            $mine = $this->repo->forOrder('case', self::STORE, self::ORDER, AttemptOwnership::typesFor($nowActingAs), self::PERSON);
            $ids = array_map(static fn($a): string => $a->publicId, $mine);
            sort($ids);
            $expected = [$asTrainee, $asAgent];
            sort($expected);

            self::assertSame($expected, $ids, $nowActingAs->value . ' sees both of their own attempts');
            self::assertNotContains($theirs, $ids, 'never another account\'s attempt');
        }

        $counts = $this->repo->countsFor([['case', self::STORE, self::ORDER]], AttemptOwnership::typesFor(InitiatorType::Agent), self::PERSON);
        self::assertSame(['results' => 0, 'attempts' => 2], $counts['case|' . self::STORE . '|' . self::ORDER] ?? null);
    }

    /** Reading across roles never rewrites history: each attempt keeps the type it was made under. */
    public function testHistoricalActorTypesArePreserved(): void
    {
        $asTrainee = $this->attempt('TRAINEE', self::PERSON);
        $this->repo->forOrder('case', self::STORE, self::ORDER, AttemptOwnership::typesFor(InitiatorType::Agent), self::PERSON);

        self::assertSame('TRAINEE', (string) (new Query($this->connection))
            ->select('actor_type')->from('{{%ai_training_attempts}}')->where(['public_id' => $asTrainee])->scalar());
        self::assertSame('TRAINEE', $this->repo->find($asTrainee)?->actorType);
    }

    private function attempt(string $type, int $actorId): string
    {
        $now = new DateTimeImmutable('2026-12-07 10:00:00', new DateTimeZone('UTC'));

        $attempt = $this->repo->openOrCreate('case', self::STORE, self::ORDER, $type, $actorId, 'Person ' . $actorId, ['items' => []], ['items' => []], $now);
        // A counted attempt: its first call connected (a draft is not history — see TrainingLifecycleTest).
        $this->repo->markCallConnected($attempt->id, $now);

        return $attempt->publicId;
    }

    private function cleanup(): void
    {
        $this->connection->createCommand()->delete('{{%ai_training_attempts}}', ['account_id' => self::STORE])->execute();
    }
}
