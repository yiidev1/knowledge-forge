<?php

declare(strict_types=1);

namespace App\Tests\Integration\Training;

use App\Tests\Support\IntegrationDb;
use App\Training\Domain\TrainingAttempt;
use App\Training\Infrastructure\DbTrainingAttemptRepository;
use Codeception\Test\Unit;
use DateTimeImmutable;
use DateTimeZone;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Query\Query;

use function array_column;
use function gmdate;
use function str_ends_with;

/**
 * The training lifecycle as the database records it — verified on rows, not labels:
 *
 *   draft (Start Training, no call) → started (first call connected: counted and numbered once) →
 *   awaiting (call over, no matched order) → completed (a result) — or cancelled by the trainee.
 *
 * A draft is resumable but is neither an attempt nor a result; Call Again never adds an attempt; a completed
 * attempt is never reopened; one person never holds two open sessions on one order; other people are
 * independent. Synthetic rows only.
 */
final class TrainingLifecycleTest extends Unit
{
    private const STORE = 987655986;
    private const ORDER = 4242;
    private const ME = 987650061;
    private const OTHER = 987650062;
    private const KEY = 'original|987655986|4242';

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

    public function testADraftIsResumableButNeitherAnAttemptNorAResult(): void
    {
        $first = $this->start(self::ME);
        $again = $this->start(self::ME);

        self::assertSame($first->id, $again->id, 'Start Training again resumes the same session');
        self::assertSame(1, $this->rows(self::ME), 'one row, however often Start Training is pressed');
        self::assertSame('READY', $first->stage());
        self::assertFalse($first->isStarted());
        self::assertSame(['results' => 0, 'attempts' => 0], $this->counts(), 'a draft is not counted');
        self::assertSame([], $this->history(), 'a draft is not in the results history');
        self::assertSame(['stage' => 'READY', 'results' => 0, 'last' => null], $this->state(self::ME), 'the listing offers Resume Training');
    }

    public function testTheFirstConnectedCallStartsTheAttemptOnceAndCallAgainAddsNothing(): void
    {
        $a = $this->start(self::ME);
        self::assertSame(['ok' => true, 'call' => 1, 'reason' => '', 'recording' => false], $this->repo->markCallConnected($a->id, $this->at('10:05:00')));
        $started = $this->repo->find($a->publicId);
        self::assertNotNull($started);
        self::assertSame('IN_PROGRESS', $started->stage($this->at('10:05:30')));
        self::assertSame('2026-12-08 10:05:00', $started->callStartedAt?->format('Y-m-d H:i:s'));

        // The call ends (call-done), then Call Again.
        $this->repo->recordCallEnd($a->id, 1, 120, [['role' => 'customer', 'text' => 'Hi, one egg roll please.']], 'manual', $this->at('10:07:00'));
        self::assertSame('AWAITING', $this->repo->find($a->publicId)?->stage($this->at('10:07:30')));
        self::assertSame(2, $this->repo->markCallConnected($a->id, $this->at('10:09:00'))['call']);

        $after = $this->repo->find($a->publicId);
        self::assertNotNull($after);
        self::assertSame('2026-12-08 10:05:00', $after->callStartedAt?->format('Y-m-d H:i:s'), 'the start time is the FIRST call\'s');
        self::assertSame(2, (int) ($after->state['connects'] ?? 0), 'both calls counted on the same attempt');
        self::assertSame(1, $this->rows(self::ME), 'Call Again never creates another attempt');
        self::assertSame(['results' => 0, 'attempts' => 1], $this->counts());
        self::assertCount(1, $this->history());
        self::assertSame('IN_PROGRESS', $this->state(self::ME)['stage'] ?? null);
    }

    public function testACompletedAttemptIsAResultAndIsNeverReopened(): void
    {
        $a = $this->start(self::ME);
        $this->repo->markCallConnected($a->id, $this->at('10:05:00'));
        self::assertTrue($this->repo->complete($a->id, ['score' => 81.5, 'finished_at' => '2026-12-08 10:20:00'], $this->at('10:20:00')));
        self::assertFalse($this->repo->complete($a->id, ['score' => 10.0], $this->at('10:21:00')), 'a second completion never re-scores it');
        self::assertSame('closed', $this->repo->markCallConnected($a->id, $this->at('10:22:00'))['reason'], 'no more calls on a completed attempt');

        $next = $this->start(self::ME);
        self::assertNotSame($a->id, $next->id, 'Start New Training creates a NEW attempt');
        self::assertSame(81.5, $this->repo->find($a->publicId)?->score, 'the completed result is untouched');
        self::assertSame(['results' => 1, 'attempts' => 1], $this->counts(), 'the new draft adds neither');
        self::assertSame(['stage' => 'READY', 'results' => 1, 'last' => 'COMPLETED'], $this->state(self::ME), 'Resume Training, with one result');
    }

    public function testCancellingADraftLeavesNoTraceButACancelledStartedAttemptStaysInTheHistory(): void
    {
        $draft = $this->start(self::ME);
        $this->repo->update($draft->id, ['status' => 'CANCELLED', 'finished_at' => '2026-12-08 10:01:00'], $this->at('10:01:00'));
        self::assertSame(['results' => 0, 'attempts' => 0], $this->counts(), 'a draft cancelled before its first call is not an attempt');
        self::assertSame([], $this->history());
        self::assertArrayNotHasKey(self::KEY, $this->repo->trainingStatesFor([['original', self::STORE, self::ORDER]], 'ADMIN', self::ME));

        $started = $this->start(self::ME);
        self::assertNotSame($draft->id, $started->id);
        $this->repo->markCallConnected($started->id, $this->at('10:05:00'));
        $this->repo->update($started->id, ['status' => 'CANCELLED', 'call_status' => 'ENDED'], $this->at('10:06:00'));
        $history = $this->history();
        self::assertCount(1, $history, 'the started attempt stays in the history');
        self::assertSame('CANCELLED', $history[0]->stage());
        self::assertSame(['results' => 0, 'attempts' => 1], $this->counts(), 'a cancelled attempt is history, never a result');
        // The listing's short label: no open session, the newest outcome is a cancellation after a call.
        self::assertSame(['stage' => null, 'results' => 0, 'last' => 'CANCELLED'], $this->state(self::ME));
    }

    /** The database itself refuses a second open session for one person and order (what a race would do). */
    public function testTheDatabaseAllowsOneOpenSessionPerPersonAndOrder(): void
    {
        $this->start(self::ME);
        $thrown = false;

        try {
            $this->connection->createCommand()->insert('{{%ai_training_attempts}}', [
                'public_id' => 'ffffffffffffffffffffffffffffffff', 'source' => 'original', 'account_id' => self::STORE,
                'source_order_id' => self::ORDER, 'actor_type' => 'ADMIN', 'actor_id' => self::ME, 'status' => 'AWAITING',
                'expected_json' => '{}', 'scenario_json' => '{}', 'state_json' => '{}', 'transcript_json' => '[]',
                'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s'),
            ])->execute();
        } catch (IntegrityException) {
            $thrown = true;
        }

        self::assertTrue($thrown, 'UNIQUE (person, order, open slot) rejects the duplicate');
        self::assertSame(1, $this->rows(self::ME));
    }

    public function testAnotherPersonTrainsTheSameOrderIndependently(): void
    {
        $mine = $this->start(self::ME);
        $theirs = $this->start(self::OTHER);
        self::assertNotSame($mine->id, $theirs->id);
        $this->repo->markCallConnected($theirs->id, $this->at('10:05:00'));
        $this->repo->complete($theirs->id, ['score' => 70.0], $this->at('10:30:00'));

        self::assertSame(['stage' => 'READY', 'results' => 0, 'last' => null], $this->state(self::ME), 'their result is not mine');
        self::assertSame(['stage' => null, 'results' => 1, 'last' => 'COMPLETED'], $this->state(self::OTHER));
        self::assertSame(['results' => 1, 'attempts' => 1], $this->counts(), 'staff see everyone\'s results');
    }

    /** One Order58 account, agent and trainee: the open session is resumed whichever type opened it. */
    public function testTheSamePersonResumesAcrossTheirRoles(): void
    {
        $asTrainee = $this->repo->openOrCreate('original', self::STORE, self::ORDER, 'TRAINEE', self::ME, 'Me', ['items' => []], ['items' => []], $this->at('10:00:00'), ['AGENT', 'TRAINEE']);
        $asAgent = $this->repo->openOrCreate('original', self::STORE, self::ORDER, 'AGENT', self::ME, 'Me', ['items' => []], ['items' => []], $this->at('10:01:00'), ['AGENT', 'TRAINEE']);

        self::assertSame($asTrainee->id, $asAgent->id);
        self::assertSame('TRAINEE', $asAgent->actorType, 'the stored type is left as it was');
    }

    /**
     * A crashed / closed / offline browser: the call stops beating. It is then shown and treated as
     * disconnected — never "In progress" forever — and closed on the next touch, its saved words kept, the
     * attempt left OPEN with its first start time and connection count, so Call Again simply works.
     */
    public function testACallThatStopsBeatingIsClosedAsDisconnectedAndTheAttemptStaysResumable(): void
    {
        $a = $this->start(self::ME);
        $this->repo->markCallConnected($a->id, $this->at('10:00:00'), 60);
        self::assertTrue($this->repo->heartbeat($a->id, 1, [['role' => 'customer', 'text' => 'Hello, I want a pickup order.']], $this->at('10:00:20')));
        self::assertTrue($this->repo->heartbeat($a->id, 1, [['role' => 'customer', 'text' => 'Hello, I want a pickup order.'], ['role' => 'agent', 'text' => 'Sure, what would you like?']], $this->at('10:00:40')));

        // Heard from 20 s ago: genuinely live — never touched.
        self::assertFalse($this->repo->settleStaleCall($a->id, $this->at('10:01:00'), 60));
        self::assertSame('IN_PROGRESS', $this->state(self::ME, $this->at('10:01:00'), 60)['stage'] ?? null);
        self::assertTrue($this->repo->callBlocked($this->found($a), $this->at('10:01:00'), 60, null), 'a second window may not start a second call');

        // The browser died after 10:00:40. Two minutes later the call is disconnected — shown, then closed.
        self::assertSame('AWAITING', $this->state(self::ME, $this->at('10:03:00'), 60)['stage'] ?? null);
        self::assertFalse($this->repo->callBlocked($this->found($a), $this->at('10:03:00'), 60, null));
        self::assertTrue($this->repo->settleStaleCall($a->id, $this->at('10:03:00'), 60));
        $after = $this->found($a);
        self::assertSame(['OPEN', 'ENDED', 'disconnected'], [$after->status, $after->callStatus, (string) (new Query($this->connection))->select('call_end_reason')->from('{{%ai_training_attempts}}')->where(['id' => $a->id])->scalar()]);
        self::assertSame('2026-12-08 10:00:40', (string) (new Query($this->connection))->select('call_ended_at')->from('{{%ai_training_attempts}}')->where(['id' => $a->id])->scalar(), 'ended at its last sign of life, not invented');
        self::assertSame('2026-12-08 10:00:00', $after->callStartedAt?->format('Y-m-d H:i:s'), 'the start time is untouched');
        self::assertSame(['Hello, I want a pickup order.', 'Sure, what would you like?'], array_column($after->transcript, 'text'), 'the saved conversation is kept');
        self::assertSame(1, (int) ($after->state['connects'] ?? 0));
        self::assertSame(1, $this->rows(self::ME), 'no new attempt');

        // Call Again: the next number, the same attempt.
        self::assertSame(['ok' => true, 'call' => 2, 'reason' => '', 'recording' => false], $this->repo->markCallConnected($a->id, $this->at('10:04:00'), 60));
        self::assertSame('2026-12-08 10:00:00', $this->found($a)->callStartedAt?->format('Y-m-d H:i:s'));
    }

    /** An older call's late events (a delayed call-done, a stray heartbeat) never end or feed a newer call. */
    public function testLateEventsFromAnOlderCallNeverAffectTheNewOne(): void
    {
        $a = $this->start(self::ME);
        $this->repo->markCallConnected($a->id, $this->at('10:00:00'), 60);
        $this->repo->heartbeat($a->id, 1, [['role' => 'customer', 'text' => 'One egg roll.']], $this->at('10:00:20'));
        // The same window replaces its own call (its call-done has not arrived): allowed, numbered 2.
        self::assertSame(2, $this->repo->markCallConnected($a->id, $this->at('10:00:30'), 60, 1)['call']);

        self::assertFalse($this->repo->heartbeat($a->id, 1, [], $this->at('10:00:35')), 'a heartbeat of call 1 is refused');
        $this->repo->recordCallEnd($a->id, 1, 25, [['role' => 'customer', 'text' => 'One egg roll.'], ['role' => 'customer', 'text' => 'Thanks, bye.']], 'manual', $this->at('10:00:40'));
        $now = $this->found($a);
        self::assertSame('IN_CALL', $now->callStatus, 'call 1\'s late call-done does not end call 2');
        self::assertSame(['One egg roll.', 'Thanks, bye.'], array_column($now->transcript, 'text'), 'its words are added once (no duplicate of the saved line)');
        self::assertSame(25, $now->callSeconds);

        $this->repo->recordCallEnd($a->id, 2, 10, [['role' => 'agent', 'text' => 'Anything else?']], 'manual', $this->at('10:00:50'));
        self::assertSame('ENDED', $this->found($a)->callStatus, 'call 2\'s own call-done ends it');
    }

    private function found(TrainingAttempt $a): TrainingAttempt
    {
        return $this->repo->find($a->publicId) ?? self::fail('attempt vanished');
    }

    private function start(int $actorId): TrainingAttempt
    {
        return $this->repo->openOrCreate('original', self::STORE, self::ORDER, 'ADMIN', $actorId, 'Person ' . $actorId, ['items' => []], ['items' => []], $this->at('10:00:00'), ['ADMIN']);
    }

    /** @return array{results: int, attempts: int} */
    private function counts(): array
    {
        return $this->repo->countsFor([['original', self::STORE, self::ORDER]])[self::KEY] ?? ['results' => 0, 'attempts' => 0];
    }

    /** @return array{stage: ?string, results: int}|null */
    private function state(int $actorId, ?DateTimeImmutable $now = null, int $stale = 120): ?array
    {
        return $this->repo->trainingStatesFor([['original', self::STORE, self::ORDER]], ['ADMIN'], $actorId, $now ?? $this->at('10:10:00'), $stale)[self::KEY] ?? null;
    }

    /** @return list<TrainingAttempt> */
    private function history(): array
    {
        return $this->repo->forOrder('original', self::STORE, self::ORDER);
    }

    private function rows(int $actorId): int
    {
        return (int) (new Query($this->connection))->from('{{%ai_training_attempts}}')
            ->where(['account_id' => self::STORE, 'source_order_id' => self::ORDER, 'actor_id' => $actorId])->count();
    }

    private function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-08 ' . $time, new DateTimeZone('UTC'));
    }

    private function cleanup(): void
    {
        $this->connection->createCommand()->delete('{{%ai_training_attempts}}', ['account_id' => self::STORE])->execute();
    }
}
