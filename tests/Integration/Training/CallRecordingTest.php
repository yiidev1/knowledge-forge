<?php

declare(strict_types=1);

namespace App\Tests\Integration\Training;

use App\Tests\Support\IntegrationDb;
use App\Training\Domain\CallRecordingPolicy;
use App\Training\Domain\TrainingAttempt;
use App\Training\Infrastructure\CallRecordingStore;
use App\Training\Infrastructure\DbCallRecordingRepository;
use App\Training\Infrastructure\DbTrainingAttemptRepository;
use Codeception\Test\Unit;
use DateTimeImmutable;
use DateTimeZone;
use Yiisoft\Db\Connection\ConnectionInterface;

use function array_keys;
use function array_map;
use function bin2hex;
use function exec;
use function file_get_contents;
use function is_dir;
use function is_executable;
use function random_bytes;
use function sys_get_temp_dir;

/**
 * Training call recordings on real rows: the per-person sequence (every Nth attempt; agent and trainee roles of one
 * person together; administrators, operation users and Login as User not counted; nothing while off; Call Again and
 * repeats never take a second number; a changed interval never re-decides the past) and the recorded call's parts
 * (applied once, in order) and close. Synthetic rows only; the files go to a temporary directory.
 */
final class CallRecordingTest extends Unit
{
    private const STORE = 987655987;
    private const PERSON = 987650071;
    private const OTHER = 987650072;
    private const ADMIN = 987650073;

    private ConnectionInterface $connection;
    private DbTrainingAttemptRepository $repo;
    private string $dir;
    private int $order = 6100;

    protected function _before(): void
    {
        $this->connection = IntegrationDb::connectOrSkip();

        if (!str_ends_with((string) $this->connection->createCommand('SELECT DATABASE()')->queryScalar(), '_test')) {
            self::markTestSkipped('Writes rows; run with DB_NAME set to a *_test database.');
        }

        $this->repo = new DbTrainingAttemptRepository($this->connection);
        $this->dir = sys_get_temp_dir() . '/kf-recordings-' . bin2hex(random_bytes(4));
        $this->cleanup();
    }

    protected function _after(): void
    {
        if (isset($this->connection)) {
            $this->cleanup();
        }

        if (isset($this->dir) && is_dir($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    public function testEveryFifthStartedAttemptOfAPersonIsRecordedAcrossOrdersStoresAndRoles(): void
    {
        $policy = new CallRecordingPolicy(true, 5);
        $recorded = [];

        // 15 attempts of one person: different orders, both roles (one Order58 user), both providers.
        for ($n = 1; $n <= 15; $n++) {
            $attempt = $this->attempt($n % 2 === 0 ? 'TRAINEE' : 'AGENT', self::PERSON, $n % 3 === 0 ? 'gemini' : 'openai');
            $marked = $this->repo->markCallConnected($attempt->id, $this->at('10:00:00'), 120, null, null, $policy);
            self::assertTrue($marked['ok']);
            if ($marked['recording']) {
                $recorded[] = $n;
            }
        }

        self::assertSame([5, 10, 15], $recorded);
        self::assertSame([5, 10, 15], $this->numbersSelected(self::PERSON));
    }

    public function testCallAgainAndADraftNeverTakeANumberAndTheDecisionIsKept(): void
    {
        $policy = new CallRecordingPolicy(true, 2);
        $this->attempt('AGENT', self::PERSON); // a draft whose call never connected: not counted

        $first = $this->attempt('AGENT', self::PERSON);
        self::assertFalse($this->repo->markCallConnected($first->id, $this->at('10:00:00'), 120, null, null, $policy)['recording']);
        // Call Again on the same attempt (the earlier call ended): no second number, the same decision.
        $this->connection->createCommand()->update('{{%ai_training_attempts}}', ['call_status' => 'ENDED'], ['id' => $first->id])->execute();
        self::assertFalse($this->repo->markCallConnected($first->id, $this->at('10:05:00'), 120, null, null, $policy)['recording']);

        $second = $this->attempt('AGENT', self::PERSON);
        self::assertTrue($this->repo->markCallConnected($second->id, $this->at('10:10:00'), 120, null, null, $policy)['recording'], 'number 2 of interval 2');
        $this->connection->createCommand()->update('{{%ai_training_attempts}}', ['call_status' => 'ENDED'], ['id' => $second->id])->execute();
        self::assertTrue($this->repo->markCallConnected($second->id, $this->at('10:15:00'), 120, null, null, $policy)['recording'], 'Call Again keeps recording');

        self::assertSame([1, 2], $this->numbers(self::PERSON));
        self::assertSame(2, $this->counter(self::PERSON));
    }

    public function testPeopleAreIndependentAndStaffAndLoginAsUserAreNotCounted(): void
    {
        $policy = new CallRecordingPolicy(true, 1);

        $mine = $this->attempt('AGENT', self::PERSON);
        $theirs = $this->attempt('TRAINEE', self::OTHER);
        $admin = $this->attempt('ADMIN', self::ADMIN);
        $asUser = $this->attempt('AGENT', self::PERSON);
        $this->connection->createCommand()->update('{{%ai_training_attempts}}', ['impersonation_session_id' => $this->impersonationSession()], ['id' => $asUser->id])->execute();

        self::assertTrue($this->repo->markCallConnected($mine->id, $this->at('10:00:00'), 120, null, null, $policy)['recording']);
        self::assertTrue($this->repo->markCallConnected($theirs->id, $this->at('10:00:00'), 120, null, null, $policy)['recording']);
        self::assertFalse($this->repo->markCallConnected($admin->id, $this->at('10:00:00'), 120, null, null, $policy)['recording']);
        self::assertFalse($this->repo->markCallConnected($asUser->id, $this->at('10:00:00'), 120, null, null, $policy)['recording']);

        self::assertSame([1], $this->numbers(self::PERSON), 'the Login as User attempt took no number');
        self::assertSame([1], $this->numbers(self::OTHER));
        self::assertSame([], $this->numbers(self::ADMIN));
    }

    public function testOffCountsNothingAndAChangedIntervalNeverRedecidesThePast(): void
    {
        $off = $this->attempt('AGENT', self::PERSON);
        self::assertFalse($this->repo->markCallConnected($off->id, $this->at('10:00:00'), 120, null, null, new CallRecordingPolicy(false, 1))['recording']);
        self::assertSame([], $this->numbers(self::PERSON), 'started while off: never counted, also not later');

        foreach ([3, 3, 3] as $interval) {
            $a = $this->attempt('AGENT', self::PERSON);
            $this->repo->markCallConnected($a->id, $this->at('10:00:00'), 120, null, null, new CallRecordingPolicy(true, $interval));
        }
        // Interval now 2: number 4 is selected; number 3 (selected under 3) stays selected.
        $a = $this->attempt('AGENT', self::PERSON);
        $this->repo->markCallConnected($a->id, $this->at('10:00:00'), 120, null, null, new CallRecordingPolicy(true, 2));

        self::assertSame([3, 4], $this->numbersSelected(self::PERSON));
    }

    public function testPartsAreAppliedOnceAndInOrderAndTheFileIsClosedAsARecording(): void
    {
        $store = new CallRecordingStore($this->dir);
        $recordings = new DbCallRecordingRepository($this->connection, $store);
        $attempt = $this->attempt('AGENT', self::PERSON);
        $now = $this->at('10:00:00');

        $webm = $this->tinyWebm();
        $half = intdiv(strlen($webm), 2);
        [$p0, $p1] = [substr($webm, 0, $half), substr($webm, $half)];

        self::assertSame(['ok' => false, 'next' => 0, 'reason' => 'gap'], $recordings->appendPart($attempt, 1, 1, $p1, 1048576, $now), 'a call starts at part 0');
        self::assertSame(['ok' => true, 'next' => 1, 'reason' => ''], $recordings->appendPart($attempt, 1, 0, $p0, 1048576, $now));
        self::assertSame(['ok' => true, 'next' => 1, 'reason' => 'duplicate'], $recordings->appendPart($attempt, 1, 0, $p0, 1048576, $now), 'a retried part is not written twice');
        self::assertSame(['ok' => false, 'next' => 1, 'reason' => 'gap'], $recordings->appendPart($attempt, 1, 2, $p1, 1048576, $now), 'nothing out of order');
        self::assertSame(['ok' => false, 'next' => 1, 'reason' => 'too_large'], $recordings->appendPart($attempt, 1, 1, $p1, $half, $now), 'the size limit');
        self::assertSame(['ok' => true, 'next' => 2, 'reason' => ''], $recordings->appendPart($attempt, 1, 1, $p1, 1048576, $now));

        [$row] = $recordings->forAttempt($attempt->id);
        $path = $store->pathFor($row->fileName);
        self::assertNotNull($path);
        self::assertSame($webm, file_get_contents($path), 'the parts form the file, byte for byte, in order');

        self::assertSame('available', $recordings->finish($attempt, 1, true, 3, $now));
        self::assertSame('available', $recordings->finish($attempt, 1, true, 3, $now), 'finishing again changes nothing');
        [$done] = $recordings->forAttempt($attempt->id);
        self::assertSame(2, $done->chunks);
        self::assertGreaterThanOrEqual(1, $done->durationSeconds ?? 0);
        self::assertSame(['ok' => false, 'next' => 2, 'reason' => 'finished'], $recordings->appendPart($attempt, 1, 2, $p1, 1048576, $now), 'a closed recording takes no more parts');

        // A second call of the same attempt is its own recording; one whose parts are not audio is marked failed.
        $recordings->appendPart($attempt, 2, 0, 'not audio at all', 1048576, $now);
        self::assertSame('failed', $recordings->finish($attempt, 2, true, 3, $now));
        self::assertSame([1, 2], array_map(static fn($r): int => $r->call, $recordings->forAttempt($attempt->id)));
        self::assertNull($store->pathFor('../../etc/passwd'), 'only names the store builds are ever paths');
    }

    public function testSeveralAttemptsRecordingsAreReadInOneGoInCallOrder(): void
    {
        $recordings = new DbCallRecordingRepository($this->connection, new CallRecordingStore($this->dir));
        $a = $this->attempt('AGENT', self::PERSON);
        $b = $this->attempt('AGENT', self::PERSON);
        $c = $this->attempt('AGENT', self::PERSON);
        $now = $this->at('10:00:00');
        $recordings->appendPart($a, 2, 0, 'second call', 1048576, $now);
        $recordings->appendPart($a, 1, 0, 'first call', 1048576, $now);
        $recordings->appendPart($c, 1, 0, 'other attempt', 1048576, $now);

        $all = $recordings->forAttempts([$a->id, $b->id, $c->id]);
        self::assertSame([$a->id, $c->id], array_keys($all), 'an attempt without recordings is absent');
        self::assertSame([1, 2], array_map(static fn($r): int => $r->call, $all[$a->id]), 'first call first');
        self::assertSame([1], array_map(static fn($r): int => $r->call, $all[$c->id]));
        self::assertSame([], $recordings->forAttempts([]), 'nothing asked: no query');
    }

    public function testARecordingItsPageNeverClosedIsClosedAsPartialAndMadeSeekableOnceStale(): void
    {
        $store = new CallRecordingStore($this->dir);
        $recordings = new DbCallRecordingRepository($this->connection, $store);
        $attempt = $this->attempt('AGENT', self::PERSON);
        $start = $this->at('10:00:00');

        // The page sent its parts, then went away before closing either call (no finish ever arrives).
        $recordings->appendPart($attempt, 1, 0, $this->tinyWebm(), 1048576, $start);
        $recordings->appendPart($attempt, 2, 0, 'not audio at all', 1048576, $start);
        [$audio, $junk] = $recordings->forAttempt($attempt->id);

        $soon = $recordings->closeIfStale($audio, $this->at('10:10:00'));
        self::assertSame('recording', $soon->status, 'within the stale limit it may still be arriving: left alone');
        self::assertNull($soon->finishedAt);

        $late = $this->at('10:16:00');
        $closed = $recordings->closeIfStale($audio, $late);
        self::assertSame('partial', $closed->status, 'closed as partial: its end may be missing');
        self::assertGreaterThanOrEqual(1, $closed->durationSeconds ?? 0, 'made seekable and measured (remuxed)');
        self::assertNotNull($closed->finishedAt);
        self::assertSame('failed', $recordings->closeIfStale($junk, $late)->status, 'nothing usable arrived');

        self::assertEquals($closed, $recordings->closeIfStale($closed, $this->at('11:00:00')), 'closing again changes nothing');
        self::assertSame('partial', $recordings->finish($attempt, 1, true, 3, $late), 'a very late finish does not re-decide it');
        self::assertSame(['ok' => false, 'next' => 1, 'reason' => 'finished'], $recordings->appendPart($attempt, 1, 1, 'late', 1048576, $late), 'nor does a very late part');
    }

    /** A one-second Opus/WebM file made with ffmpeg (as MediaRecorder would produce), or the test is skipped. */
    private function tinyWebm(): string
    {
        if (!is_executable('/usr/bin/ffmpeg')) {
            self::markTestSkipped('ffmpeg is not installed here.');
        }

        $file = sys_get_temp_dir() . '/kf-rec-' . bin2hex(random_bytes(4)) . '.webm';
        exec('/usr/bin/ffmpeg -hide_banner -loglevel error -f lavfi -i "sine=frequency=440:duration=1" -c:a libopus -b:a 32k ' . escapeshellarg($file));
        $bytes = (string) @file_get_contents($file);
        @unlink($file);

        if ($bytes === '') {
            self::markTestSkipped('ffmpeg could not make an Opus file here.');
        }

        return $bytes;
    }

    private function attempt(string $type, int $actorId, string $provider = 'openai'): TrainingAttempt
    {
        return $this->repo->openOrCreate('original', self::STORE, $this->order++, $type, $actorId, 'Person ' . $actorId, ['items' => []], ['items' => []], $this->at('09:00:00'), [$type], $provider);
    }

    /** @return list<int> the person's recording numbers, in order */
    private function numbers(int $actorId): array
    {
        return array_map('intval', $this->connection->createCommand('SELECT recording_seq FROM {{%ai_training_attempts}} WHERE account_id = :s AND actor_id = :a AND recording_seq IS NOT NULL ORDER BY recording_seq', [':s' => self::STORE, ':a' => $actorId])->queryColumn());
    }

    /** @return list<int> the person's selected numbers */
    private function numbersSelected(int $actorId): array
    {
        return array_map('intval', $this->connection->createCommand('SELECT recording_seq FROM {{%ai_training_attempts}} WHERE account_id = :s AND actor_id = :a AND recording_selected = 1 ORDER BY recording_seq', [':s' => self::STORE, ':a' => $actorId])->queryColumn());
    }

    private function counter(int $actorId): int
    {
        return (int) $this->connection->createCommand('SELECT last_seq FROM {{%ai_training_recording_counters}} WHERE person_key = :k', [':k' => CallRecordingPolicy::personKey($actorId)])->queryScalar();
    }

    private function impersonationSession(): int
    {
        $now = '2026-12-10 09:00:00';
        $this->connection->createCommand()->insert('{{%impersonation_sessions}}', [
            'public_id' => bin2hex(random_bytes(16)), 'admin_user_id' => self::ADMIN, 'admin_username' => 'test-admin', 'target_admin_id' => self::PERSON,
            'target_username' => 'test-agent', 'target_user_type' => 'agent', 'target_status' => 'Active', 'started_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        return (int) $this->connection->getLastInsertID();
    }

    private function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-10 ' . $time, new DateTimeZone('UTC'));
    }

    private function cleanup(): void
    {
        $this->connection->createCommand()->delete('{{%ai_training_attempts}}', ['account_id' => self::STORE])->execute();
        $this->connection->createCommand()->delete('{{%ai_training_recording_counters}}', ['person_key' => [CallRecordingPolicy::personKey(self::PERSON), CallRecordingPolicy::personKey(self::OTHER), CallRecordingPolicy::personKey(self::ADMIN)]])->execute();
        $this->connection->createCommand()->delete('{{%impersonation_sessions}}', ['admin_user_id' => self::ADMIN])->execute();
    }
}
