<?php

declare(strict_types=1);

namespace App\Training\Infrastructure;

use App\Shared\Infrastructure\Db\DbDateTime;
use App\Training\Domain\CallRecording;
use App\Training\Domain\TrainingAttempt;
use DateTimeImmutable;
use Yiisoft\Db\Connection\ConnectionInterface;

use function array_map;
use function bin2hex;
use function implode;
use function is_array;
use function max;
use function random_bytes;
use function strlen;

/**
 * The recorded calls of training attempts selected for recording ({@see \App\Training\Domain\CallRecordingPolicy}):
 * one row per call, the audio itself a private file ({@see CallRecordingStore}).
 *
 * Parts arrive in order and each is applied once: the row is locked while a part is appended, a part already applied
 * (a retry) is acknowledged without writing it again, and a part after a gap is refused with the number expected
 * next — so a slow network, a retry or two tabs never duplicate or reorder audio.
 */
final readonly class DbCallRecordingRepository
{
    private const TABLE = '{{%ai_training_call_recordings}}';

    public function __construct(
        private ConnectionInterface $connection,
        private CallRecordingStore $store,
    ) {}

    /**
     * @return array{ok: bool, next: int, reason: string} `next`: the part expected next
     */
    public function appendPart(TrainingAttempt $attempt, int $call, int $part, string $bytes, int $maxBytes, DateTimeImmutable $now): array
    {
        /** @var array{ok: bool, next: int, reason: string} */
        return $this->connection->transaction(function (ConnectionInterface $db) use ($attempt, $call, $part, $bytes, $maxBytes, $now): array {
            $row = $this->locked($db, $attempt->id, $call);

            if ($row === null) {
                if ($part !== 0) {
                    return ['ok' => false, 'next' => 0, 'reason' => 'gap'];
                }

                $db->createCommand()->insert(self::TABLE, [
                    'public_id' => bin2hex(random_bytes(16)),
                    'attempt_id' => $attempt->id,
                    'call_no' => $call,
                    'status' => CallRecording::RECORDING,
                    'file_name' => CallRecordingStore::fileNameFor($now, $attempt->publicId, $call),
                    'mime' => 'audio/webm',
                    'bytes' => 0,
                    'chunks' => 0,
                    'ai_provider' => $attempt->aiProvider,
                    'started_at' => DbDateTime::format($now),
                    'created_at' => DbDateTime::format($now),
                    'updated_at' => DbDateTime::format($now),
                ])->execute();
                $row = $this->locked($db, $attempt->id, $call);

                if ($row === null) {
                    return ['ok' => false, 'next' => 0, 'reason' => 'storage'];
                }
            }

            if ($row->status !== CallRecording::RECORDING) {
                return ['ok' => false, 'next' => $row->chunks, 'reason' => 'finished'];
            }

            if ($part < $row->chunks) {
                return ['ok' => true, 'next' => $row->chunks, 'reason' => 'duplicate'];
            }

            if ($part > $row->chunks) {
                return ['ok' => false, 'next' => $row->chunks, 'reason' => 'gap'];
            }

            if ($row->bytes + strlen($bytes) > $maxBytes) {
                return ['ok' => false, 'next' => $row->chunks, 'reason' => 'too_large'];
            }

            if (!$this->store->append($row->fileName, $bytes)) {
                return ['ok' => false, 'next' => $row->chunks, 'reason' => 'storage'];
            }

            $db->createCommand()->update(self::TABLE, [
                'bytes' => $row->bytes + strlen($bytes),
                'chunks' => $row->chunks + 1,
                'updated_at' => DbDateTime::format($now),
            ], ['id' => $row->id])->execute();

            return ['ok' => true, 'next' => $row->chunks + 1, 'reason' => ''];
        });
    }

    /**
     * The call is over: the file is checked (and made seekable) and the recording is marked available — or partial
     * when the page could not send its last part, failed when nothing usable arrived. Repeating it changes nothing.
     *
     * @return string|null the status, or null when this call has no recording
     */
    public function finish(TrainingAttempt $attempt, int $call, bool $complete, ?int $clientSeconds, DateTimeImmutable $now): ?string
    {
        return $this->close($attempt->id, $call, $complete, $clientSeconds, $now, false);
    }

    /**
     * A recording its page never closed (the tab was closed, or left before its last part was answered) is closed
     * here once it is stale ({@see CallRecording::STALE_SECONDS}), as finish() closes an incomplete one: the file is
     * made seekable and measured, and it becomes partial — or failed when nothing usable arrived. Called when an
     * administrator opens or plays it; any other recording is returned unchanged. Safe to repeat.
     */
    public function closeIfStale(CallRecording $recording, DateTimeImmutable $now): CallRecording
    {
        if ($recording->effectiveStatus($now, CallRecording::STALE_SECONDS) === $recording->status) {
            return $recording;
        }

        $this->close($recording->attemptId, $recording->call, false, null, $now, true);

        return $this->findByPublicId($recording->publicId) ?? $recording;
    }

    /** @return string|null the status, or null when this call has no recording */
    private function close(int $attemptId, int $call, bool $complete, ?int $clientSeconds, DateTimeImmutable $now, bool $onlyIfStale): ?string
    {
        /** @var string|null */
        return $this->connection->transaction(function (ConnectionInterface $db) use ($attemptId, $call, $complete, $clientSeconds, $now, $onlyIfStale): ?string {
            $row = $this->locked($db, $attemptId, $call);

            if ($row === null) {
                return null;
            }

            if ($row->status !== CallRecording::RECORDING) {
                return $row->status;
            }

            // A part arrived meanwhile: the page is still sending, so it is not closed from here.
            if ($onlyIfStale && $row->effectiveStatus($now, CallRecording::STALE_SECONDS) === CallRecording::RECORDING) {
                return $row->status;
            }

            $seconds = $row->bytes > 0 ? $this->store->finalise($row->fileName) : null;
            $status = $seconds === null ? CallRecording::FAILED : ($complete ? CallRecording::AVAILABLE : CallRecording::PARTIAL);
            $duration = $seconds !== null && $seconds > 0 ? $seconds : ($clientSeconds !== null && $clientSeconds > 0 ? $clientSeconds : null);

            $db->createCommand()->update(self::TABLE, [
                'status' => $status,
                'duration_seconds' => $status === CallRecording::FAILED ? null : $duration,
                'finished_at' => DbDateTime::format($now),
                'updated_at' => DbDateTime::format($now),
            ], ['id' => $row->id])->execute();

            return $status;
        });
    }

    /** @return list<CallRecording> the attempt's recorded calls, first call first */
    public function forAttempt(int $attemptId): array
    {
        $rows = $this->connection->createCommand('SELECT * FROM ' . self::TABLE . ' WHERE attempt_id = :a ORDER BY call_no', [':a' => $attemptId])->queryAll();

        return array_map(static fn(array $r): CallRecording => CallRecording::fromRow($r), $rows);
    }

    /**
     * The recorded calls of several attempts in ONE query (an order's results list): attempt id => its calls, first
     * call first. Attempts without recordings are simply absent.
     *
     * @param list<int> $attemptIds
     * @return array<int, list<CallRecording>>
     */
    public function forAttempts(array $attemptIds): array
    {
        if ($attemptIds === []) {
            return [];
        }

        $ids = implode(',', array_map('intval', $attemptIds));
        $rows = $this->connection->createCommand('SELECT * FROM ' . self::TABLE . ' WHERE attempt_id IN (' . $ids . ') ORDER BY attempt_id, call_no')->queryAll();
        $out = [];

        foreach ($rows as $row) {
            $recording = CallRecording::fromRow($row);
            $out[$recording->attemptId][] = $recording;
        }

        return $out;
    }

    public function findByPublicId(string $publicId): ?CallRecording
    {
        $row = $this->connection->createCommand('SELECT * FROM ' . self::TABLE . ' WHERE public_id = :p', [':p' => $publicId])->queryOne();

        return is_array($row) ? CallRecording::fromRow($row) : null;
    }

    /** @return list<CallRecording> recordings started before this moment (for the retention clean-up) */
    public function startedBefore(DateTimeImmutable $before, int $limit = 500): array
    {
        $rows = $this->connection->createCommand(
            'SELECT * FROM ' . self::TABLE . ' WHERE started_at < :b ORDER BY id LIMIT ' . max(1, $limit),
            [':b' => DbDateTime::format($before)],
        )->queryAll();

        return array_map(static fn(array $r): CallRecording => CallRecording::fromRow($r), $rows);
    }

    /** Deletes a recording: its file, then its row. */
    public function delete(CallRecording $recording): bool
    {
        if (!$this->store->delete($recording->fileName)) {
            return false;
        }

        $this->connection->createCommand()->delete(self::TABLE, ['id' => $recording->id])->execute();

        return true;
    }

    private function locked(ConnectionInterface $db, int $attemptId, int $call): ?CallRecording
    {
        $row = $db->createCommand(
            'SELECT * FROM ' . self::TABLE . ' WHERE attempt_id = :a AND call_no = :c FOR UPDATE',
            [':a' => $attemptId, ':c' => $call],
        )->queryOne();

        return is_array($row) ? CallRecording::fromRow($row) : null;
    }
}
