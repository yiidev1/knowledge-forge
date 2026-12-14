<?php

declare(strict_types=1);

namespace App\Training\Infrastructure;

use App\Shared\Application\Impersonation\ImpersonationMarker;
use App\Shared\Infrastructure\Db\DbDateTime;
use App\Training\Domain\CallRecordingPolicy;
use App\Training\Domain\TrainingAttempt;
use DateTimeImmutable;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Query\Query;

use function array_map;
use function array_slice;
use function array_values;
use function bin2hex;
use function count;
use function implode;
use function is_numeric;
use function is_scalar;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function mb_substr;
use function random_bytes;
use function round;
use function trim;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_UNICODE;

/**
 * `ai_training_attempts`: one row per training attempt. Every attempt is its own row — a second try by
 * the same person, or a try by someone else, never overwrites one that came before.
 */
final readonly class DbTrainingAttemptRepository
{
    private const TABLE = '{{%ai_training_attempts}}';

    public function __construct(
        private ConnectionInterface $connection,
        /** Set only while an administrator is impersonating: stamps `impersonation_session_id` on a new attempt. */
        private ImpersonationMarker $impersonation = new ImpersonationMarker(),
    ) {}

    /**
     * The person's open attempt on this order, or a new one. A double click or a second tab resumes the
     * same attempt: a UNIQUE key allows one open attempt per person and order.
     *
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $scenario
     * @param list<string>         $ownerTypes the person's recorded types (AttemptOwnership::typesFor); empty = $actorType only
     */
    public function openOrCreate(
        string $source,
        int $accountId,
        int $sourceOrderId,
        string $actorType,
        int $actorId,
        string $actorName,
        array $expected,
        array $scenario,
        DateTimeImmutable $now,
        array $ownerTypes = [],
        string $aiProvider = 'openai',
        ?string $aiModel = null,
        ?string $aiVoice = null,
    ): TrainingAttempt {
        // One person may be recorded under more than one type (agent and trainee — see AttemptOwnership):
        // their open session is resumed whichever type it was opened under.
        $types = $ownerTypes === [] ? $actorType : $ownerTypes;
        $open = $this->openFor($source, $accountId, $sourceOrderId, $types, $actorId);

        if ($open !== null) {
            return $open;
        }

        $ts = DbDateTime::format($now);

        try {
            $this->connection->createCommand()->insert(self::TABLE, [
                'public_id' => bin2hex(random_bytes(16)),
                'source' => $source,
                'account_id' => $accountId,
                'source_order_id' => $sourceOrderId,
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'actor_name' => $actorName,
                // Which administrator impersonation created it, or NULL when the user did.
                'impersonation_session_id' => $this->impersonation->sessionId(),
                'status' => 'OPEN',
                'call_status' => 'NOT_STARTED',
                'expected_json' => self::json($expected),
                'scenario_json' => self::json($scenario),
                'state_json' => self::json(['next' => 0, 'connects' => 0]),
                'transcript_json' => '[]',
                // The voice provider, model and voice of this attempt, copied now and never re-read from the setting.
                'ai_provider' => $aiProvider,
                'ai_model' => $aiModel,
                'ai_voice' => $aiVoice,
                'created_at' => $ts,
                'updated_at' => $ts,
            ])->execute();
        } catch (IntegrityException) {
            // The other click won: resume theirs.
        }

        return $this->openFor($source, $accountId, $sourceOrderId, $types, $actorId)
            ?? throw new \RuntimeException('The training attempt could not be created.');
    }

    /**
     * A draft whose call never connected takes the person's CURRENT provider choice (nothing was said or
     * counted on it yet). Once a call has connected the attempt keeps its provider and model for good.
     *
     * @return bool whether the draft was changed
     */
    public function adoptProvider(int $id, string $aiProvider, ?string $aiModel, ?string $aiVoice, DateTimeImmutable $now): bool
    {
        return $this->connection->createCommand()->update(
            self::TABLE,
            ['ai_provider' => $aiProvider, 'ai_model' => $aiModel, 'ai_voice' => $aiVoice, 'updated_at' => DbDateTime::format($now)],
            ['and', ['id' => $id, 'status' => ['OPEN', 'AWAITING']], ['call_started_at' => null]],
        )->execute() === 1;
    }

    public function find(string $publicId): ?TrainingAttempt
    {
        $row = (new Query($this->connection))->from(self::TABLE)->where(['public_id' => $publicId])->one();

        return is_array($row) ? TrainingAttempt::fromRow($row) : null;
    }

    /** @param array<string, mixed> $columns */
    public function update(int $id, array $columns, DateTimeImmutable $now): void
    {
        foreach (['expected_json', 'scenario_json', 'state_json', 'transcript_json', 'result_json'] as $json) {
            if (isset($columns[$json]) && is_array($columns[$json])) {
                $columns[$json] = self::json($columns[$json]);
            }
        }

        $this->connection->createCommand()->update(self::TABLE, $columns + ['updated_at' => DbDateTime::format($now)], ['id' => $id])->execute();
    }

    /**
     * Save a result once: only while the attempt is still open, so a second request never re-scores it.
     *
     * @param array<string, mixed> $columns
     *
     * @return bool whether THIS call completed it
     */
    public function complete(int $id, array $columns, DateTimeImmutable $now): bool
    {
        if (isset($columns['result_json']) && is_array($columns['result_json'])) {
            $columns['result_json'] = self::json($columns['result_json']);
        }

        return $this->connection->createCommand()->update(
            self::TABLE,
            ['status' => 'COMPLETED'] + $columns + ['updated_at' => DbDateTime::format($now)],
            ['id' => $id, 'status' => ['OPEN', 'AWAITING']],
        )->execute() === 1;
    }

    /**
     * May a new call start now? Not while ANOTHER call of this attempt is really live (marked live and heard
     * from within `$staleSeconds`) — two windows must never run two paid calls at once. A browser that
     * replaces its own previous call names it in `$replaces`. Read before the paid provider request.
     */
    public function callBlocked(TrainingAttempt $attempt, DateTimeImmutable $now, int $staleSeconds, ?int $replaces): bool
    {
        return $attempt->hasLiveCall($now, $staleSeconds) && $replaces !== (int) ($attempt->state['connects'] ?? 0);
    }

    /**
     * A call connected (the server exchanged it with the voice provider), atomically and only on an open
     * attempt. The call gets the next NUMBER (its id for heartbeats and call-done, so a late event from an
     * older call never ends a newer one); the attempt's START is recorded the first time only, so the attempt
     * is counted and numbered once. A disconnected earlier call is closed first, its transcript kept.
     *
     * @return array{ok: bool, call: int, reason: string, recording: bool} reason: '' | 'closed' | 'busy'
     */
    public function markCallConnected(int $id, DateTimeImmutable $now, int $staleSeconds = TrainingAttempt::CALL_STALE_SECONDS, ?int $replaces = null, ?string $promptVersion = null, ?CallRecordingPolicy $recording = null): array
    {
        /** @var array{ok: bool, call: int, reason: string, recording: bool} */
        return $this->connection->transaction(function (ConnectionInterface $db) use ($id, $now, $staleSeconds, $replaces, $promptVersion, $recording): array {
            $attempt = $this->lockedAttempt($db, $id);

            if ($attempt === null || !$attempt->isOpen()) {
                return ['ok' => false, 'call' => 0, 'reason' => 'closed', 'recording' => false];
            }

            if ($this->callBlocked($attempt, $now, $staleSeconds, $replaces)) {
                return ['ok' => false, 'call' => (int) ($attempt->state['connects'] ?? 0), 'reason' => 'busy', 'recording' => false];
            }

            [$state, $transcript] = self::foldLive($attempt->state, $attempt->transcript);
            $call = (int) ($state['connects'] ?? 0) + 1;
            $state['connects'] = $call;

            // Which customer instructions this call was given (the provider's prompt file version).
            if ($promptVersion !== null && $promptVersion !== '') {
                $prompts = $state['prompts'] ?? null;
                if (!is_array($prompts)) {
                    $prompts = [];
                }
                $prompts[(string) $call] = mb_substr($promptVersion, 0, 64);
                $state['prompts'] = $prompts;
            }
            $columns = [
                'call_status' => 'IN_CALL',
                'state_json' => self::json($state),
                'transcript_json' => self::json($transcript),
                'updated_at' => DbDateTime::format($now),
            ];

            $record = $attempt->recordingSelected;

            if ($attempt->callStartedAt === null) {
                $columns['call_started_at'] = DbDateTime::format($now);

                // The attempt is counted in its person's recording sequence when its FIRST call connects, once
                // (this row is locked; Call Again and retries find the number already set).
                if ($recording !== null && $attempt->recordingSeq === null && $recording->counts($attempt->actorType, $attempt->impersonationSessionId)) {
                    $number = $this->nextRecordingNumber($db, CallRecordingPolicy::personKey($attempt->actorId), $now);
                    $record = $recording->selects($number);
                    $columns['recording_seq'] = $number;
                    $columns['recording_selected'] = $record ? 1 : 0;
                }
            }

            if ($attempt->callStatus === 'IN_CALL') {
                // The earlier call was never closed (its browser went away): close it as of its last sign of life.
                $columns['call_ended_at'] = DbDateTime::format($attempt->updatedAt ?? $now);
                $columns['call_end_reason'] = 'disconnected';
            }

            $db->createCommand()->update(self::TABLE, $columns, ['id' => $id])->execute();

            // Recorded while the feature is on; a decision made earlier is kept, but nothing new is captured when off.
            return ['ok' => true, 'call' => $call, 'reason' => '', 'recording' => $record && $recording !== null && $recording->enabled];
        });
    }

    /**
     * The person's next recording number, atomically: the counter row is created or advanced in this transaction
     * and stays locked until it commits, so two attempts of one person started at the same moment (other tabs,
     * workers or browsers) can never get the same number. Never a COUNT + 1.
     */
    private function nextRecordingNumber(ConnectionInterface $db, string $personKey, DateTimeImmutable $now): int
    {
        $db->createCommand(
            'INSERT INTO {{%ai_training_recording_counters}} (person_key, last_seq, updated_at) VALUES (:k, LAST_INSERT_ID(1), :n) '
            . 'ON DUPLICATE KEY UPDATE last_seq = LAST_INSERT_ID(last_seq + 1), updated_at = VALUES(updated_at)',
            [':k' => $personKey, ':n' => DbDateTime::format($now)],
        )->execute();

        return (int) $db->createCommand('SELECT LAST_INSERT_ID()')->queryScalar();
    }

    /**
     * The live call's heartbeat: the call is still running (refreshes `updated_at`) and the conversation so far
     * is kept, so a crash loses at most one heartbeat's worth. Only for the CURRENT call of an open attempt.
     *
     * @param list<array{role: string, text: string}> $lines this call's conversation so far
     *
     * @return bool false when this call is no longer the live one (ended, replaced, attempt closed)
     */
    public function heartbeat(int $id, int $call, array $lines, DateTimeImmutable $now): bool
    {
        /** @var bool */
        return $this->connection->transaction(function (ConnectionInterface $db) use ($id, $call, $lines, $now): bool {
            $attempt = $this->lockedAttempt($db, $id);

            if ($attempt === null || !$attempt->isOpen() || $attempt->callStatus !== 'IN_CALL' || (int) ($attempt->state['connects'] ?? 0) !== $call) {
                return false;
            }

            $state = $attempt->state;
            $state['live'] = ['call' => $call, 'lines' => $lines];
            $db->createCommand()->update(self::TABLE, ['state_json' => self::json($state), 'updated_at' => DbDateTime::format($now)], ['id' => $id])->execute();

            return true;
        });
    }

    /**
     * A call ended (the browser's call-done, sent with keepalive): its conversation is added once — lines a
     * disconnect already saved are not repeated — and its seconds counted. Only the CURRENT call can mark the
     * attempt's call as ended; a late event from an older call adds its words and nothing else.
     *
     * @param list<array{role: string, text: string}> $lines
     * @param array<string, mixed>|null                $metrics this call's measurements (CallMetrics::sanitize)
     */
    public function recordCallEnd(int $id, ?int $call, int $seconds, array $lines, string $reason, DateTimeImmutable $now, ?array $metrics = null): void
    {
        $this->connection->transaction(function (ConnectionInterface $db) use ($id, $call, $seconds, $lines, $reason, $now, $metrics): void {
            $attempt = $this->lockedAttempt($db, $id);

            if ($attempt === null) {
                return;
            }

            $state = $attempt->state;
            $current = (int) ($state['connects'] ?? 0);
            $call ??= $current;
            $folded = self::foldedCounts($state);
            $already = $folded[(string) $call] ?? 0;
            $transcript = $attempt->transcript;

            foreach (array_slice($lines, $already) as $line) {
                $transcript[] = $line;
            }

            $folded[(string) $call] = max($already, count($lines));
            $state['folded'] = $folded;

            // This call's measurements (provider, model, latency, turns…), in the write that already happens.
            if ($metrics !== null && $metrics !== []) {
                $stored = $state['metrics'] ?? null;
                /** @var array<array-key, mixed> $all */
                $all = is_array($stored) ? $stored : [];
                $all[(string) $call] = $metrics;
                $state['metrics'] = $all;
            }

            if (is_array($state['live'] ?? null) && (int) ($state['live']['call'] ?? 0) === $call) {
                unset($state['live']);
            }

            $columns = [
                'transcript_json' => self::json($transcript),
                'state_json' => self::json($state),
                'call_seconds' => (int) $attempt->callSeconds + $seconds,
                'updated_at' => DbDateTime::format($now),
            ];

            if ($call === $current && $attempt->callStatus === 'IN_CALL') {
                $columns['call_status'] = 'ENDED';
                $columns['call_ended_at'] = DbDateTime::format($now);
                $columns['call_end_reason'] = mb_substr($reason, 0, 32) ?: 'ended';
            }

            $db->createCommand()->update(self::TABLE, $columns, ['id' => $id])->execute();
        });
    }

    /**
     * Close a call that stopped proving it is alive — a crashed or closed browser, a lost connection, a shut
     * down computer: ended as of its last sign of life, its saved conversation kept, the attempt left OPEN and
     * resumable. A call heard from within `$staleSeconds` is never touched.
     *
     * @return bool whether a stale call was closed
     */
    public function settleStaleCall(int $id, DateTimeImmutable $now, int $staleSeconds = TrainingAttempt::CALL_STALE_SECONDS): bool
    {
        /** @var bool */
        return $this->connection->transaction(function (ConnectionInterface $db) use ($id, $now, $staleSeconds): bool {
            $attempt = $this->lockedAttempt($db, $id);

            if ($attempt === null || $attempt->callStatus !== 'IN_CALL' || $attempt->hasLiveCall($now, $staleSeconds)) {
                return false;
            }

            [$state, $transcript] = self::foldLive($attempt->state, $attempt->transcript);
            $db->createCommand()->update(self::TABLE, [
                'call_status' => 'ENDED',
                'call_ended_at' => DbDateTime::format($attempt->updatedAt ?? $now),
                'call_end_reason' => 'disconnected',
                'state_json' => self::json($state),
                'transcript_json' => self::json($transcript),
            ], ['id' => $id])->execute();

            return true;
        });
    }

    /**
     * End whatever call is marked live (Finish Training, Cancel Training), keeping its saved conversation.
     *
     * @param array<string, mixed> $extra more columns to set in the same write (e.g. the CANCELLED status)
     */
    public function endCallFor(int $id, string $reason, DateTimeImmutable $now, array $extra = []): void
    {
        $this->connection->transaction(function (ConnectionInterface $db) use ($id, $reason, $now, $extra): void {
            $attempt = $this->lockedAttempt($db, $id);

            if ($attempt === null) {
                return;
            }

            $columns = $extra + ['updated_at' => DbDateTime::format($now)];

            if ($attempt->callStatus === 'IN_CALL') {
                [$state, $transcript] = self::foldLive($attempt->state, $attempt->transcript);
                $columns += [
                    'call_status' => 'ENDED',
                    'call_ended_at' => DbDateTime::format($now),
                    'call_end_reason' => mb_substr($reason, 0, 32),
                    'state_json' => self::json($state),
                    'transcript_json' => self::json($transcript),
                ];
            } elseif (isset($extra['status'])) {
                $columns['call_status'] = $attempt->callStatus;
            }

            $db->createCommand()->update(self::TABLE, $columns, ['id' => $id])->execute();
        });
    }

    /**
     * Normalise a browser-sent conversation: each line a role (customer or agent) and a non-empty text, at most
     * 400 lines of 1000 characters.
     *
     * @return list<array{role: string, text: string}>
     */
    public static function transcriptLines(mixed $decoded): array
    {
        $lines = [];

        foreach (is_array($decoded) ? array_slice($decoded, 0, 400) : [] as $line) {
            if (!is_array($line)) {
                continue;
            }

            $text = $line['text'] ?? null;

            if (is_string($text) && trim($text) !== '') {
                $lines[] = ['role' => ($line['role'] ?? '') === 'customer' ? 'customer' : 'agent', 'text' => mb_substr(trim($text), 0, 1000)];
            }
        }

        return $lines;
    }

    /**
     * How many lines of each call are already in the transcript ("call number" => count).
     *
     * @param array<array-key, mixed> $state
     *
     * @return array<string, int>
     */
    private static function foldedCounts(array $state): array
    {
        $counts = [];

        foreach (is_array($state['folded'] ?? null) ? $state['folded'] : [] as $call => $n) {
            $counts[(string) $call] = is_numeric($n) ? (int) $n : 0;
        }

        return $counts;
    }

    /**
     * Move the live call's saved lines into the transcript (once: the count is remembered per call, so the
     * call's own call-done, if it still arrives, adds only what came after).
     *
     * @param array<array-key, mixed> $state
     * @param array<array-key, mixed> $transcript
     *
     * @return array{0: array<array-key, mixed>, 1: array<array-key, mixed>}
     */
    private static function foldLive(array $state, array $transcript): array
    {
        $live = $state['live'] ?? null;

        if (is_array($live)) {
            $call = (string) (int) ($live['call'] ?? 0);
            $lines = self::transcriptLines($live['lines'] ?? []);
            $folded = self::foldedCounts($state);
            $already = $folded[$call] ?? 0;

            foreach (array_slice($lines, $already) as $line) {
                $transcript[] = $line;
            }

            $folded[$call] = max($already, count($lines));
            $state['folded'] = $folded;
            unset($state['live']);
        }

        return [$state, $transcript];
    }

    private function lockedAttempt(ConnectionInterface $db, int $id): ?TrainingAttempt
    {
        $row = $db->createCommand('SELECT * FROM ' . self::TABLE . ' WHERE id = :id FOR UPDATE', [':id' => $id])->queryOne();

        return is_array($row) ? TrainingAttempt::fromRow($row) : null;
    }

    /**
     * Hand out the next item the customer has not mentioned yet, atomically: two tool calls at once
     * never hand out the same item twice or skip one.
     *
     * @return array{index: int, total: int}|null the item's index, or null when every item was given
     */
    public function takeNextItem(int $id, int $total, DateTimeImmutable $now): ?array
    {
        return $this->connection->transaction(function (ConnectionInterface $db) use ($id, $total, $now): ?array {
            $state = $db->createCommand('SELECT state_json FROM ' . self::TABLE . ' WHERE id = :id FOR UPDATE', [':id' => $id])->queryScalar();
            $decoded = is_string($state) ? json_decode($state, true) : null;
            $decoded = is_array($decoded) ? $decoded : [];
            $next = (int) ($decoded['next'] ?? 0);

            if ($next >= $total) {
                return null;
            }

            $decoded['next'] = $next + 1;
            $db->createCommand()->update(self::TABLE, [
                'state_json' => self::json($decoded),
                'updated_at' => DbDateTime::format($now),
            ], ['id' => $id])->execute();

            return ['index' => $next, 'total' => $total];
        });
    }

    /**
     * The attempts on one order, oldest first — every attempt of everyone, or one person's only.
     *
     * @return list<TrainingAttempt>
     */
    /**
     * @param string|list<string>|null $actorType one recorded type, or several that belong to one person
     *                                            (agent and trainee — see AttemptOwnership)
     */
    public function forOrder(string $source, int $accountId, int $sourceOrderId, string|array|null $actorType = null, ?int $actorId = null): array
    {
        // Counted attempts only: a draft (opened, never called) is not an attempt, and a draft cancelled
        // before its first call never was one. A STARTED attempt stays in the history whatever became of it.
        $query = (new Query($this->connection))
            ->from(self::TABLE)
            ->where(['source' => $source, 'account_id' => $accountId, 'source_order_id' => $sourceOrderId])
            ->andWhere(['or', ['status' => 'COMPLETED'], ['not', ['call_started_at' => null]]])
            ->orderBy(['id' => SORT_ASC]);

        if ($actorType !== null) {
            $query->andWhere(['actor_type' => $actorType, 'actor_id' => $actorId]);
        }

        $attempts = [];

        foreach ($query->all() as $row) {
            if (is_array($row)) {
                $attempts[] = TrainingAttempt::fromRow($row);
            }
        }

        return $attempts;
    }

    /**
     * Results and attempts for a page of orders in ONE query — never one per row. `results` are completed,
     * scored attempts (what View (n) counts); `attempts` are counted attempts in any state (started or
     * completed). Drafts and drafts cancelled before their first call count as neither.
     *
     * @param list<array{0: string, 1: int, 2: int}> $orders    source, account, order
     * @param string|list<string>|null           $actorType one recorded type, or several that belong to one person
     *
     * @return array<string, array{results: int, attempts: int}> "source|account|order" => counts
     */
    public function countsFor(array $orders, string|array|null $actorType = null, ?int $actorId = null): array
    {
        if ($orders === []) {
            return [];
        }

        $or = ['or'];

        foreach ($orders as [$source, $account, $order]) {
            $or[] = ['source' => $source, 'account_id' => $account, 'source_order_id' => $order];
        }

        $query = (new Query($this->connection))
            ->select([
                'source', 'account_id', 'source_order_id',
                'results' => "SUM(status = 'COMPLETED')",
                'attempts' => "SUM(status = 'COMPLETED' OR call_started_at IS NOT NULL)",
            ])
            ->from(self::TABLE)
            ->where($or)
            ->groupBy(['source', 'account_id', 'source_order_id']);

        if ($actorType !== null) {
            $query->andWhere(['actor_type' => $actorType, 'actor_id' => $actorId]);
        }

        $counts = [];

        foreach ($query->all() as $row) {
            if (is_array($row)) {
                $counts[(string) $row['source'] . '|' . (string) $row['account_id'] . '|' . (string) $row['source_order_id']] = [
                    'results' => (int) $row['results'],
                    'attempts' => (int) $row['attempts'],
                ];
            }
        }

        return $counts;
    }

    /**
     * ONE person's training state per order for a page of orders, in ONE query: their open session's stage
     * (READY / IN_PROGRESS / AWAITING — see TrainingAttempt::stage) and how many results they have, so the
     * listing can offer Start Training, Resume Training or Start New Training.
     *
     * @param list<array{0: string, 1: int, 2: int}> $orders    source, account, order
     * @param string|list<string>                $actorType one recorded type, or several that belong to one person
     *
     * @return array<string, array{stage: ?string, results: int, last: ?string}> `last`: the newest finished outcome (COMPLETED, or CANCELLED after a call) — for the listing's label "source|account|order" => state; absent = never trained
     */
    public function trainingStatesFor(array $orders, string|array $actorType, int $actorId, ?DateTimeImmutable $now = null, int $staleSeconds = TrainingAttempt::CALL_STALE_SECONDS): array
    {
        $nowTs = ($now ?? new DateTimeImmutable())->getTimestamp();

        if ($orders === []) {
            return [];
        }

        $or = ['or'];

        foreach ($orders as [$source, $account, $order]) {
            $or[] = ['source' => $source, 'account_id' => $account, 'source_order_id' => $order];
        }

        $rows = (new Query($this->connection))
            ->select(['source', 'account_id', 'source_order_id', 'status', 'call_status', 'call_started_at', 'updated_at'])
            ->from(self::TABLE)
            ->where($or)
            ->andWhere(['actor_type' => $actorType, 'actor_id' => $actorId, 'status' => ['OPEN', 'AWAITING', 'COMPLETED', 'CANCELLED']])
            ->orderBy(['id' => SORT_ASC])
            ->all();

        $states = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $key = (string) $row['source'] . '|' . (string) $row['account_id'] . '|' . (string) $row['source_order_id'];

            if ($row['status'] === 'CANCELLED') {
                // Only a cancelled training that had started counts as an outcome; a cancelled draft is nothing.
                if ($row['call_started_at'] !== null) {
                    $states[$key] ??= ['stage' => null, 'results' => 0, 'last' => null];
                    $states[$key]['last'] = 'CANCELLED';
                }
                continue;
            }

            $states[$key] ??= ['stage' => null, 'results' => 0, 'last' => null];

            if ($row['status'] === 'COMPLETED') {
                $states[$key]['results']++;
                $states[$key]['last'] = 'COMPLETED';
                continue;
            }

            $started = $row['call_started_at'] !== null;
            // A call marked live but silent for too long is a disconnected call (see TrainingAttempt::hasLiveCall).
            $live = $row['call_status'] === 'IN_CALL'
                && $nowTs - DbDateTime::parse((string) $row['updated_at'])->getTimestamp() <= $staleSeconds;
            $states[$key]['stage'] ??= match (true) {
                !$started => 'READY',
                $row['status'] === 'OPEN' && $live => 'IN_PROGRESS',
                default => 'AWAITING',
            };
        }

        return $states;
    }

    /**
     * The reader's own latest scored attempt per order, newest by completion: its score. One query.
     *
     * @param list<array{0: string, 1: int, 2: int}> $orders
     * @param string|list<string>                     $actorType
     *
     * @return array<string, float> order key => score
     */
    public function latestScoresFor(array $orders, string|array $actorType, int $actorId): array
    {
        return array_map(static fn(array $r): float => $r['score'], $this->latestResultsFor($orders, $actorType, $actorId));
    }

    /**
     * The reader's own latest scored attempt per order, with that SAME attempt's call time — so Score and
     * Call Time on the listing always describe one attempt. The call time is the attempt's total connected
     * talk time (every call of the attempt, never the idle time between them). One query for the whole page.
     *
     * @param list<array{0: string, 1: int, 2: int}> $orders
     * @param string|list<string>                     $actorType
     *
     * @return array<string, array{score: float, callSeconds: ?int, attemptId: string}> order key => latest result
     */
    public function latestResultsFor(array $orders, string|array $actorType, int $actorId): array
    {
        if ($orders === []) {
            return [];
        }

        $or = ['or'];

        foreach ($orders as [$source, $account, $order]) {
            $or[] = ['source' => $source, 'account_id' => $account, 'source_order_id' => $order];
        }

        $rows = (new Query($this->connection))
            ->select(['source', 'account_id', 'source_order_id', 'score', 'call_seconds', 'public_id'])
            ->from(self::TABLE)
            ->where($or)
            ->andWhere(['actor_type' => $actorType, 'actor_id' => $actorId, 'status' => 'COMPLETED'])
            ->andWhere(['not', ['score' => null]])
            ->orderBy(['finished_at' => SORT_DESC, 'id' => SORT_DESC])
            ->all();

        $results = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                // Newest first, so the first row of each order is its latest.
                $results[(string) $row['source'] . '|' . (string) $row['account_id'] . '|' . (string) $row['source_order_id']] ??= [
                    'score' => (float) $row['score'],
                    'callSeconds' => $row['call_seconds'] === null ? null : (int) $row['call_seconds'],
                    'attemptId' => (string) $row['public_id'],
                ];
            }
        }

        return $results;
    }

    /**
     * The reader's own most recently completed and evaluated attempt (any order): what "Last Order Result"
     * opens. Completed with its Practice Order linked — never an open, cancelled or unevaluated one. Newest by
     * completion time, the higher id first when two finished in the same second.
     *
     * @param string|list<string>    $actorType
     * @param callable(int): bool|null $admitsStore a store the reader may still see (agent practice scope)
     */
    public function latestCompletedFor(string|array $actorType, int $actorId, ?callable $admitsStore = null): ?TrainingAttempt
    {
        $rows = (new Query($this->connection))
            ->from(self::TABLE)
            ->where(['actor_type' => $actorType, 'actor_id' => $actorId, 'status' => 'COMPLETED'])
            ->andWhere(['not', ['demo_order_id' => null]])
            ->andWhere(['not', ['finished_at' => null]])
            ->orderBy(['finished_at' => SORT_DESC, 'id' => SORT_DESC])
            ->limit(50)
            ->all();

        foreach ($rows as $row) {
            if (is_array($row) && ($admitsStore === null || $admitsStore((int) $row['account_id']))) {
                return TrainingAttempt::fromRow($row);
            }
        }

        return null;
    }

    /**
     * Testing Results: one person's completed and evaluated attempts, grouped by the order they practised (its
     * source, store and order number together — never the number alone), newest practice first. A page is a page
     * of ORDER GROUPS, so an order's attempts always stay together; every attempt keeps its own row (nothing is
     * merged, averaged or dropped). Practised = when its call started (when it was opened, if it never connected),
     * the same moment the per-order results list shows. Three small queries per page, whatever its size.
     *
     * @param string|list<string> $actorType
     * @param string|null $scopeSql an extra condition on the store row `s` (`order58_stores`), e.g. the agent
     *                              practice scope; null for none
     * @param int|null $orderNumber only this order number's group(s); null for every order
     *
     * Amounts, as stored: each group's ORIGINAL order total (`orderTotal`, from the source it was trained on) and each
     * attempt's own Practice Order total (`totalAmount`) — two different figures, never mixed.
     *
     * @return array{total: int, groups: list<array{source: string, accountId: int, sourceOrderId: int, storeName: string, orderTotal: ?string, attempts: list<array{attemptId: string, score: ?float, callSeconds: ?int, practicedAt: DateTimeImmutable, totalAmount: ?string}>}>}
     */
    public function testingResults(string|array $actorType, int $actorId, ?string $scopeSql, int $page, int $perPage, ?int $orderNumber = null): array
    {
        [$where, $params] = $this->resultsWhere($actorType, $actorId, $scopeSql);
        if ($orderNumber !== null) {
            $where .= ' AND a.source_order_id = :onlyOrder';
            $params[':onlyOrder'] = $orderNumber;
        }
        $from = ' FROM ' . self::TABLE . ' a LEFT JOIN {{%order58_stores}} s ON s.source_id = a.account_id WHERE ' . $where;
        $total = (int) $this->connection->createCommand(
            'SELECT COUNT(*) FROM (SELECT 1' . $from . ' GROUP BY a.source, a.account_id, a.source_order_id) g',
            $params,
        )->queryScalar();

        $groups = $this->connection->createCommand(
            'SELECT a.source, a.account_id, a.source_order_id, MAX(s.name) AS store_name,'
                . ' MAX(COALESCE(oo.total_amount, co.total_amount)) AS order_total,'
                . ' MAX(COALESCE(a.call_started_at, a.created_at)) AS last_at, MAX(a.id) AS last_id'
                . ' FROM ' . self::TABLE . ' a LEFT JOIN {{%order58_stores}} s ON s.source_id = a.account_id'
                . " LEFT JOIN {{%ai_training_original_orders}} oo ON a.source = 'original' AND oo.account_id = a.account_id AND oo.source_order_id = a.source_order_id"
                . " LEFT JOIN {{%order58_orders}} co ON a.source = 'case' AND co.account_id = a.account_id AND co.source_order_id = a.source_order_id"
                . ' WHERE ' . $where
                . ' GROUP BY a.source, a.account_id, a.source_order_id'
                . ' ORDER BY last_at DESC, last_id DESC'
                . ' LIMIT ' . max(1, $perPage) . ' OFFSET ' . (max(1, $page) - 1) * max(1, $perPage),
            $params,
        )->queryAll();

        if ($groups === []) {
            return ['total' => $total, 'groups' => []];
        }

        $keys = [];
        $out = [];
        $or = [];
        foreach ($groups as $g => $row) {
            $key = self::groupKey($row);
            $keys[$key] = $g;
            $out[$g] = [
                'source' => (string) $row['source'],
                'accountId' => (int) $row['account_id'],
                'sourceOrderId' => (int) $row['source_order_id'],
                'storeName' => is_string($row['store_name']) && $row['store_name'] !== '' ? $row['store_name'] : 'Store #' . (int) $row['account_id'],
                'orderTotal' => is_numeric($row['order_total']) ? (string) $row['order_total'] : null,
                'attempts' => [],
            ];
            $or[] = '(a.source = :gs' . $g . ' AND a.account_id = :ga' . $g . ' AND a.source_order_id = :go' . $g . ')';
            $params[':gs' . $g] = (string) $row['source'];
            $params[':ga' . $g] = (int) $row['account_id'];
            $params[':go' . $g] = (int) $row['source_order_id'];
        }

        $rows = $this->connection->createCommand(
            'SELECT a.public_id, a.source, a.account_id, a.source_order_id, a.score, a.call_seconds,'
                . ' COALESCE(a.call_started_at, a.created_at) AS practiced_at, d.total_amount AS demo_total'
                . ' FROM ' . self::TABLE . ' a LEFT JOIN {{%order58_stores}} s ON s.source_id = a.account_id'
                . ' LEFT JOIN {{%order_testing_demo_orders}} d ON d.id = a.demo_order_id'
                . ' WHERE ' . $where . ' AND (' . implode(' OR ', $or) . ')'
                . ' ORDER BY practiced_at DESC, a.id DESC',
            $params,
        )->queryAll();

        foreach ($rows as $row) {
            $g = $keys[self::groupKey($row)] ?? null;
            if ($g === null) {
                continue;
            }
            $out[$g]['attempts'][] = [
                'attemptId' => (string) $row['public_id'],
                'score' => is_numeric($row['score']) ? (float) $row['score'] : null,
                'callSeconds' => is_numeric($row['call_seconds']) ? (int) $row['call_seconds'] : null,
                'practicedAt' => DbDateTime::parse((string) $row['practiced_at']),
                'totalAmount' => is_numeric($row['demo_total']) ? (string) $row['demo_total'] : null,
            ];
        }

        return ['total' => $total, 'groups' => array_values($out)];
    }

    /**
     * The person's own training so far, for their training pages: how many trainings they completed, their average
     * score and call time over exactly those (the trainings Testing Results lists), and how many orders they
     * started and have not finished. Read-only; two small queries over the person's own rows.
     *
     * @param string|list<string> $actorType
     *
     * @return array{trainings: int, averageScore: ?float, averageCallSeconds: ?int, unfinished: int}
     */
    public function summaryFor(string|array $actorType, int $actorId, ?string $scopeSql): array
    {
        [$where, $params] = $this->resultsWhere($actorType, $actorId, $scopeSql);
        $from = ' FROM ' . self::TABLE . ' a LEFT JOIN {{%order58_stores}} s ON s.source_id = a.account_id WHERE ';
        $done = $this->connection->createCommand(
            'SELECT COUNT(*) AS n, AVG(a.score) AS avg_score, AVG(IF(a.call_seconds > 0, a.call_seconds, NULL)) AS avg_seconds' . $from . $where,
            $params,
        )->queryOne();
        [$own, $ownParams] = $this->ownWhere($actorType, $actorId, $scopeSql);
        $open = $this->connection->createCommand(
            'SELECT COUNT(DISTINCT a.source, a.account_id, a.source_order_id)' . $from . $own
                . " AND a.status IN ('OPEN', 'AWAITING') AND a.call_started_at IS NOT NULL",
            $ownParams,
        )->queryScalar();
        $row = is_array($done) ? $done : [];

        return [
            'trainings' => (int) ($row['n'] ?? 0),
            'averageScore' => is_numeric($row['avg_score'] ?? null) ? round((float) $row['avg_score'], 1) : null,
            'averageCallSeconds' => is_numeric($row['avg_seconds'] ?? null) ? (int) round((float) $row['avg_seconds']) : null,
            'unfinished' => (int) $open,
        ];
    }

    /**
     * Average Call Time over the same results: every completed, evaluated attempt (not every order) with a recorded
     * call time — the attempt's own `call_seconds`, i.e. all its calls together. Missing or zero times are left out.
     *
     * @param string|list<string> $actorType
     *
     * @return array{seconds: ?int, attempts: int}
     */
    public function averageCallTime(string|array $actorType, int $actorId, ?string $scopeSql): array
    {
        [$where, $params] = $this->resultsWhere($actorType, $actorId, $scopeSql);
        $row = $this->connection->createCommand(
            'SELECT COUNT(*) AS n, AVG(a.call_seconds) AS avg_seconds FROM ' . self::TABLE . ' a'
                . ' LEFT JOIN {{%order58_stores}} s ON s.source_id = a.account_id WHERE ' . $where
                . ' AND a.call_seconds IS NOT NULL AND a.call_seconds > 0',
            $params,
        )->queryOne();
        $n = is_array($row) ? (int) $row['n'] : 0;
        $avg = is_array($row) ? ($row['avg_seconds'] ?? null) : null;

        return ['seconds' => $n > 0 && is_numeric($avg) ? (int) round((float) $avg) : null, 'attempts' => $n];
    }

    /** @param array<array-key, mixed> $row */
    private static function groupKey(array $row): string
    {
        return (is_scalar($row['source'] ?? null) ? (string) $row['source'] : '') . '|' . (int) ($row['account_id'] ?? 0) . '|' . (int) ($row['source_order_id'] ?? 0);
    }

    /**
     * A result: the person's own attempt, completed with its Practice Order linked and finished (the same rule as
     * Last Order Result), on a store that passes the optional scope.
     *
     * @param string|list<string> $actorType
     *
     * @return array{0: string, 1: array<non-empty-string, int|string>}
     */
    private function resultsWhere(string|array $actorType, int $actorId, ?string $scopeSql): array
    {
        [$where, $params] = $this->ownWhere($actorType, $actorId, $scopeSql);

        return [$where . " AND a.status = 'COMPLETED' AND a.demo_order_id IS NOT NULL AND a.finished_at IS NOT NULL", $params];
    }

    /**
     * The person's own attempts `a`, on a store `s` that passes the optional scope.
     *
     * @param string|list<string> $actorType
     *
     * @return array{0: string, 1: array<non-empty-string, int|string>}
     */
    private function ownWhere(string|array $actorType, int $actorId, ?string $scopeSql): array
    {
        $types = is_string($actorType) ? [$actorType] : $actorType;
        $params = [':actor' => $actorId];
        $in = [];
        foreach ($types as $i => $type) {
            $in[] = ':t' . $i;
            $params[':t' . $i] = $type;
        }
        $where = 'a.actor_id = :actor AND a.actor_type IN (' . ($in === [] ? "''" : implode(', ', $in)) . ')';

        return [$scopeSql === null ? $where : $where . ' AND ' . $scopeSql, $params];
    }

    /** @param string|list<string> $actorType */
    /**
     * The person's open attempt on this order, if there is one (what openOrCreate would resume).
     *
     * @param string|list<string> $actorType
     */
    public function openAttempt(string $source, int $accountId, int $sourceOrderId, string|array $actorType, int $actorId): ?TrainingAttempt
    {
        return $this->openFor($source, $accountId, $sourceOrderId, $actorType, $actorId);
    }

    private function openFor(string $source, int $accountId, int $sourceOrderId, string|array $actorType, int $actorId): ?TrainingAttempt
    {
        $row = (new Query($this->connection))
            ->from(self::TABLE)
            ->where([
                'source' => $source,
                'account_id' => $accountId,
                'source_order_id' => $sourceOrderId,
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'status' => ['OPEN', 'AWAITING'],
            ])
            ->orderBy(['id' => SORT_ASC])
            ->one();

        return is_array($row) ? TrainingAttempt::fromRow($row) : null;
    }

    /** @param array<array-key, mixed> $value */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
