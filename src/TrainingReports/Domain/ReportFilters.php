<?php

declare(strict_types=1);

namespace App\TrainingReports\Domain;

use App\Reports\Domain\ReportDateRange;
use App\Shared\Application\Time\AppTimeZone;
use DateTimeImmutable;

use function array_key_exists;
use function ctype_digit;
use function in_array;
use function is_string;
use function mb_substr;
use function preg_match;
use function trim;

/**
 * The filters shared by every AI Training Reports page, read from the query string (GET only — every view is a
 * bookmarkable URL and the filters reach the summary, the charts, the tables and the exports alike).
 *
 * The period is the attempt's START (`ai_training_attempts.created_at`, stored in UTC): the selected local
 * calendar dates of the business time zone (`APP_TIMEZONE`) become a half-open UTC window
 * ({@see ReportDateRange}, the chat report's own conversion). Default: the last 30 days. Unusable values are
 * ignored rather than refused, so a stale link still opens.
 *
 * "Role" is the realm the attempt was made in (`actor_type`): by default agents and trainees — the people
 * training — so administrators' and operation users' own test attempts are left out unless chosen. Attempts made
 * with Login as User (an administrator signed in as the trainee) are left out by default too, so they never count
 * as the trainee's own performance; `as_user=include` or `only` brings them back (owner's decisions, 2026-12-10).
 */
final readonly class ReportFilters
{
    public const ROLES = [
        '' => 'Agents and trainees',
        'agent' => 'Agents only',
        'trainee' => 'Trainees only',
        'operation' => 'Operation users',
        'admin' => 'Administrators (test attempts)',
        'all' => 'Everyone, administrators too',
    ];
    /** Of the counted attempts (see the reader): completed, not completed yet, or cancelled after the call started. */
    public const STATUSES = [
        'completed' => 'Completed',
        'incomplete' => 'Incomplete (not finished)',
        'cancelled' => 'Cancelled',
    ];
    public const ORDER_TYPES = ['pickup' => 'Pickup', 'delivery' => 'Delivery'];
    public const SOURCES = ['original' => 'Original order', 'case' => 'Case order'];
    public const PROVIDERS = ['openai' => 'OpenAI', 'gemini' => 'Google Gemini'];
    public const ATTEMPT_KINDS = ['first' => 'First attempts', 'repeat' => 'Repeat attempts'];
    /** Training call recordings: every Nth attempt of a person is recorded (see the AI Order Training module). */
    public const RECORDINGS = ['available' => 'Recording available', 'none' => 'Recording not available'];
    /** Attempts an administrator made while signed in as the user (Login as User): left out unless chosen (owner, 2026-12-10). */
    public const AS_USER = ['include' => 'Include', 'only' => 'Only these'];
    public const GROUPS = ['provider' => 'Provider', 'model' => 'Provider and model', 'prompt' => 'Provider, model and prompt version'];
    /** The sentinel for "not recorded" in the model and prompt-version filters. */
    public const NONE = 'none';
    public const PAGE_SIZES = [25, 50, 100];
    private const SEARCH_MAX = 100;

    public function __construct(
        public ReportDateRange $range,
        public string $role = '',
        public string $search = '',
        public ?PersonKey $person = null,
        public ?int $store = null,
        public ?int $order = null,
        public ?string $orderType = null,
        public ?string $source = null,
        public ?string $provider = null,
        public ?string $model = null,
        public ?string $prompt = null,
        public ?string $status = null,
        public ?string $attemptKind = null,
        public ?string $recording = null,
        public ?int $scoreMin = null,
        public ?int $scoreMax = null,
        public ?string $asUser = null,
        public ?MistakeCategory $mistake = null,
        public ?PerformanceBand $band = null,
        public bool $withInactive = false,
        public string $sort = '',
        public string $dir = 'desc',
        public int $page = 1,
        public int $perPage = 25,
        public string $group = 'provider',
        public bool $allColumns = false,
    ) {}

    /** @param array<array-key, mixed> $params */
    public static function fromRequest(array $params, AppTimeZone $timeZone, DateTimeImmutable $now): self
    {
        $range = ReportDateRange::fromRequest(self::text($params, 'from'), self::text($params, 'to'), $timeZone, $now);
        $scoreMin = self::int($params, 'score_min', 0, 100);
        $scoreMax = self::int($params, 'score_max', 0, 100);

        if ($scoreMin !== null && $scoreMax !== null && $scoreMin > $scoreMax) {
            [$scoreMin, $scoreMax] = [$scoreMax, $scoreMin];
        }

        $perPage = self::int($params, 'per_page', 1, 1000);
        $dir = self::text($params, 'dir');
        $sort = self::text($params, 'sort') ?? '';

        return new self(
            range: $range,
            role: self::pick($params, 'role', self::ROLES) ?? '',
            search: mb_substr(trim(self::text($params, 'q') ?? ''), 0, self::SEARCH_MAX),
            person: PersonKey::parse(self::text($params, 'person') ?? ''),
            store: self::int($params, 'store', 1, PHP_INT_MAX),
            order: self::int($params, 'order', 1, PHP_INT_MAX),
            orderType: self::pick($params, 'type', self::ORDER_TYPES),
            source: self::pick($params, 'source', self::SOURCES),
            provider: self::pick($params, 'provider', self::PROVIDERS),
            model: self::token($params, 'model'),
            prompt: self::token($params, 'prompt'),
            status: self::pick($params, 'status', self::STATUSES),
            attemptKind: self::pick($params, 'attempt', self::ATTEMPT_KINDS),
            recording: self::pick($params, 'recording', self::RECORDINGS),
            scoreMin: $scoreMin,
            scoreMax: $scoreMax,
            asUser: self::pick($params, 'as_user', self::AS_USER),
            mistake: MistakeCategory::tryFrom(self::text($params, 'mistake') ?? ''),
            band: PerformanceBand::tryFrom(self::text($params, 'band') ?? ''),
            withInactive: self::text($params, 'inactive') === '1',
            sort: preg_match('/\A[a-z_]{1,24}\z/', $sort) === 1 ? $sort : '',
            dir: $dir === 'asc' ? 'asc' : 'desc',
            page: self::int($params, 'page', 1, 100000) ?? 1,
            perPage: $perPage !== null && in_array($perPage, self::PAGE_SIZES, true) ? $perPage : 25,
            group: self::pick($params, 'group', self::GROUPS) ?? 'provider',
            allColumns: self::text($params, 'columns') === 'all',
        );
    }

    /**
     * These filters as query parameters — the period always (so a link never drifts with "today"), everything else
     * only when it differs from its default. `$override`: a value replaces, null removes.
     *
     * @param array<string, string|int|null> $override
     *
     * @return array<string, string>
     */
    public function toQuery(array $override = []): array
    {
        $query = ['from' => $this->range->from, 'to' => $this->range->to];
        $optional = [
            'role' => $this->role,
            'q' => $this->search,
            'person' => $this->person?->toString(),
            'store' => $this->store,
            'order' => $this->order,
            'type' => $this->orderType,
            'source' => $this->source,
            'provider' => $this->provider,
            'model' => $this->model,
            'prompt' => $this->prompt,
            'status' => $this->status,
            'attempt' => $this->attemptKind,
            'recording' => $this->recording,
            'score_min' => $this->scoreMin,
            'score_max' => $this->scoreMax,
            'as_user' => $this->asUser,
            'mistake' => $this->mistake?->value,
            'band' => $this->band?->value,
            'inactive' => $this->withInactive ? '1' : null,
            'sort' => $this->sort,
            'dir' => $this->sort !== '' ? $this->dir : null,
            'page' => $this->page > 1 ? $this->page : null,
            'per_page' => $this->perPage !== 25 ? $this->perPage : null,
            'group' => $this->group !== 'provider' ? $this->group : null,
            'columns' => $this->allColumns ? 'all' : null,
        ];

        foreach ($override as $key => $value) {
            $optional[$key] = $value;
            if (array_key_exists($key, $query) && $value !== null) {
                $query[$key] = (string) $value;
                unset($optional[$key]);
            }
        }

        foreach ($optional as $key => $value) {
            if ($value !== null && $value !== '') {
                $query[$key] = (string) $value;
            }
        }

        return $query;
    }

    /** The same filters for another page of a list. */
    public function withPage(int $page): self
    {
        return $this->with(page: max(1, $page));
    }

    /** The same filters narrowed to one person (their own report). */
    public function forPerson(PersonKey $person): self
    {
        return $this->with(person: $person);
    }

    /** The same filters narrowed to one store. */
    public function forStore(int $store): self
    {
        return $this->with(store: $store);
    }

    /**
     * The same filters with the default scope, whatever the link said: agents and trainees only (no administrators' or
     * operation users' own attempts), Login as User attempts left out, every order source — and no person outside that
     * scope (an administrator's or operation user's own report). Used while the scope filters are hidden, so a stale
     * `role`, `as_user`, `source` or `person` parameter can never widen a report.
     */
    public function withDefaultScope(): self
    {
        $person = $this->person !== null && $this->person->group === PersonKey::PERSON ? $this->person : null;

        if ($this->role === '' && $this->asUser === null && $this->source === null && $person === $this->person) {
            return $this;
        }

        return new self(
            range: $this->range,
            role: '',
            search: $this->search,
            person: $person,
            store: $this->store,
            order: $this->order,
            orderType: $this->orderType,
            source: null,
            provider: $this->provider,
            model: $this->model,
            prompt: $this->prompt,
            status: $this->status,
            attemptKind: $this->attemptKind,
            recording: $this->recording,
            scoreMin: $this->scoreMin,
            scoreMax: $this->scoreMax,
            asUser: null,
            mistake: $this->mistake,
            band: $this->band,
            withInactive: $this->withInactive,
            sort: $this->sort,
            dir: $this->dir,
            page: $this->page,
            perPage: $this->perPage,
            group: $this->group,
            allColumns: $this->allColumns,
        );
    }

    /** The same filters without an order-difference category (the category filter belongs to Mistake Analysis). */
    public function withoutMistake(): self
    {
        if ($this->mistake === null) {
            return $this;
        }

        return new self(
            range: $this->range,
            role: $this->role,
            search: $this->search,
            person: $this->person,
            store: $this->store,
            order: $this->order,
            orderType: $this->orderType,
            source: $this->source,
            provider: $this->provider,
            model: $this->model,
            prompt: $this->prompt,
            status: $this->status,
            attemptKind: $this->attemptKind,
            recording: $this->recording,
            scoreMin: $this->scoreMin,
            scoreMax: $this->scoreMax,
            asUser: $this->asUser,
            mistake: null,
            band: $this->band,
            withInactive: $this->withInactive,
            sort: $this->sort,
            dir: $this->dir,
            page: $this->page,
            perPage: $this->perPage,
            group: $this->group,
            allColumns: $this->allColumns,
        );
    }

    /** The same filters over another period (the comparison with the previous equivalent period). */
    public function withRange(ReportDateRange $range): self
    {
        return $this->with(range: $range);
    }

    /** The same filters, sorted another way and limited to the first `$perPage` rows (the overview's short lists). */
    public function sortedBy(string $sort, string $dir, int $perPage): self
    {
        return $this->with(page: 1, sort: $sort, dir: $dir, perPage: $perPage);
    }

    /** The period immediately before this one, of the same length (for "vs previous period"). */
    public function previousRange(AppTimeZone $timeZone, DateTimeImmutable $now): ReportDateRange
    {
        $days = max(1, $this->range->days());
        $from = new DateTimeImmutable($this->range->from . ' 12:00:00', $timeZone->zone());

        return ReportDateRange::fromRequest(
            $from->modify('-' . $days . ' days')->format('Y-m-d'),
            $from->modify('-1 day')->format('Y-m-d'),
            $timeZone,
            $now,
        );
    }

    /** Whether a filter of the "More filters" group is set, so the group opens by itself. */
    public function hasAdvanced(): bool
    {
        return $this->role !== '' || $this->provider !== null || $this->source !== null || $this->attemptKind !== null || $this->recording !== null
            || $this->scoreMin !== null || $this->scoreMax !== null || $this->asUser !== null || $this->order !== null;
    }

    private function with(
        ?ReportDateRange $range = null,
        ?PersonKey $person = null,
        ?int $store = null,
        ?int $page = null,
        ?string $sort = null,
        ?string $dir = null,
        ?int $perPage = null,
    ): self {
        return new self(
            range: $range ?? $this->range,
            role: $this->role,
            search: $this->search,
            person: $person ?? $this->person,
            store: $store ?? $this->store,
            order: $this->order,
            orderType: $this->orderType,
            source: $this->source,
            provider: $this->provider,
            model: $this->model,
            prompt: $this->prompt,
            status: $this->status,
            attemptKind: $this->attemptKind,
            recording: $this->recording,
            scoreMin: $this->scoreMin,
            scoreMax: $this->scoreMax,
            asUser: $this->asUser,
            mistake: $this->mistake,
            band: $this->band,
            withInactive: $this->withInactive,
            sort: $sort ?? $this->sort,
            dir: $dir ?? $this->dir,
            page: $page ?? $this->page,
            perPage: $perPage ?? $this->perPage,
            group: $this->group,
            allColumns: $this->allColumns,
        );
    }

    /** @param array<array-key, mixed> $params */
    private static function text(array $params, string $key): ?string
    {
        $value = $params[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<array-key, mixed> $params
     * @param array<string, string> $allowed
     */
    private static function pick(array $params, string $key, array $allowed): ?string
    {
        $value = self::text($params, $key);

        return $value !== null && array_key_exists($value, $allowed) ? $value : null;
    }

    /** @param array<array-key, mixed> $params */
    private static function int(array $params, string $key, int $min, int $max): ?int
    {
        $value = self::text($params, $key);

        if ($value === null || !ctype_digit($value) || strlen($value) > 18) {
            return null;
        }

        $number = (int) $value;

        return $number >= $min && $number <= $max ? $number : null;
    }

    /**
     * A model name or prompt version as stored (letters, digits, `.`, `_`, `-`, `:`), or the "not recorded" sentinel.
     *
     * @param array<array-key, mixed> $params
     */
    private static function token(array $params, string $key): ?string
    {
        $value = self::text($params, $key);

        return $value !== null && preg_match('/\A[A-Za-z0-9._:\-]{1,64}\z/', $value) === 1 ? $value : null;
    }
}
