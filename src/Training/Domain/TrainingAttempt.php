<?php

declare(strict_types=1);

namespace App\Training\Domain;

use App\Shared\Infrastructure\Db\DbDateTime;
use DateTimeImmutable;

use function is_array;
use function is_string;
use function json_decode;

/** One AI training attempt, as read from `ai_training_attempts`. The JSON columns stay server-side. */
final readonly class TrainingAttempt
{
    /**
     * @param array<array-key, mixed> $expected
     * @param array<array-key, mixed> $scenario
     * @param array<array-key, mixed> $state
     * @param list<mixed> $transcript each {role, text}
     * @param array<array-key, mixed>|null $result
     */
    public function __construct(
        public int $id,
        public string $publicId,
        public OrderSource $source,
        public int $accountId,
        public int $sourceOrderId,
        public string $actorType,
        public int $actorId,
        public string $actorName,
        public string $status,
        public string $callStatus,
        public array $expected,
        public array $scenario,
        public array $state,
        public array $transcript,
        public ?int $callSeconds,
        public ?int $practiceAttemptId,
        public ?int $demoOrderId,
        public ?float $score,
        public ?array $result,
        public ?string $failureReason,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $finishedAt,
    ) {}

    /** @param array<array-key, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            publicId: (string) $row['public_id'],
            source: OrderSource::from((string) $row['source']),
            accountId: (int) $row['account_id'],
            sourceOrderId: (int) $row['source_order_id'],
            actorType: (string) $row['actor_type'],
            actorId: (int) $row['actor_id'],
            actorName: (string) ($row['actor_name'] ?? ''),
            status: (string) $row['status'],
            callStatus: (string) $row['call_status'],
            expected: self::decode($row['expected_json'] ?? null),
            scenario: self::decode($row['scenario_json'] ?? null),
            state: self::decode($row['state_json'] ?? null),
            transcript: array_values(array_filter(self::decode($row['transcript_json'] ?? null), 'is_array')),
            callSeconds: isset($row['call_seconds']) ? (int) $row['call_seconds'] : null,
            practiceAttemptId: isset($row['practice_attempt_id']) ? (int) $row['practice_attempt_id'] : null,
            demoOrderId: isset($row['demo_order_id']) ? (int) $row['demo_order_id'] : null,
            score: isset($row['score']) ? (float) $row['score'] : null,
            result: isset($row['result_json']) ? self::decode($row['result_json']) : null,
            failureReason: isset($row['failure_reason']) ? (string) $row['failure_reason'] : null,
            createdAt: DbDateTime::parse((string) $row['created_at']),
            finishedAt: DbDateTime::parseNullable(isset($row['finished_at']) ? (string) $row['finished_at'] : null),
        );
    }

    public function isOpen(): bool
    {
        return $this->status === 'OPEN' || $this->status === 'AWAITING';
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'OPEN' => 'In progress',
            'AWAITING' => 'Awaiting Practice Order',
            'COMPLETED' => 'Completed',
            default => 'Cancelled',
        };
    }

    /** @return array<array-key, mixed> */
    private static function decode(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : null;

        return is_array($decoded) ? $decoded : [];
    }
}
