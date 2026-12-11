<?php

declare(strict_types=1);

namespace App\Training\Domain;

use App\Shared\Infrastructure\Db\DbDateTime;
use DateTimeImmutable;

use function in_array;

/**
 * One recorded call of a training attempt selected for recording (Call Again adds another): the private file's name
 * and what arrived of it. The audio itself is a file under AI_TRAINING_RECORDING_DIR, never in the database.
 */
final readonly class CallRecording
{
    public const RECORDING = 'recording';
    public const AVAILABLE = 'available';
    public const PARTIAL = 'partial';
    public const FAILED = 'failed';

    /** A recording still "arriving" this long after its last part was a call that ended without closing it. */
    public const STALE_SECONDS = 900;

    public function __construct(
        public int $id,
        public string $publicId,
        public int $attemptId,
        public int $call,
        public string $status,
        public string $fileName,
        public string $mime,
        public int $bytes,
        public int $chunks,
        public ?int $durationSeconds,
        public string $aiProvider,
        public DateTimeImmutable $startedAt,
        public ?DateTimeImmutable $finishedAt,
        public DateTimeImmutable $updatedAt,
    ) {}

    /** @param array<array-key, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            publicId: (string) $row['public_id'],
            attemptId: (int) $row['attempt_id'],
            call: (int) $row['call_no'],
            status: (string) $row['status'],
            fileName: (string) $row['file_name'],
            mime: (string) $row['mime'],
            bytes: (int) $row['bytes'],
            chunks: (int) $row['chunks'],
            durationSeconds: isset($row['duration_seconds']) ? (int) $row['duration_seconds'] : null,
            aiProvider: (string) $row['ai_provider'],
            startedAt: DbDateTime::parse((string) $row['started_at']),
            finishedAt: DbDateTime::parseNullable(isset($row['finished_at']) ? (string) $row['finished_at'] : null),
            updatedAt: DbDateTime::parse((string) $row['updated_at']),
        );
    }

    /**
     * The status as people should read it now: a recording still "arriving" long after its call must have ended
     * (the page was closed, the connection dropped) is partial if anything arrived, failed if nothing did.
     */
    public function effectiveStatus(DateTimeImmutable $now, int $staleSeconds): string
    {
        if ($this->status !== self::RECORDING || $now->getTimestamp() - $this->updatedAt->getTimestamp() < $staleSeconds) {
            return $this->status;
        }

        return $this->bytes > 0 ? self::PARTIAL : self::FAILED;
    }

    /** Whether there is audio to play (finished, or the part that arrived). */
    public function playable(DateTimeImmutable $now, int $staleSeconds): bool
    {
        return $this->bytes > 0 && in_array($this->effectiveStatus($now, $staleSeconds), [self::AVAILABLE, self::PARTIAL], true);
    }
}
