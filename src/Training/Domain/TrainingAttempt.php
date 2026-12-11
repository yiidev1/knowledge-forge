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
        public ?DateTimeImmutable $callStartedAt = null,
        public ?DateTimeImmutable $updatedAt = null,
        /** The AI voice provider this attempt uses ('openai' | 'gemini'), fixed once its call has connected. */
        public string $aiProvider = 'openai',
        /** The model it was created with; null on attempts made before this was recorded ("not recorded"). */
        public ?string $aiModel = null,
        public ?string $aiVoice = null,
        /** Its number in its person's recording sequence (null = not counted), and whether it is recorded. */
        public ?int $recordingSeq = null,
        public bool $recordingSelected = false,
        /** Set when the attempt was made under Login as User (an administrator acting as the person). */
        public ?int $impersonationSessionId = null,
    ) {}

    /** Seconds without a heartbeat after which a live call is taken as disconnected (the default setting). */
    public const CALL_STALE_SECONDS = 120;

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
            callStartedAt: DbDateTime::parseNullable(isset($row['call_started_at']) ? (string) $row['call_started_at'] : null),
            updatedAt: DbDateTime::parseNullable(isset($row['updated_at']) ? (string) $row['updated_at'] : null),
            aiProvider: isset($row['ai_provider']) && $row['ai_provider'] !== '' ? (string) $row['ai_provider'] : 'openai',
            aiModel: isset($row['ai_model']) && $row['ai_model'] !== '' ? (string) $row['ai_model'] : null,
            aiVoice: isset($row['ai_voice']) && $row['ai_voice'] !== '' ? (string) $row['ai_voice'] : null,
            recordingSeq: isset($row['recording_seq']) ? (int) $row['recording_seq'] : null,
            recordingSelected: (int) ($row['recording_selected'] ?? 0) === 1,
            impersonationSessionId: isset($row['impersonation_session_id']) ? (int) $row['impersonation_session_id'] : null,
        );
    }

    /** A provider id as people read it. */
    public static function providerLabel(string $id): string
    {
        return match ($id) {
            'openai' => 'OpenAI',
            'gemini' => 'Google Gemini',
            default => $id,
        };
    }

    /**
     * Each call's stored measurements (call-done), in call order.
     *
     * @return list<array<array-key, mixed>>
     */
    public function callMetrics(): array
    {
        $all = $this->state['metrics'] ?? null;

        if (!is_array($all)) {
            return [];
        }

        ksort($all, SORT_NUMERIC);
        $calls = [];
        foreach ($all as $one) {
            if (is_array($one)) {
                $calls[] = $one;
            }
        }

        return $calls;
    }

    public function isOpen(): bool
    {
        return $this->status === 'OPEN' || $this->status === 'AWAITING';
    }

    /**
     * Whether this is a COUNTED attempt: its first AI call connected (the server exchanged a call with the
     * voice provider), or it was completed. A session that was only opened — Start Training pressed, the
     * panel opened, no call yet — is a draft: it is resumable, but no attempt, number or result.
     */
    public function isStarted(): bool
    {
        return $this->callStartedAt !== null || $this->status === 'COMPLETED';
    }

    /**
     * Where the attempt is in its life, derived from the stored status and call state (no extra column):
     * READY (draft, no call yet) → IN_PROGRESS (a call is running) → AWAITING (call over, no matched
     * Practice Order yet) → COMPLETED; CANCELLED at any point by the trainee.
     */
    public function stage(?DateTimeImmutable $now = null, int $staleSeconds = self::CALL_STALE_SECONDS): string
    {
        return match (true) {
            $this->status === 'COMPLETED' => 'COMPLETED',
            $this->status === 'CANCELLED' => 'CANCELLED',
            !$this->isStarted() => 'READY',
            $this->status === 'OPEN' && $this->hasLiveCall($now, $staleSeconds) => 'IN_PROGRESS',
            default => 'AWAITING',
        };
    }

    /**
     * Whether a call is really running: marked live AND heard from recently (the browser's heartbeat keeps
     * `updated_at` fresh). A call whose browser crashed, closed or lost its connection is not live — whatever
     * the stored flag still says — so it never blocks Call Again or shows "In progress" forever.
     */
    public function hasLiveCall(?DateTimeImmutable $now = null, int $staleSeconds = self::CALL_STALE_SECONDS): bool
    {
        if ($this->callStatus !== 'IN_CALL') {
            return false;
        }

        $seen = ($this->updatedAt ?? $this->createdAt)->getTimestamp();

        return ($now ?? new DateTimeImmutable())->getTimestamp() - $seen <= $staleSeconds;
    }

    public function statusLabel(?DateTimeImmutable $now = null, int $staleSeconds = self::CALL_STALE_SECONDS): string
    {
        return self::stageLabel($this->stage($now, $staleSeconds));
    }

    /**
     * The listing's short label for a stage — display only (the stored status and {@see stageLabel()} are unchanged):
     * a session whose call never connected is "Not Started", a live call "In Progress", a training whose call ended
     * (or was interrupted) without a submitted order "Incomplete".
     */
    public static function listLabel(string $stage): string
    {
        return match ($stage) {
            'READY' => 'Not Started',
            'IN_PROGRESS' => 'In Progress',
            'AWAITING' => 'Incomplete',
            'COMPLETED' => 'Completed',
            default => 'Cancelled',
        };
    }

    public static function stageLabel(string $stage): string
    {
        return match ($stage) {
            'READY' => 'Ready to start',
            'IN_PROGRESS' => 'In progress',
            'AWAITING' => 'Awaiting order submission',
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
