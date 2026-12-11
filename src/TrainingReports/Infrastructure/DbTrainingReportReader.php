<?php

declare(strict_types=1);

namespace App\TrainingReports\Infrastructure;

use App\TrainingReports\Domain\MistakeCategory;
use App\TrainingReports\Domain\PerformanceBand;
use App\TrainingReports\Domain\PerformanceBands;
use App\TrainingReports\Domain\PersonKey;
use App\TrainingReports\Domain\ReportFilters;
use Yiisoft\Db\Connection\ConnectionInterface;

use function array_key_exists;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function implode;
use function is_array;
use function str_replace;
use function trim;
use function usort;

/**
 * Every query of AI Training Reports — read-only, aggregated in MySQL (nothing is loaded row by row to be summed
 * in PHP), over the data AI Order Training already stores. No score is recalculated: a score is the attempt's
 * stored `score`, a Serious mistake is an entry of its stored result, a call time is its stored `call_seconds`.
 *
 * ## What counts as an attempt
 *
 * The rule of the existing results list (`DbTrainingAttemptRepository::forOrder()`): a COUNTED attempt is one that
 * was completed or whose call started. A draft that was opened and never called is not an attempt, and is in no
 * figure here. Every attempt is one row, counted once by its own id; an order practised five times is five
 * attempts and one unique order (`source`, `account_id`, `source_order_id`).
 *
 * ## Who an attempt belongs to
 *
 * {@see PersonKey}: agents and trainees by Order58's `admin_id` together (one person in either role), administrators
 * and operation users each in their own realm.
 *
 * ## The period
 *
 * The attempt's start, `created_at` (UTC), against the UTC window of the selected local dates.
 */
final readonly class DbTrainingReportReader
{
    private const T = '{{%ai_training_attempts}}';
    private const PG = "CASE WHEN a.actor_type IN ('AGENT', 'TRAINEE') THEN 'person' WHEN a.actor_type = 'ADMIN' THEN 'admin' ELSE 'operation' END";
    private const COUNTED = "(a.status = 'COMPLETED' OR a.call_started_at IS NOT NULL)";
    private const SERIOUS = "COALESCE(JSON_LENGTH(a.result_json, '$.critical'), 0)";
    private const ORDER_TYPE = "JSON_UNQUOTE(JSON_EXTRACT(a.scenario_json, '$.orderType'))";
    private const CALLS = "CAST(JSON_UNQUOTE(JSON_EXTRACT(a.state_json, '$.connects')) AS UNSIGNED)";
    /** The prompt version of the attempt's latest call (prompts are saved per call number). */
    private const PROMPT = "JSON_UNQUOTE(JSON_EXTRACT(a.state_json, CONCAT('$.prompts.\"', COALESCE(JSON_EXTRACT(a.state_json, '$.connects'), 0), '\"')))";
    /** The same person's counted attempts at the same order, as `e` — for the attempt sequence. */
    private const SAME_ORDER = 'e.account_id = a.account_id AND e.source_order_id = a.source_order_id AND e.source = a.source'
        . " AND e.actor_id = a.actor_id AND (CASE WHEN a.actor_type IN ('AGENT', 'TRAINEE') THEN e.actor_type IN ('AGENT', 'TRAINEE') ELSE e.actor_type = a.actor_type END)"
        . " AND (e.status = 'COMPLETED' OR e.call_started_at IS NOT NULL)";
    private const PEOPLE_JOIN = " LEFT JOIN {{%order58_agents}} g ON a.actor_type IN ('AGENT', 'TRAINEE', 'OPERATION') AND g.admin_id = a.actor_id"
        . " LEFT JOIN {{%admin_users}} u ON a.actor_type = 'ADMIN' AND u.id = a.actor_id";
    private const NAME = "COALESCE(NULLIF(TRIM(CONCAT_WS(' ', g.first_name, g.last_name)), ''), g.username, u.username, NULLIF(a.actor_name, ''))";
    private const ELIGIBLE_TYPES = ['agent', 'trainee'];

    /**
     * The training's recorded calls that can be played: finished (available or partial) with audio, or still marked
     * as arriving long after any call could have ended (the page went away) but with audio.
     */
    private const RECORDING_PLAYABLE = "SELECT COUNT(*) FROM {{%ai_training_call_recordings}} rp WHERE rp.attempt_id = a.id AND rp.bytes > 0"
        . " AND (rp.status IN ('available', 'partial') OR (rp.status = 'recording' AND rp.updated_at < UTC_TIMESTAMP() - INTERVAL 900 SECOND))";
    private const RECORDING_STALE_SECONDS = 900;

    public function __construct(private ConnectionInterface $db) {}

    // ------------------------------------------------------------------ filter options

    /** @return list<array{id: int, label: string}> every store with a counted attempt */
    public function storeOptions(): array
    {
        $rows = $this->db->createCommand(
            'SELECT a.account_id, MAX(s.name) AS name FROM ' . self::T . ' a LEFT JOIN {{%order58_stores}} s ON s.source_id = a.account_id'
            . ' WHERE ' . self::COUNTED . ' GROUP BY a.account_id ORDER BY name, a.account_id',
        )->queryAll();

        return array_map(static fn(array $r): array => [
            'id' => Row::int($r, 'account_id'),
            'label' => (Row::stringOrNull($r, 'name') ?? 'Store') . ' (' . Row::int($r, 'account_id') . ')',
        ], $rows);
    }

    /** @return list<string> the AI models recorded in the period ('' = not recorded) */
    public function modelOptions(ReportFilters $f): array
    {
        $rows = $this->db->createCommand(
            'SELECT DISTINCT COALESCE(a.ai_model, \'\') AS m FROM ' . self::T . ' a WHERE ' . self::COUNTED
            . ' AND a.created_at >= :from AND a.created_at < :to ORDER BY m',
            $this->period($f),
        )->queryColumn();

        return array_values(array_map(static fn(mixed $v): string => is_scalar($v) ? (string) $v : '', $rows));
    }

    /** @return list<string> the customer prompt versions recorded in the period */
    public function promptOptions(ReportFilters $f): array
    {
        $rows = $this->db->createCommand(
            'SELECT DISTINCT p.v FROM ' . self::T . " a JOIN JSON_TABLE(a.state_json, '$.prompts.*' COLUMNS (v VARCHAR(64) PATH '$')) p"
            . ' WHERE ' . self::COUNTED . ' AND a.created_at >= :from AND a.created_at < :to AND p.v IS NOT NULL ORDER BY p.v',
            $this->period($f),
        )->queryColumn();

        return array_values(array_map(static fn(mixed $v): string => is_scalar($v) ? (string) $v : '', $rows));
    }

    // ------------------------------------------------------------------ summary and trends

    /**
     * The headline figures of the filtered attempts.
     *
     * @return array{attempts: int, completed: int, incomplete: int, cancelled: int, orders: int, people: int, stores: int, scored: int, avgScore: ?float, perfect: int, withResult: int, serious: int, withSerious: int, timed: int, avgSeconds: ?float, totalSeconds: int, calls: int, firstAvg: ?float, firstScored: int, repeatAvg: ?float, repeatScored: int, repeats: int}
     */
    public function summary(ReportFilters $f): array
    {
        [$where, $params] = $this->where($f, false);
        $row = $this->db->createCommand(
            'SELECT COUNT(*) AS attempts,'
            . " SUM(p.status = 'COMPLETED') AS completed,"
            . " SUM(p.status IN ('OPEN', 'AWAITING')) AS incomplete,"
            . " SUM(p.status = 'CANCELLED') AS cancelled,"
            . ' COUNT(DISTINCT p.source, p.account_id, p.source_order_id) AS orders,'
            . ' COUNT(DISTINCT p.pg, p.actor_id) AS people,'
            . ' COUNT(DISTINCT p.account_id) AS stores,'
            . " SUM(p.status = 'COMPLETED' AND p.score IS NOT NULL) AS scored,"
            . " AVG(CASE WHEN p.status = 'COMPLETED' THEN p.score END) AS avg_score,"
            . " SUM(p.status = 'COMPLETED' AND p.score >= 100) AS perfect,"
            . " SUM(p.status = 'COMPLETED' AND p.has_result = 1) AS with_result,"
            . " SUM(CASE WHEN p.status = 'COMPLETED' THEN p.serious ELSE 0 END) AS serious,"
            . " SUM(p.status = 'COMPLETED' AND p.serious > 0) AS with_serious,"
            . " SUM(p.status = 'COMPLETED' AND p.call_seconds > 0) AS timed,"
            . " AVG(CASE WHEN p.status = 'COMPLETED' AND p.call_seconds > 0 THEN p.call_seconds END) AS avg_seconds,"
            . ' SUM(CASE WHEN p.call_seconds > 0 THEN p.call_seconds ELSE 0 END) AS total_seconds,'
            . ' SUM(p.calls) AS calls,'
            . " AVG(CASE WHEN p.status = 'COMPLETED' AND p.is_first = 1 THEN p.score END) AS first_avg,"
            . " SUM(p.status = 'COMPLETED' AND p.score IS NOT NULL AND p.is_first = 1) AS first_scored,"
            . " AVG(CASE WHEN p.status = 'COMPLETED' AND p.is_first = 0 THEN p.score END) AS repeat_avg,"
            . " SUM(p.status = 'COMPLETED' AND p.score IS NOT NULL AND p.is_first = 0) AS repeat_scored,"
            . ' SUM(p.is_first = 0) AS repeats'
            . ' FROM (SELECT a.id, a.status, a.score, a.source, a.account_id, a.source_order_id, a.actor_id, a.call_seconds,'
            . ' ' . self::PG . ' AS pg, a.result_json IS NOT NULL AS has_result, ' . self::SERIOUS . ' AS serious, ' . self::CALLS . ' AS calls,'
            . ' NOT EXISTS (SELECT 1 FROM ' . self::T . ' e WHERE ' . self::SAME_ORDER . ' AND e.id < a.id) AS is_first'
            . $this->from($f) . ' WHERE ' . $where . ') p',
            $params,
        )->queryOne();
        $row = is_array($row) ? $row : [];

        return [
            'attempts' => Row::int($row, 'attempts'),
            'completed' => Row::int($row, 'completed'),
            'incomplete' => Row::int($row, 'incomplete'),
            'cancelled' => Row::int($row, 'cancelled'),
            'orders' => Row::int($row, 'orders'),
            'people' => Row::int($row, 'people'),
            'stores' => Row::int($row, 'stores'),
            'scored' => Row::int($row, 'scored'),
            'avgScore' => Row::floatOrNull($row, 'avg_score'),
            'perfect' => Row::int($row, 'perfect'),
            'withResult' => Row::int($row, 'with_result'),
            'serious' => Row::int($row, 'serious'),
            'withSerious' => Row::int($row, 'with_serious'),
            'timed' => Row::int($row, 'timed'),
            'avgSeconds' => Row::floatOrNull($row, 'avg_seconds', 1),
            'totalSeconds' => Row::int($row, 'total_seconds'),
            'calls' => Row::int($row, 'calls'),
            'firstAvg' => Row::floatOrNull($row, 'first_avg'),
            'firstScored' => Row::int($row, 'first_scored'),
            'repeatAvg' => Row::floatOrNull($row, 'repeat_avg'),
            'repeatScored' => Row::int($row, 'repeat_scored'),
            'repeats' => Row::int($row, 'repeats'),
        ];
    }

    /**
     * Registered people who may use AI Order Training: ACTIVE agents and trainees in the local copy of Order58's
     * users (as fresh as the last user sync) — not limited by the period or the other filters. Null when the
     * selected role is not one of theirs.
     */
    public function eligiblePeople(ReportFilters $f): ?int
    {
        $types = $this->eligibleTypes($f);

        if ($types === []) {
            return null;
        }

        return (int) $this->db->createCommand(
            'SELECT COUNT(*) FROM {{%order58_agents}} WHERE status = \'active\' AND user_type IN (' . $this->list($types) . ')',
        )->queryScalar();
    }

    /**
     * The filtered attempts per UTC hour, to be put into local days, weeks or months in PHP (the database session is
     * UTC by design; converting there would be a second notion of "today").
     *
     * @return list<array{hour: string, attempts: int, completed: int, scoreSum: float, scored: int, seconds: int, timed: int, serious: int}>
     */
    public function hourly(ReportFilters $f): array
    {
        [$where, $params] = $this->where($f, false);
        $rows = $this->db->createCommand(
            "SELECT DATE_FORMAT(a.created_at, '%Y-%m-%d %H:00:00') AS h, COUNT(*) AS attempts,"
            . " SUM(a.status = 'COMPLETED') AS completed,"
            . " SUM(CASE WHEN a.status = 'COMPLETED' THEN a.score END) AS score_sum,"
            . " SUM(a.status = 'COMPLETED' AND a.score IS NOT NULL) AS scored,"
            . " SUM(CASE WHEN a.status = 'COMPLETED' AND a.call_seconds > 0 THEN a.call_seconds ELSE 0 END) AS seconds,"
            . " SUM(a.status = 'COMPLETED' AND a.call_seconds > 0) AS timed,"
            . " SUM(CASE WHEN a.status = 'COMPLETED' THEN " . self::SERIOUS . ' ELSE 0 END) AS serious'
            . $this->from($f) . ' WHERE ' . $where . ' GROUP BY h ORDER BY h',
            $params,
        )->queryAll();

        return array_map(static fn(array $r): array => [
            'hour' => Row::string($r, 'h'),
            'attempts' => Row::int($r, 'attempts'),
            'completed' => Row::int($r, 'completed'),
            'scoreSum' => Row::floatOrNull($r, 'score_sum', 4) ?? 0.0,
            'scored' => Row::int($r, 'scored'),
            'seconds' => Row::int($r, 'seconds'),
            'timed' => Row::int($r, 'timed'),
            'serious' => Row::int($r, 'serious'),
        ], $rows);
    }

    /**
     * The filtered attempts split by one dimension (provider, order type or source), for the comparison tables.
     *
     * @param 'provider'|'type'|'source' $by
     *
     * @return list<array{key: string, attempts: int, completed: int, scored: int, avgScore: ?float, avgSeconds: ?float, withResult: int, withSerious: int, people: int}>
     */
    public function split(ReportFilters $f, string $by): array
    {
        $key = match ($by) {
            'provider' => 'a.ai_provider',
            'type' => 'COALESCE(' . self::ORDER_TYPE . ", '')",
            default => 'a.source',
        };
        [$where, $params] = $this->where($f, false);
        $rows = $this->db->createCommand(
            'SELECT ' . $key . ' AS k, COUNT(*) AS attempts,'
            . " SUM(a.status = 'COMPLETED') AS completed,"
            . " SUM(a.status = 'COMPLETED' AND a.score IS NOT NULL) AS scored,"
            . " AVG(CASE WHEN a.status = 'COMPLETED' THEN a.score END) AS avg_score,"
            . " AVG(CASE WHEN a.status = 'COMPLETED' AND a.call_seconds > 0 THEN a.call_seconds END) AS avg_seconds,"
            . " SUM(a.status = 'COMPLETED' AND a.result_json IS NOT NULL) AS with_result,"
            . " SUM(a.status = 'COMPLETED' AND " . self::SERIOUS . ' > 0) AS with_serious,'
            . ' COUNT(DISTINCT ' . self::PG . ', a.actor_id) AS people'
            . $this->from($f) . ' WHERE ' . $where . ' GROUP BY k ORDER BY attempts DESC, k',
            $params,
        )->queryAll();

        return array_map(static fn(array $r): array => [
            'key' => Row::string($r, 'k'),
            'attempts' => Row::int($r, 'attempts'),
            'completed' => Row::int($r, 'completed'),
            'scored' => Row::int($r, 'scored'),
            'avgScore' => Row::floatOrNull($r, 'avg_score'),
            'avgSeconds' => Row::floatOrNull($r, 'avg_seconds', 1),
            'withResult' => Row::int($r, 'with_result'),
            'withSerious' => Row::int($r, 'with_serious'),
            'people' => Row::int($r, 'people'),
        ], $rows);
    }

    // ------------------------------------------------------------------ people

    /**
     * One row per person (see {@see PersonKey}) with their figures over the filtered attempts — sorted, filtered by
     * band and paged in SQL. With `withInactive`, ACTIVE agents and trainees with no matching attempt are listed
     * too (their figures empty, never 0 %).
     *
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    public function people(ReportFilters $f, PerformanceBands $bands, bool $all = false, bool $listOptions = true): array
    {
        [$sql, $params] = $this->peopleSql($f, $bands, $listOptions);
        $total = (int) $this->db->createCommand('SELECT COUNT(*) FROM (' . $sql . ') c', $params)->queryScalar();
        $order = $this->order($f->sort, $f->dir, [
            'name' => 'name_sort',
            'attempts' => 'x.attempts',
            'completed' => 'x.completed',
            'orders' => 'x.orders',
            'avg' => 'x.avg_score',
            'best' => 'x.best',
            'worst' => 'x.worst',
            'latest' => 'x.latest_score',
            'first' => 'x.first_avg',
            'improvement' => 'CASE WHEN x.scored >= 2 THEN x.latest_score - x.first_score END',
            'perfect' => 'x.perfect',
            'serious' => 'x.serious',
            'avg_call' => 'x.avg_seconds',
            'total_call' => 'x.total_seconds',
            'last' => 'x.last_at',
        ], 'last') . ', x.pg, x.actor_id';
        $limit = $all ? '' : ' LIMIT ' . $f->perPage . ' OFFSET ' . (($f->page - 1) * $f->perPage);
        $rows = $this->db->createCommand('SELECT c.* FROM (' . $sql . ') c ' . str_replace('x.', 'c.', $order) . $limit, $params)->queryAll();

        return ['total' => $total, 'rows' => array_map(fn(array $r): array => $this->personRow($r, $bands), $rows)];
    }

    /**
     * The overview's two short lists, over people with enough completed, scored attempts for a band (so one lucky
     * attempt never tops the list): the highest averages, or the lowest averages below the "Good" band.
     *
     * @return list<array<string, mixed>>
     */
    public function ranked(ReportFilters $f, PerformanceBands $bands, bool $best, int $limit = 5): array
    {
        [$sql, $params] = $this->peopleSql($f, $bands, false);
        $condition = 'c.scored >= ' . $bands->minCompleted . ($best ? '' : ' AND c.avg_score < ' . $bands->good);
        $rows = $this->db->createCommand(
            'SELECT c.* FROM (' . $sql . ') c WHERE ' . $condition
            . ' ORDER BY c.avg_score ' . ($best ? 'DESC' : 'ASC') . ', c.scored DESC, c.pg, c.actor_id LIMIT ' . $limit,
            $params,
        )->queryAll();

        return array_map(fn(array $r): array => $this->personRow($r, $bands), $rows);
    }

    /**
     * The filtered completed, scored attempts, newest first (at most `$limit`) — a person's score and call-time trend.
     *
     * @return list<array{at: string, score: float, seconds: ?int, first: bool, provider: string}>
     */
    public function scores(ReportFilters $f, int $limit): array
    {
        [$where, $params] = $this->where($f, false);
        $rows = $this->db->createCommand(
            'SELECT a.created_at, a.score, a.call_seconds, a.ai_provider,'
            . ' NOT EXISTS (SELECT 1 FROM ' . self::T . ' e WHERE ' . self::SAME_ORDER . ' AND e.id < a.id) AS is_first'
            . $this->from($f) . ' WHERE ' . $where . " AND a.status = 'COMPLETED' AND a.score IS NOT NULL"
            . ' ORDER BY a.created_at DESC, a.id DESC LIMIT ' . $limit,
            $params,
        )->queryAll();

        return array_map(static fn(array $r): array => [
            'at' => Row::string($r, 'created_at'),
            'score' => (float) Row::floatOrNull($r, 'score', 1),
            'seconds' => Row::intOrNull($r, 'call_seconds'),
            'first' => Row::int($r, 'is_first') === 1,
            'provider' => Row::string($r, 'ai_provider'),
        ], $rows);
    }

    /**
     * The person's identity and all-time figures (counted attempts, whatever the filters), or null when there is no
     * such person here.
     *
     * @return array{key: PersonKey, name: string, username: string, role: string, status: string, firstAt: ?string, lastAt: ?string, attempts: int, completed: int, orders: int, stores: int, totalSeconds: int}|null
     */
    public function person(PersonKey $key): ?array
    {
        $row = $this->db->createCommand(
            'SELECT COUNT(*) AS attempts, MIN(a.created_at) AS first_at, MAX(a.created_at) AS last_at,'
            . " SUM(a.status = 'COMPLETED') AS completed,"
            . ' COUNT(DISTINCT a.source, a.account_id, a.source_order_id) AS orders,'
            . ' COUNT(DISTINCT a.account_id) AS stores,'
            . ' SUM(CASE WHEN a.call_seconds > 0 THEN a.call_seconds ELSE 0 END) AS total_seconds,'
            . " SUBSTRING_INDEX(GROUP_CONCAT(a.actor_name ORDER BY a.id DESC SEPARATOR '\\n'), '\\n', 1) AS actor_name"
            . ' FROM ' . self::T . ' a WHERE ' . self::COUNTED . ' AND a.actor_type IN (' . $this->list($key->actorTypes()) . ') AND a.actor_id = :id',
            [':id' => $key->id],
        )->queryOne();
        $row = is_array($row) ? $row : [];
        $names = $this->names([$key]);
        $identity = $names[$key->toString()] ?? null;

        if (Row::int($row, 'attempts') === 0 && $identity === null) {
            return null;
        }

        $fallback = Row::stringOrNull($row, 'actor_name');

        return [
            'key' => $key,
            'name' => $identity['name'] ?? ($fallback ?? 'Unknown person'),
            'username' => $identity['username'] ?? '',
            'role' => $identity['role'] ?? self::roleLabel($key->group, null),
            'status' => $identity['status'] ?? '—',
            'firstAt' => Row::stringOrNull($row, 'first_at'),
            'lastAt' => Row::stringOrNull($row, 'last_at'),
            'attempts' => Row::int($row, 'attempts'),
            'completed' => Row::int($row, 'completed'),
            'orders' => Row::int($row, 'orders'),
            'stores' => Row::int($row, 'stores'),
            'totalSeconds' => Row::int($row, 'total_seconds'),
        ];
    }

    /**
     * Names, usernames, roles and account statuses for some people (Order58's user list for agents, trainees and
     * operation users; `admin_users` for administrators).
     *
     * @param list<PersonKey> $keys
     *
     * @return array<string, array{name: string, username: string, role: string, status: string}>
     */
    public function names(array $keys): array
    {
        $order58 = $admins = [];

        foreach ($keys as $key) {
            if ($key->group === PersonKey::ADMIN) {
                $admins[] = $key->id;
            } else {
                $order58[] = $key->id;
            }
        }

        $out = [];

        if ($order58 !== []) {
            foreach ($this->db->createCommand(
                'SELECT admin_id, username, first_name, last_name, user_type, status FROM {{%order58_agents}} WHERE admin_id IN (' . $this->ints($order58) . ')',
            )->queryAll() as $r) {
                $name = trim(Row::string($r, 'first_name') . ' ' . Row::string($r, 'last_name'));
                $entry = [
                    'name' => $name !== '' ? $name : Row::string($r, 'username'),
                    'username' => Row::string($r, 'username'),
                    'role' => self::roleLabel(PersonKey::PERSON, Row::stringOrNull($r, 'user_type')),
                    'status' => self::statusLabel(Row::stringOrNull($r, 'status')),
                ];
                foreach ([PersonKey::PERSON, PersonKey::OPERATION] as $group) {
                    $out[$group . ':' . Row::int($r, 'admin_id')] = $entry;
                }
            }
        }

        if ($admins !== []) {
            foreach ($this->db->createCommand('SELECT id, username FROM {{%admin_users}} WHERE id IN (' . $this->ints($admins) . ')')->queryAll() as $r) {
                $out[PersonKey::ADMIN . ':' . Row::int($r, 'id')] = [
                    'name' => Row::string($r, 'username'),
                    'username' => Row::string($r, 'username'),
                    'role' => 'Administrator',
                    'status' => '—',
                ];
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ stores

    /**
     * One row per store over the filtered attempts — sorted and paged in SQL.
     *
     * @return array{total: int, rows: list<array{store: int, name: string, people: int, attempts: int, orders: int, completed: int, incomplete: int, cancelled: int, scored: int, avgScore: ?float, best: ?float, worst: ?float, avgSeconds: ?float, totalSeconds: int, perfect: int, serious: int, withSerious: int, lastAt: ?string}>}
     */
    public function stores(ReportFilters $f, bool $all = false): array
    {
        [$where, $params] = $this->where($f, false);
        $inner = 'SELECT a.account_id,'
            . ' COUNT(DISTINCT ' . self::PG . ', a.actor_id) AS people,'
            . ' COUNT(*) AS attempts,'
            . ' COUNT(DISTINCT a.source, a.account_id, a.source_order_id) AS orders,'
            . " SUM(a.status = 'COMPLETED') AS completed,"
            . " SUM(a.status IN ('OPEN', 'AWAITING')) AS incomplete,"
            . " SUM(a.status = 'CANCELLED') AS cancelled,"
            . " SUM(a.status = 'COMPLETED' AND a.score IS NOT NULL) AS scored,"
            . " AVG(CASE WHEN a.status = 'COMPLETED' THEN a.score END) AS avg_score,"
            . " MAX(CASE WHEN a.status = 'COMPLETED' THEN a.score END) AS best,"
            . " MIN(CASE WHEN a.status = 'COMPLETED' THEN a.score END) AS worst,"
            . " AVG(CASE WHEN a.status = 'COMPLETED' AND a.call_seconds > 0 THEN a.call_seconds END) AS avg_seconds,"
            . ' SUM(CASE WHEN a.call_seconds > 0 THEN a.call_seconds ELSE 0 END) AS total_seconds,'
            . " SUM(a.status = 'COMPLETED' AND a.score >= 100) AS perfect,"
            . " SUM(CASE WHEN a.status = 'COMPLETED' THEN " . self::SERIOUS . ' ELSE 0 END) AS serious,'
            . " SUM(a.status = 'COMPLETED' AND " . self::SERIOUS . ' > 0) AS with_serious,'
            . ' MAX(a.created_at) AS last_at'
            . $this->from($f) . ' WHERE ' . $where . ' GROUP BY a.account_id';
        $total = (int) $this->db->createCommand('SELECT COUNT(*) FROM (' . $inner . ') c', $params)->queryScalar();
        $order = $this->order($f->sort, $f->dir, [
            'name' => 's.name',
            'people' => 'x.people',
            'attempts' => 'x.attempts',
            'orders' => 'x.orders',
            'completed' => 'x.completed',
            'avg' => 'x.avg_score',
            'avg_call' => 'x.avg_seconds',
            'total_call' => 'x.total_seconds',
            'perfect' => 'x.perfect',
            'serious' => 'x.serious',
            'last' => 'x.last_at',
        ], 'attempts') . ', x.account_id';
        $limit = $all ? '' : ' LIMIT ' . $f->perPage . ' OFFSET ' . (($f->page - 1) * $f->perPage);
        $rows = $this->db->createCommand(
            'SELECT x.*, s.name FROM (' . $inner . ') x LEFT JOIN {{%order58_stores}} s ON s.source_id = x.account_id ' . $order . $limit,
            $params,
        )->queryAll();

        return ['total' => $total, 'rows' => array_map(static fn(array $r): array => [
            'store' => Row::int($r, 'account_id'),
            'name' => Row::stringOrNull($r, 'name') ?? 'Store ' . Row::int($r, 'account_id'),
            'people' => Row::int($r, 'people'),
            'attempts' => Row::int($r, 'attempts'),
            'orders' => Row::int($r, 'orders'),
            'completed' => Row::int($r, 'completed'),
            'incomplete' => Row::int($r, 'incomplete'),
            'cancelled' => Row::int($r, 'cancelled'),
            'scored' => Row::int($r, 'scored'),
            'avgScore' => Row::floatOrNull($r, 'avg_score'),
            'best' => Row::floatOrNull($r, 'best'),
            'worst' => Row::floatOrNull($r, 'worst'),
            'avgSeconds' => Row::floatOrNull($r, 'avg_seconds', 1),
            'totalSeconds' => Row::int($r, 'total_seconds'),
            'perfect' => Row::int($r, 'perfect'),
            'serious' => Row::int($r, 'serious'),
            'withSerious' => Row::int($r, 'with_serious'),
            'lastAt' => Row::stringOrNull($r, 'last_at'),
        ], $rows)];
    }

    /** The store's name, or null when it has no counted attempt and is not in the store list. */
    public function storeName(int $store): ?string
    {
        $name = $this->db->createCommand('SELECT name FROM {{%order58_stores}} WHERE source_id = :id', [':id' => $store])->queryScalar();

        return is_scalar($name) && (string) $name !== '' ? (string) $name : null;
    }

    // ------------------------------------------------------------------ attempts

    /**
     * The filtered attempts, one row each — sorted and paged in SQL; the attempt number is computed for the page only.
     *
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    public function attempts(ReportFilters $f): array
    {
        [$where, $params] = $this->where($f, true);
        $total = (int) $this->db->createCommand('SELECT COUNT(*)' . $this->from($f) . ' WHERE ' . $where, $params)->queryScalar();
        $order = $this->order($f->sort, $f->dir, [
            'started' => 'a.created_at',
            'score' => 'a.score',
            'call' => 'a.call_seconds',
            'serious' => self::SERIOUS,
            'store' => 's.name',
            'person' => self::NAME,
            'order' => 'a.source_order_id',
            'provider' => 'a.ai_provider',
        ], 'started') . ', a.id DESC';
        $rows = $this->db->createCommand(
            $this->attemptSelect() . ' WHERE ' . $where . ' ' . $order . ' LIMIT ' . $f->perPage . ' OFFSET ' . (($f->page - 1) * $f->perPage),
            $params,
        )->queryAll();

        return ['total' => $total, 'rows' => array_map(fn(array $r): array => $this->attemptRow($r), $rows)];
    }

    /**
     * A chunk of the filtered attempts for an export, newest first, after `$beforeId` (keyset paging — an export
     * never holds the whole list in memory and never skips or repeats a row).
     *
     * @return list<array<string, mixed>>
     */
    public function attemptChunk(ReportFilters $f, ?int $beforeId, int $limit = 500): array
    {
        [$where, $params] = $this->where($f, true);

        if ($beforeId !== null) {
            $where .= ' AND a.id < :before';
            $params[':before'] = $beforeId;
        }

        $rows = $this->db->createCommand($this->attemptSelect() . ' WHERE ' . $where . ' ORDER BY a.id DESC LIMIT ' . $limit, $params)->queryAll();

        return array_map(fn(array $r): array => $this->attemptRow($r), $rows);
    }

    // ------------------------------------------------------------------ order differences

    /**
     * Mistake Analysis: each {@see MistakeCategory} over the filtered COMPLETED attempts that have a stored result —
     * occurrences, attempts affected, people affected, the attempts it could apply to, and its top stores and people.
     *
     * @return array{attempts: int, categories: list<array{category: MistakeCategory, occurrences: int, attempts: int, people: int, applicable: int}>, byStore: array<string, list<array{store: int, name: string, occurrences: int, attempts: int}>>, byPerson: array<string, list<array{key: PersonKey, name: string, occurrences: int, attempts: int}>>, storeTop: array<int, ?MistakeCategory>}
     */
    public function mistakes(ReportFilters $f): array
    {
        [$perAttempt, $params] = $this->perAttemptDifferences($f);
        $select = ['COUNT(*) AS attempts'];

        foreach (self::categoryExpressions() as $key => [$occurrences, $applies]) {
            $select[] = 'SUM(' . $occurrences . ') AS ' . $key . '_n';
            $select[] = 'SUM(' . $occurrences . ' > 0) AS ' . $key . '_a';
            $select[] = 'COUNT(DISTINCT CASE WHEN ' . $occurrences . " > 0 THEN CONCAT(t.pg, ':', t.actor_id) END) AS " . $key . '_p';
            $select[] = 'SUM(' . $applies . ') AS ' . $key . '_app';
        }

        $row = $this->db->createCommand('SELECT ' . implode(', ', $select) . ' FROM (' . $perAttempt . ') t', $params)->queryOne();
        $row = is_array($row) ? $row : [];
        $categories = [];

        foreach (MistakeCategory::cases() as $category) {
            $key = $category->value;
            $categories[] = [
                'category' => $category,
                'occurrences' => Row::int($row, $key . '_n'),
                'attempts' => Row::int($row, $key . '_a'),
                'people' => Row::int($row, $key . '_p'),
                'applicable' => Row::int($row, $key . '_app'),
            ];
        }

        [$byStore, $storeTop] = $this->differencesByStore($perAttempt, $params);

        return [
            'attempts' => Row::int($row, 'attempts'),
            'categories' => $categories,
            'byStore' => $byStore,
            'byPerson' => $this->differencesByPerson($perAttempt, $params),
            'storeTop' => $storeTop,
        ];
    }

    // ------------------------------------------------------------------ AI providers

    /**
     * AI Provider Performance: per provider (or provider + model, or + prompt version) — the attempts and their
     * trainees' results, the order mix behind them, and the conversation measurements each call stored (latency
     * samples measured in the browser, errors, reconnects, interruptions, token usage as reported).
     *
     * @param 'provider'|'model'|'prompt' $group
     *
     * @return list<array<string, mixed>>
     */
    public function providers(ReportFilters $f, string $group): array
    {
        [$where, $params] = $this->where($f, false);
        $keys = ['a.ai_provider'];

        if ($group !== 'provider') {
            $keys[] = "COALESCE(a.ai_model, '')";
        }

        if ($group === 'prompt') {
            $keys[] = 'COALESCE(' . self::PROMPT . ", '')";
        }

        $cols = [];
        foreach ($keys as $i => $expression) {
            $cols[] = $expression . ' AS k' . $i;
        }

        $groupBy = implode(', ', array_map(static fn(int $i): string => 'k' . $i, array_keys($keys)));
        $base = $this->db->createCommand(
            'SELECT ' . implode(', ', $cols) . ', COUNT(*) AS attempts,'
            . ' COUNT(DISTINCT ' . self::PG . ', a.actor_id) AS people,'
            . ' COUNT(DISTINCT a.account_id) AS stores,'
            . " SUM(a.status = 'COMPLETED') AS completed,"
            . " SUM(a.status IN ('OPEN', 'AWAITING')) AS incomplete,"
            . " SUM(a.status = 'CANCELLED') AS cancelled,"
            . " SUM(a.status = 'COMPLETED' AND a.score IS NOT NULL) AS scored,"
            . " AVG(CASE WHEN a.status = 'COMPLETED' THEN a.score END) AS avg_score,"
            . " AVG(CASE WHEN a.status = 'COMPLETED' AND a.call_seconds > 0 THEN a.call_seconds END) AS avg_seconds,"
            . ' SUM(' . self::CALLS . ') AS calls,'
            . " SUM(a.status = 'COMPLETED' AND a.result_json IS NOT NULL) AS with_result,"
            . " SUM(a.status = 'COMPLETED' AND " . self::SERIOUS . ' > 0) AS with_serious,'
            . ' SUM(' . self::ORDER_TYPE . " = 'delivery') AS delivery,"
            . " AVG(JSON_LENGTH(a.scenario_json, '$.items')) AS avg_items"
            . $this->from($f) . ' WHERE ' . $where . ' GROUP BY ' . $groupBy . ' ORDER BY ' . $groupBy,
            $params,
        )->queryAll();

        $calls = $this->keyed($this->db->createCommand(
            'SELECT ' . implode(', ', $cols) . ', COUNT(*) AS metric_calls,'
            . " SUM(m.err IS NOT NULL AND m.err <> '') AS errors,"
            . ' SUM(COALESCE(m.reconnects, 0)) AS reconnects,'
            . ' SUM(COALESCE(m.go_away, 0)) AS go_away,'
            . ' SUM(COALESCE(m.interruptions, 0)) AS interruptions,'
            . ' SUM(COALESCE(m.tool_failures, 0)) AS tool_failures,'
            . ' SUM(COALESCE(m.empty_transcripts, 0)) AS empty_transcripts,'
            . ' AVG(m.connect_ms) AS connect_ms,'
            . ' SUM(COALESCE(m.total_tokens, 0)) AS tokens,'
            . ' SUM(COALESCE(m.usage_reports, 0) > 0) AS token_calls'
            . $this->from($f)
            . " JOIN JSON_TABLE(a.state_json, '$.metrics.*' COLUMNS ("
            . "err VARCHAR(255) PATH '$.error', reconnects INT PATH '$.reconnects', go_away INT PATH '$.goAway',"
            . " interruptions INT PATH '$.interruptions', tool_failures INT PATH '$.toolFailures',"
            . " empty_transcripts INT PATH '$.emptyTranscripts', connect_ms INT PATH '$.connectMs',"
            . " total_tokens BIGINT PATH '$.usage.totalTokens', usage_reports INT PATH '$.usage.reports')) m"
            . ' WHERE ' . $where . ' GROUP BY ' . $groupBy,
            $params,
        )->queryAll(), count($keys));

        $latency = $this->keyed($this->db->createCommand(
            'SELECT ' . implode(', ', array_map(static fn(int $i): string => 'z.k' . $i, array_keys($keys))) . ', COUNT(*) AS n, AVG(z.v) AS avg_ms,'
            . ' MIN(CASE WHEN z.rn >= CEIL(0.5 * z.cnt) THEN z.v END) AS median_ms,'
            . ' MIN(CASE WHEN z.rn >= CEIL(0.95 * z.cnt) THEN z.v END) AS p95_ms'
            . ' FROM (SELECT ' . implode(', ', $cols) . ', l.v,'
            . ' ROW_NUMBER() OVER (PARTITION BY ' . implode(', ', $keys) . ' ORDER BY l.v) AS rn,'
            . ' COUNT(*) OVER (PARTITION BY ' . implode(', ', $keys) . ') AS cnt'
            . $this->from($f) . " JOIN JSON_TABLE(a.state_json, '$.metrics.*.latencyMs[*]' COLUMNS (v INT PATH '$')) l"
            . ' WHERE ' . $where . ' AND l.v IS NOT NULL) z GROUP BY ' . implode(', ', array_map(static fn(int $i): string => 'z.k' . $i, array_keys($keys))),
            $params,
        )->queryAll(), count($keys));

        $endings = [];
        foreach ($this->db->createCommand(
            'SELECT ' . implode(', ', $cols) . ', a.call_end_reason AS reason, COUNT(*) AS n'
            . $this->from($f) . ' WHERE ' . $where . ' AND a.call_end_reason IS NOT NULL GROUP BY ' . $groupBy . ', reason ORDER BY n DESC',
            $params,
        )->queryAll() as $r) {
            $endings[self::groupKey($r, count($keys))][Row::string($r, 'reason')] = Row::int($r, 'n');
        }

        $out = [];
        foreach ($base as $r) {
            $key = self::groupKey($r, count($keys));
            $c = $calls[$key] ?? [];
            $l = $latency[$key] ?? [];
            $out[] = [
                'provider' => Row::string($r, 'k0'),
                'model' => count($keys) > 1 ? Row::string($r, 'k1') : null,
                'prompt' => count($keys) > 2 ? Row::string($r, 'k2') : null,
                'attempts' => Row::int($r, 'attempts'),
                'people' => Row::int($r, 'people'),
                'stores' => Row::int($r, 'stores'),
                'completed' => Row::int($r, 'completed'),
                'incomplete' => Row::int($r, 'incomplete'),
                'cancelled' => Row::int($r, 'cancelled'),
                'scored' => Row::int($r, 'scored'),
                'avgScore' => Row::floatOrNull($r, 'avg_score'),
                'avgSeconds' => Row::floatOrNull($r, 'avg_seconds', 1),
                'calls' => Row::int($r, 'calls'),
                'withResult' => Row::int($r, 'with_result'),
                'withSerious' => Row::int($r, 'with_serious'),
                'delivery' => Row::int($r, 'delivery'),
                'avgItems' => Row::floatOrNull($r, 'avg_items', 1),
                'metricCalls' => Row::int($c, 'metric_calls'),
                'errors' => Row::int($c, 'errors'),
                'reconnects' => Row::int($c, 'reconnects'),
                'goAway' => Row::int($c, 'go_away'),
                'interruptions' => Row::int($c, 'interruptions'),
                'toolFailures' => Row::int($c, 'tool_failures'),
                'emptyTranscripts' => Row::int($c, 'empty_transcripts'),
                'connectMs' => Row::floatOrNull($c, 'connect_ms', 0),
                'tokens' => Row::int($c, 'tokens'),
                'tokenCalls' => Row::int($c, 'token_calls'),
                'latencyN' => Row::int($l, 'n'),
                'latencyAvg' => Row::floatOrNull($l, 'avg_ms', 0),
                'latencyMedian' => Row::floatOrNull($l, 'median_ms', 0),
                'latencyP95' => Row::floatOrNull($l, 'p95_ms', 0),
                'endings' => $endings[$key] ?? [],
            ];
        }

        return $out;
    }

    // ------------------------------------------------------------------ internals

    /**
     * The WHERE of the filtered, counted attempts (alias `a`; `g`/`u` when searching by name — see {@see from()}).
     *
     * @return array{0: string, 1: array<non-empty-string, int|string>}
     */
    private function where(ReportFilters $f, bool $withMistake): array
    {
        $sql = [self::COUNTED, 'a.created_at >= :from', 'a.created_at < :to'];
        $params = $this->period($f);

        if ($f->person !== null) {
            $sql[] = 'a.actor_type IN (' . $this->list($f->person->actorTypes()) . ') AND a.actor_id = :person';
            $params[':person'] = $f->person->id;
        } else {
            $types = match ($f->role) {
                '' => ['AGENT', 'TRAINEE'],
                'agent' => ['AGENT'],
                'trainee' => ['TRAINEE'],
                'operation' => ['OPERATION'],
                'admin' => ['ADMIN'],
                default => [],
            };
            if ($types !== []) {
                $sql[] = 'a.actor_type IN (' . $this->list($types) . ')';
            }
        }

        if ($f->search !== '') {
            $sql[] = "(g.username LIKE :q OR CONCAT_WS(' ', g.first_name, g.last_name) LIKE :q OR u.username LIKE :q OR a.actor_name LIKE :q)";
            $params[':q'] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $f->search) . '%';
        }

        if ($f->store !== null) {
            $sql[] = 'a.account_id = :store';
            $params[':store'] = $f->store;
        }

        if ($f->order !== null) {
            $sql[] = 'a.source_order_id = :order';
            $params[':order'] = $f->order;
        }

        if ($f->orderType !== null) {
            $sql[] = self::ORDER_TYPE . ' = :type';
            $params[':type'] = $f->orderType;
        }

        if ($f->recording !== null) {
            $sql[] = '(' . self::RECORDING_PLAYABLE . ') ' . ($f->recording === 'available' ? '> 0' : '= 0');
        }

        if ($f->source !== null) {
            $sql[] = 'a.source = :source';
            $params[':source'] = $f->source;
        }

        if ($f->provider !== null) {
            $sql[] = 'a.ai_provider = :provider';
            $params[':provider'] = $f->provider;
        }

        if ($f->model !== null) {
            if ($f->model === ReportFilters::NONE) {
                $sql[] = 'a.ai_model IS NULL';
            } else {
                $sql[] = 'a.ai_model = :model';
                $params[':model'] = $f->model;
            }
        }

        if ($f->prompt !== null) {
            if ($f->prompt === ReportFilters::NONE) {
                $sql[] = "JSON_EXTRACT(a.state_json, '$.prompts') IS NULL";
            } else {
                $sql[] = "JSON_CONTAINS(JSON_EXTRACT(a.state_json, '$.prompts.*'), JSON_QUOTE(:prompt))";
                $params[':prompt'] = $f->prompt;
            }
        }

        $status = match ($f->status) {
            'completed' => "a.status = 'COMPLETED'",
            'incomplete' => "a.status IN ('OPEN', 'AWAITING')",
            'cancelled' => "a.status = 'CANCELLED'",
            default => null,
        };
        if ($status !== null) {
            $sql[] = $status;
        }

        if ($f->attemptKind !== null) {
            $first = 'NOT EXISTS (SELECT 1 FROM ' . self::T . ' e WHERE ' . self::SAME_ORDER . ' AND e.id < a.id)';
            $sql[] = $f->attemptKind === 'first' ? $first : 'NOT ' . $first;
        }

        if ($f->scoreMin !== null) {
            $sql[] = "a.status = 'COMPLETED' AND a.score >= :score_min";
            $params[':score_min'] = $f->scoreMin;
        }

        if ($f->scoreMax !== null) {
            $sql[] = "a.status = 'COMPLETED' AND a.score <= :score_max";
            $params[':score_max'] = $f->scoreMax;
        }

        // Login as User attempts (an administrator signed in as the trainee) are not the trainee's own work: left out
        // unless asked for.
        if ($f->asUser === null) {
            $sql[] = 'a.impersonation_session_id IS NULL';
        } elseif ($f->asUser === 'only') {
            $sql[] = 'a.impersonation_session_id IS NOT NULL';
        }

        if ($withMistake && $f->mistake !== null) {
            $sql[] = $f->mistake->condition();
        }

        return [implode(' AND ', $sql), $params];
    }

    /** @return array<non-empty-string, string> */
    private function period(ReportFilters $f): array
    {
        return [
            ':from' => $f->range->startUtc->format('Y-m-d H:i:s'),
            ':to' => $f->range->endUtcExclusive->format('Y-m-d H:i:s'),
        ];
    }

    /** The attempts table (alias `a`), with the people tables when a name search needs them. */
    private function from(ReportFilters $f): string
    {
        return ' FROM ' . self::T . ' a' . ($f->search !== '' ? self::PEOPLE_JOIN : '');
    }

    /** @return list<string> the Order58 user types that count as registered for the selected role */
    private function eligibleTypes(ReportFilters $f): array
    {
        return match ($f->role) {
            '', 'all' => self::ELIGIBLE_TYPES,
            'agent' => ['agent'],
            'trainee' => ['trainee'],
            default => [],
        };
    }

    /**
     * @param array<string, string> $sortable sort key => SQL expression
     */
    private function order(string $sort, string $dir, array $sortable, string $default): string
    {
        $key = array_key_exists($sort, $sortable) ? $sort : $default;
        $expression = $sortable[$key];
        $direction = $sort === '' ? ($key === 'name' ? 'ASC' : 'DESC') : ($dir === 'asc' ? 'ASC' : 'DESC');

        // Missing values last whichever way the column is sorted: "no score" is not the lowest score.
        return 'ORDER BY (' . $expression . ') IS NULL, ' . $expression . ' ' . $direction;
    }

    /** @param list<string> $values fixed vocabulary only (never user input) */
    private function list(array $values): string
    {
        return implode(', ', array_map(static fn(string $v): string => "'" . str_replace("'", "''", $v) . "'", $values));
    }

    /** @param list<int> $values */
    private function ints(array $values): string
    {
        return implode(', ', array_map(static fn(int $v): string => (string) $v, $values));
    }

    /**
     * The people query (grouped and, when asked, with the active agents and trainees who have no matching attempt),
     * filtered by band — without order or limit.
     *
     * @return array{0: string, 1: array<non-empty-string, int|string>}
     */
    private function peopleSql(ReportFilters $f, PerformanceBands $bands, bool $listOptions = true): array
    {
        [$where, $params] = $this->where($f, false);
        $completedScored = "a.status = 'COMPLETED' AND a.score IS NOT NULL";
        $inner = 'SELECT a.id, a.actor_id, a.actor_name, a.source, a.account_id, a.source_order_id, a.status, a.score,'
            . ' a.call_seconds, a.created_at, ' . self::PG . ' AS pg, ' . self::SERIOUS . ' AS serious,'
            . ' NOT EXISTS (SELECT 1 FROM ' . self::T . ' e WHERE ' . self::SAME_ORDER . ' AND e.id < a.id) AS is_first,'
            . ' CASE WHEN ' . $completedScored . ' THEN ROW_NUMBER() OVER (PARTITION BY ' . self::PG . ', a.actor_id, (' . $completedScored . ') ORDER BY a.created_at, a.id) END AS c_asc,'
            . ' CASE WHEN ' . $completedScored . ' THEN ROW_NUMBER() OVER (PARTITION BY ' . self::PG . ', a.actor_id, (' . $completedScored . ') ORDER BY a.created_at DESC, a.id DESC) END AS c_desc'
            . $this->from($f) . ' WHERE ' . $where;
        $grouped = 'SELECT p.pg, p.actor_id, COUNT(*) AS attempts,'
            . " SUM(p.status = 'COMPLETED') AS completed,"
            . " SUM(p.status IN ('OPEN', 'AWAITING')) AS incomplete,"
            . " SUM(p.status = 'CANCELLED') AS cancelled,"
            . ' COUNT(DISTINCT p.source, p.account_id, p.source_order_id) AS orders,'
            . ' SUM(p.is_first = 0) AS repeats,'
            . " SUM(p.status = 'COMPLETED' AND p.score IS NOT NULL) AS scored,"
            . " AVG(CASE WHEN p.status = 'COMPLETED' THEN p.score END) AS avg_score,"
            . " MAX(CASE WHEN p.status = 'COMPLETED' THEN p.score END) AS best,"
            . " MIN(CASE WHEN p.status = 'COMPLETED' THEN p.score END) AS worst,"
            . ' MAX(CASE WHEN p.c_asc = 1 THEN p.score END) AS first_score,'
            . ' MAX(CASE WHEN p.c_desc = 1 THEN p.score END) AS latest_score,'
            . " AVG(CASE WHEN p.status = 'COMPLETED' AND p.is_first = 1 THEN p.score END) AS first_avg,"
            . " SUM(p.status = 'COMPLETED' AND p.score >= 100) AS perfect,"
            . " SUM(CASE WHEN p.status = 'COMPLETED' THEN p.serious ELSE 0 END) AS serious,"
            . " SUM(p.status = 'COMPLETED' AND p.serious > 0) AS with_serious,"
            . " AVG(CASE WHEN p.status = 'COMPLETED' AND p.call_seconds > 0 THEN p.call_seconds END) AS avg_seconds,"
            . ' SUM(CASE WHEN p.call_seconds > 0 THEN p.call_seconds ELSE 0 END) AS total_seconds,'
            . ' COUNT(DISTINCT p.account_id) AS stores,'
            . ' MIN(p.created_at) AS first_at,'
            . ' MAX(p.created_at) AS last_at,'
            . " SUBSTRING_INDEX(GROUP_CONCAT(p.actor_name ORDER BY p.id DESC SEPARATOR '\\n'), '\\n', 1) AS actor_name"
            . ' FROM (' . $inner . ') p GROUP BY p.pg, p.actor_id';

        $union = '';
        $types = $listOptions && $f->person === null && $f->withInactive ? $this->eligibleTypes($f) : [];
        if ($types !== []) {
            // Active agents and trainees with no matching attempt: every figure empty (never 0 %).
            [$noneWhere, $noneParams] = $this->where($f, false);
            foreach ($noneParams as $name => $value) {
                $params[$name] = $value;
            }
            $union = " UNION ALL SELECT 'person', g2.admin_id, 0, 0, 0, 0, 0, 0, 0, NULL, NULL, NULL, NULL, NULL, NULL, 0, 0, 0, NULL, 0, 0, NULL, NULL, NULL"
                . ' FROM {{%order58_agents}} g2 WHERE g2.status = \'active\' AND g2.user_type IN (' . $this->list($types) . ')'
                . ($f->search !== '' ? " AND (g2.username LIKE :q OR CONCAT_WS(' ', g2.first_name, g2.last_name) LIKE :q)" : '')
                . " AND NOT EXISTS (SELECT 1 FROM " . self::T . ' a' . ($f->search !== '' ? self::PEOPLE_JOIN : '')
                . " WHERE a.actor_type IN ('AGENT', 'TRAINEE') AND a.actor_id = g2.admin_id AND " . $noneWhere . ')';
        }

        $band = $listOptions ? $this->bandCondition($f->band, $bands) : null;
        $sql = 'SELECT x.*, g.username AS g_username, g.first_name AS g_first, g.last_name AS g_last, g.user_type AS g_type,'
            . ' g.status AS g_status, u.username AS u_username,'
            . " COALESCE(NULLIF(TRIM(CONCAT_WS(' ', g.first_name, g.last_name)), ''), g.username, u.username, x.actor_name) AS name_sort"
            . ' FROM (' . $grouped . $union . ') x'
            . " LEFT JOIN {{%order58_agents}} g ON x.pg IN ('person', 'operation') AND g.admin_id = x.actor_id"
            . " LEFT JOIN {{%admin_users}} u ON x.pg = 'admin' AND u.id = x.actor_id"
            . ($band !== null ? ' WHERE ' . $band : '');

        return [$sql, $params];
    }

    private function bandCondition(?PerformanceBand $band, PerformanceBands $bands): ?string
    {
        $min = $bands->minCompleted;

        return match ($band) {
            null => null,
            PerformanceBand::NoTraining => 'x.scored = 0',
            PerformanceBand::InsufficientData => 'x.scored > 0 AND x.scored < ' . $min,
            PerformanceBand::Excellent => 'x.scored >= ' . $min . ' AND x.avg_score >= ' . $bands->excellent,
            PerformanceBand::Good => 'x.scored >= ' . $min . ' AND x.avg_score >= ' . $bands->good . ' AND x.avg_score < ' . $bands->excellent,
            PerformanceBand::NeedsImprovement => 'x.scored >= ' . $min . ' AND x.avg_score >= ' . $bands->needsImprovement . ' AND x.avg_score < ' . $bands->good,
            PerformanceBand::RequiresTraining => 'x.scored >= ' . $min . ' AND x.avg_score < ' . $bands->needsImprovement,
        };
    }

    /**
     * @param array<array-key, mixed> $r
     *
     * @return array<string, mixed>
     */
    private function personRow(array $r, PerformanceBands $bands): array
    {
        $group = Row::string($r, 'pg');
        $key = PersonKey::of($group, Row::int($r, 'actor_id'));
        $name = Row::stringOrNull($r, 'name_sort') ?? ('Unknown ' . ($key?->toString() ?? ''));
        $scored = Row::int($r, 'scored');
        $avg = Row::floatOrNull($r, 'avg_score');
        $first = Row::floatOrNull($r, 'first_score');
        $latest = Row::floatOrNull($r, 'latest_score');

        return [
            'key' => $key,
            'name' => $name,
            'username' => Row::stringOrNull($r, 'g_username') ?? Row::stringOrNull($r, 'u_username') ?? '',
            'role' => $group === PersonKey::ADMIN ? 'Administrator' : self::roleLabel($group, Row::stringOrNull($r, 'g_type')),
            'status' => $group === PersonKey::ADMIN ? '—' : self::statusLabel(Row::stringOrNull($r, 'g_status')),
            'attempts' => Row::int($r, 'attempts'),
            'completed' => Row::int($r, 'completed'),
            'incomplete' => Row::int($r, 'incomplete'),
            'cancelled' => Row::int($r, 'cancelled'),
            'orders' => Row::int($r, 'orders'),
            'repeats' => Row::int($r, 'repeats'),
            'scored' => $scored,
            'avgScore' => $avg,
            'best' => Row::floatOrNull($r, 'best'),
            'worst' => Row::floatOrNull($r, 'worst'),
            'firstScore' => $first,
            'latestScore' => $latest,
            'improvement' => $scored >= 2 && $first !== null && $latest !== null ? round($latest - $first, 1) : null,
            'firstAvg' => Row::floatOrNull($r, 'first_avg'),
            'perfect' => Row::int($r, 'perfect'),
            'serious' => Row::int($r, 'serious'),
            'withSerious' => Row::int($r, 'with_serious'),
            'avgSeconds' => Row::floatOrNull($r, 'avg_seconds', 1),
            'totalSeconds' => Row::int($r, 'total_seconds'),
            'stores' => Row::int($r, 'stores'),
            'firstAt' => Row::stringOrNull($r, 'first_at'),
            'lastAt' => Row::stringOrNull($r, 'last_at'),
            'band' => $bands->classify($avg, $scored),
        ];
    }

    private function attemptSelect(): string
    {
        return 'SELECT a.id, a.public_id, a.actor_type, a.actor_id, a.actor_name, a.source, a.account_id, a.source_order_id,'
            . ' a.status, a.call_status, a.score, a.call_seconds, a.created_at, a.call_started_at, a.finished_at, a.ai_provider,'
            . ' a.ai_model, a.call_end_reason, a.impersonation_session_id,'
            . ' ' . self::SERIOUS . ' AS serious, ' . self::ORDER_TYPE . ' AS order_type, ' . self::PROMPT . ' AS prompt,'
            . ' ' . self::CALLS . ' AS calls, s.name AS store_name, COALESCE(oo.total_amount, co.total_amount) AS order_total,'
            . ' d.demo_order_id AS practice_order, d.total_amount AS practice_total, ' . self::NAME . ' AS person_name,'
            . ' (SELECT COUNT(*) FROM ' . self::T . ' e WHERE ' . self::SAME_ORDER . ' AND e.id <= a.id) AS attempt_no,'
            . ' a.recording_selected, (' . self::RECORDING_PLAYABLE . ') AS recording_playable,'
            . " (SELECT COUNT(*) FROM {{%ai_training_call_recordings}} rc WHERE rc.attempt_id = a.id AND rc.status = 'recording' AND rc.updated_at >= UTC_TIMESTAMP() - INTERVAL " . self::RECORDING_STALE_SECONDS . ' SECOND) AS recording_open'
            . ' FROM ' . self::T . ' a'
            . ' LEFT JOIN {{%order58_stores}} s ON s.source_id = a.account_id'
            . " LEFT JOIN {{%ai_training_original_orders}} oo ON a.source = 'original' AND oo.account_id = a.account_id AND oo.source_order_id = a.source_order_id"
            . " LEFT JOIN {{%order58_orders}} co ON a.source = 'case' AND co.account_id = a.account_id AND co.source_order_id = a.source_order_id"
            . ' LEFT JOIN {{%order_testing_demo_orders}} d ON d.id = a.demo_order_id'
            . self::PEOPLE_JOIN;
    }

    /**
     * @param array<array-key, mixed> $r
     *
     * @return array<string, mixed>
     */
    private function attemptRow(array $r): array
    {
        $type = Row::string($r, 'actor_type');

        return [
            'id' => Row::int($r, 'id'),
            'publicId' => Row::string($r, 'public_id'),
            'person' => PersonKey::forActor($type, Row::int($r, 'actor_id')),
            'personName' => Row::stringOrNull($r, 'person_name') ?? 'Unknown',
            'actorType' => $type,
            'source' => Row::string($r, 'source'),
            'store' => Row::int($r, 'account_id'),
            'storeName' => Row::stringOrNull($r, 'store_name') ?? 'Store ' . Row::int($r, 'account_id'),
            'order' => Row::int($r, 'source_order_id'),
            'attemptNo' => Row::int($r, 'attempt_no'),
            'status' => Row::string($r, 'status'),
            'callStatus' => Row::string($r, 'call_status'),
            'score' => Row::floatOrNull($r, 'score', 1),
            'serious' => Row::string($r, 'status') === 'COMPLETED' ? Row::int($r, 'serious') : null,
            'seconds' => Row::intOrNull($r, 'call_seconds'),
            'calls' => Row::int($r, 'calls'),
            'startedAt' => Row::string($r, 'created_at'),
            'callStartedAt' => Row::stringOrNull($r, 'call_started_at'),
            'finishedAt' => Row::stringOrNull($r, 'finished_at'),
            'provider' => Row::string($r, 'ai_provider'),
            'model' => Row::stringOrNull($r, 'ai_model'),
            'prompt' => Row::stringOrNull($r, 'prompt'),
            'orderType' => Row::stringOrNull($r, 'order_type'),
            'orderTotal' => Row::stringOrNull($r, 'order_total'),
            'practiceOrder' => Row::intOrNull($r, 'practice_order'),
            'practiceTotal' => Row::stringOrNull($r, 'practice_total'),
            'endReason' => Row::stringOrNull($r, 'call_end_reason'),
            'asUser' => Row::intOrNull($r, 'impersonation_session_id') !== null,
            'recording' => self::recordingState($r),
        ];
    }

    /**
     * A training's call recording as the tables show it: `none` (not selected — every Nth attempt of a person is),
     * `available` (at least one recorded call can be played; one whose last part never arrived plays as far as it
     * got), `processing` (its call is running or its file is still arriving) or `unavailable` (selected, but nothing
     * usable was saved).
     *
     * @param array<array-key, mixed> $r
     */
    private static function recordingState(array $r): string
    {
        if (Row::int($r, 'recording_selected') !== 1) {
            return 'none';
        }

        if (Row::int($r, 'recording_playable') > 0) {
            return 'available';
        }

        return Row::int($r, 'recording_open') > 0 || Row::string($r, 'call_status') === 'IN_CALL' ? 'processing' : 'unavailable';
    }

    /**
     * Per completed attempt with a stored result: its section counts and serious kinds (one row per attempt).
     *
     * @return array{0: string, 1: array<non-empty-string, int|string>}
     */
    private function perAttemptDifferences(ReportFilters $f): array
    {
        [$where, $params] = $this->where($f, true);
        $items = "'" . MistakeCategory::ITEMS_SECTION . "'";
        $serious = static fn(MistakeCategory $c): string => "MAX(JSON_SEARCH(a.result_json, 'one', '" . (string) $c->seriousPattern() . "', NULL, '$.critical') IS NOT NULL)";

        $sql = 'SELECT a.id, MAX(' . self::PG . ') AS pg, MAX(a.actor_id) AS actor_id, MAX(a.account_id) AS account_id,'
            . ' COALESCE(SUM(CASE WHEN s.title = ' . $items . ' THEN s.missing END), 0) AS items_missing,'
            . ' COALESCE(SUM(CASE WHEN s.title = ' . $items . ' THEN s.extra END), 0) AS items_extra,'
            . ' COALESCE(SUM(CASE WHEN s.title = ' . $items . ' THEN s.different END), 0) AS items_different,'
            . " COALESCE(SUM(CASE WHEN s.title = '" . MistakeCategory::CUSTOMER_SECTION . "' THEN s.different + s.missing END), 0) AS customer,"
            . " MAX(CASE WHEN s.title = '" . MistakeCategory::CUSTOMER_SECTION . "' AND s.scored > 0 THEN 1 ELSE 0 END) AS customer_applies,"
            . " MAX(CASE WHEN s.title = '" . MistakeCategory::ADDRESS_SECTION . "' AND s.scored > 0 THEN 1 ELSE 0 END) AS address_applies,"
            . ' ' . $serious(MistakeCategory::OrderType) . ' AS order_type,'
            . ' ' . $serious(MistakeCategory::Payment) . ' AS payment,'
            . ' ' . $serious(MistakeCategory::Address) . ' AS address'
            . $this->from($f)
            . " LEFT JOIN JSON_TABLE(a.result_json, '$.sections[*]' COLUMNS (" . MistakeCategory::sectionColumns() . ')) s ON TRUE'
            . ' WHERE ' . $where . " AND a.status = 'COMPLETED' AND a.result_json IS NOT NULL"
            . ' GROUP BY a.id';

        return [$sql, $params];
    }

    /**
     * Each category's occurrences and applicability, as expressions over one per-attempt row `t`.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private static function categoryExpressions(): array
    {
        return [
            MistakeCategory::MissingProducts->value => ['t.items_missing', '1'],
            MistakeCategory::ExtraProducts->value => ['t.items_extra', '1'],
            MistakeCategory::ProductDetails->value => ['t.items_different', '1'],
            MistakeCategory::OrderType->value => ['t.order_type', '1'],
            MistakeCategory::Payment->value => ['t.payment', '1'],
            MistakeCategory::Address->value => ['t.address', 't.address_applies'],
            MistakeCategory::Customer->value => ['t.customer', 't.customer_applies'],
        ];
    }

    /**
     * @param array<non-empty-string, int|string> $params
     *
     * @return array{0: array<string, list<array{store: int, name: string, occurrences: int, attempts: int}>>, 1: array<int, ?MistakeCategory>}
     */
    private function differencesByStore(string $perAttempt, array $params): array
    {
        $select = ['t.account_id', 'MAX(s.name) AS name'];
        foreach (self::categoryExpressions() as $key => [$occurrences]) {
            $select[] = 'SUM(' . $occurrences . ') AS ' . $key . '_n';
            $select[] = 'SUM(' . $occurrences . ' > 0) AS ' . $key . '_a';
        }

        $rows = $this->db->createCommand(
            'SELECT ' . implode(', ', $select) . ' FROM (' . $perAttempt . ') t LEFT JOIN {{%order58_stores}} s ON s.source_id = t.account_id GROUP BY t.account_id',
            $params,
        )->queryAll();

        $byStore = [];
        $storeTop = [];
        foreach ($rows as $r) {
            $store = Row::int($r, 'account_id');
            $best = null;
            $bestCount = 0;
            foreach (MistakeCategory::cases() as $category) {
                $n = Row::int($r, $category->value . '_n');
                if ($n > 0) {
                    $byStore[$category->value][] = [
                        'store' => $store,
                        'name' => Row::stringOrNull($r, 'name') ?? 'Store ' . $store,
                        'occurrences' => $n,
                        'attempts' => Row::int($r, $category->value . '_a'),
                    ];
                }
                if ($n > $bestCount) {
                    $best = $category;
                    $bestCount = $n;
                }
            }
            $storeTop[$store] = $best;
        }

        foreach ($byStore as $key => $list) {
            usort($list, static fn(array $x, array $y): int => [$y['occurrences'], $x['name']] <=> [$x['occurrences'], $y['name']]);
            $byStore[$key] = array_slice($list, 0, 3);
        }

        return [$byStore, $storeTop];
    }

    /**
     * @param array<non-empty-string, int|string> $params
     *
     * @return array<string, list<array{key: PersonKey, name: string, occurrences: int, attempts: int}>>
     */
    private function differencesByPerson(string $perAttempt, array $params): array
    {
        $select = ['t.pg', 't.actor_id'];
        foreach (self::categoryExpressions() as $key => [$occurrences]) {
            $select[] = 'SUM(' . $occurrences . ') AS ' . $key . '_n';
            $select[] = 'SUM(' . $occurrences . ' > 0) AS ' . $key . '_a';
        }

        $rows = $this->db->createCommand(
            'SELECT ' . implode(', ', $select) . ' FROM (' . $perAttempt . ') t GROUP BY t.pg, t.actor_id',
            $params,
        )->queryAll();

        /** @var array<string, list<array{key: PersonKey, id: string, occurrences: int, attempts: int}>> $lists */
        $lists = [];
        $keys = [];
        foreach ($rows as $r) {
            $key = PersonKey::of(Row::string($r, 'pg'), Row::int($r, 'actor_id'));
            if ($key === null) {
                continue;
            }
            foreach (MistakeCategory::cases() as $category) {
                $n = Row::int($r, $category->value . '_n');
                if ($n > 0) {
                    $lists[$category->value][] = ['key' => $key, 'id' => $key->toString(), 'occurrences' => $n, 'attempts' => Row::int($r, $category->value . '_a')];
                }
            }
        }

        foreach ($lists as $category => $list) {
            usort($list, static fn(array $x, array $y): int => [$y['occurrences'], $x['id']] <=> [$x['occurrences'], $y['id']]);
            $lists[$category] = array_slice($list, 0, 3);
            foreach ($lists[$category] as $entry) {
                $keys[$entry['key']->toString()] = $entry['key'];
            }
        }

        $names = $this->names(array_values($keys));
        $out = [];
        foreach ($lists as $category => $list) {
            foreach ($list as $entry) {
                $out[$category][] = [
                    'key' => $entry['key'],
                    'name' => $names[$entry['key']->toString()]['name'] ?? $entry['key']->toString(),
                    'occurrences' => $entry['occurrences'],
                    'attempts' => $entry['attempts'],
                ];
            }
        }

        return $out;
    }

    /**
     * @param list<array<array-key, mixed>> $rows
     *
     * @return array<string, array<array-key, mixed>>
     */
    private function keyed(array $rows, int $keys): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[self::groupKey($r, $keys)] = $r;
        }

        return $out;
    }

    /** @param array<array-key, mixed> $r */
    private static function groupKey(array $r, int $keys): string
    {
        $parts = [];
        for ($i = 0; $i < $keys; $i++) {
            $parts[] = Row::string($r, 'k' . $i);
        }

        return implode('|', $parts);
    }

    private static function roleLabel(string $group, ?string $userType): string
    {
        if ($group === PersonKey::ADMIN) {
            return 'Administrator';
        }

        return match ($userType) {
            'agent' => 'Agent',
            'trainee' => 'Trainee',
            'operation' => 'Operation',
            null => $group === PersonKey::OPERATION ? 'Operation' : 'Not in the user list',
            default => $userType,
        };
    }

    private static function statusLabel(?string $status): string
    {
        return match ($status) {
            'active' => 'Active',
            'inactive' => 'Inactive',
            'disable' => 'Disabled',
            null => '—',
            default => $status,
        };
    }
}
