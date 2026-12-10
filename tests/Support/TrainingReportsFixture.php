<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Yiisoft\Db\Connection\ConnectionInterface;

use function bin2hex;
use function gmdate;
use function json_encode;
use function random_bytes;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * A small, fully known AI Order Training history for the AI Training Reports tests — in November 2031, where no
 * other data lives, so every expected figure below is exact. Test database only (the callers check `_test`).
 *
 * People: P1 trains as a TRAINEE and as an AGENT (one person); P2 a trainee; P3 an agent with only a cancelled
 * attempt; P4 an active agent who never trained; ADMIN an administrator (left out by the default role filter).
 *
 * | id  | who        | store/order | status     | score | call s | provider | notes                                        |
 * |-----|------------|-------------|------------|-------|--------|----------|----------------------------------------------|
 * | A10 | P1 TRAINEE | S1/101      | COMPLETED  | 70    | 50     | openai   | Oct 20 — before the period: P1's FIRST at 101 |
 * | A1  | P1 TRAINEE | S1/101      | COMPLETED  | 80    | 120    | openai   | Nov 5, 1 product with other details           |
 * | A2  | P1 AGENT   | S1/101      | COMPLETED  | 100   | 90     | gemini   | Nov 6, two calls (Call Again)                 |
 * | A3  | P1 TRAINEE | S2/201      | COMPLETED  | 60    | 200    | openai   | Nov 7, delivery; wrong type + 1 missing       |
 * | A4  | P1 TRAINEE | S2/202      | OPEN       | —     | 30     | openai   | Nov 8, started, not finished; provider error  |
 * | A5  | P1 TRAINEE | S2/203      | OPEN       | —     | —      | openai   | Nov 8, a draft never called: NOT an attempt   |
 * | A6  | P2 TRAINEE | S1/101      | COMPLETED  | 0     | —      | gemini   | Nov 10, 2 missing + 1 added, payment, customer|
 * | A7  | P2 TRAINEE | S1/102      | COMPLETED  | —     | 60     | openai   | Nov 11, completed without a score or result   |
 * | A8  | P3 AGENT   | S2/201      | CANCELLED  | —     | 15     | gemini   | Nov 12, cancelled after the call started      |
 * | A9  | ADMIN      | S1/101      | COMPLETED  | 90    | 100    | openai   | Nov 13, an administrator's own test           |
 * | A11 | P1 TRAINEE | S1/104      | COMPLETED  | 95    | 40     | openai   | Dec 2 — after the period                      |
 * | A12 | P2 TRAINEE | S1/103      | COMPLETED  | 100   | 80     | openai   | Nov 14, made with Login as User (left out)    |
 */
final class TrainingReportsFixture
{
    public const S1 = 987655971;
    public const S2 = 987655972;
    public const P1 = 987655973;
    public const P2 = 987655974;
    public const P3 = 987655975;
    public const ADMIN_ACTOR = 987655976;
    public const P4 = 987655977;
    public const FROM = '2031-11-01';
    public const TO = '2031-11-30';
    public const STORES = [self::S1, self::S2];
    public const PEOPLE = [self::P1, self::P2, self::P3, self::P4];
    public const IMPERSONATOR = '__kf_trf_impersonator__';

    /** @var array<string, int> attempt id by label (A1 …) */
    public array $ids = [];
    /** @var array<string, string> attempt public id by label */
    public array $publicIds = [];

    public function __construct(private ConnectionInterface $db) {}

    public function seed(): void
    {
        $this->cleanup();
        $now = gmdate('Y-m-d H:i:s');

        foreach ([[self::S1, 'TRF Store One'], [self::S2, 'TRF Store Two']] as [$id, $name]) {
            $this->db->createCommand()->insert('{{%order58_stores}}', [
                'source_id' => $id, 'name' => $name, 'company' => 'KFTRF', 'host' => 'trf-' . $id . '.order58.com', 'active' => 1,
                'sync_hash' => str_repeat('0', 64), 'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }

        foreach ([
            [self::P1, 'trf_alice', 'TRF', 'Alice', 'trainee', 'active'],
            [self::P2, 'trf_bob', 'TRF', 'Bob', 'trainee', 'active'],
            [self::P3, 'trf_carol', 'TRF', 'Carol', 'agent', 'inactive'],
            [self::P4, 'trf_dora', 'TRF', 'Dora', 'agent', 'active'],
        ] as [$id, $username, $first, $last, $type, $status]) {
            $this->db->createCommand()->insert('{{%order58_agents}}', [
                'admin_id' => $id, 'username' => $username, 'first_name' => $first, 'last_name' => $last, 'user_type' => $type,
                'status' => $status, 'sync_hash' => str_repeat('0', 64), 'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }

        $this->db->createCommand()->insert('{{%ai_training_original_orders}}', [
            'account_id' => self::S1, 'source_order_id' => 101, 'total_amount' => '25.50000', 'type' => 'take-out',
            'timezone' => 'America/New_York', 'source_created_at' => 1950000000, 'payload_json' => '{}',
            'content_hash' => str_repeat('1', 64), 'items_status' => 'SYNCED', 'items_count' => 2,
            'first_synced_at' => $now, 'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        $items = static fn(int $missing, int $extra, int $different): array => ['title' => 'Order items', 'percent' => 50.0, 'share' => 69.0, 'matched' => 2, 'different' => $different, 'missing' => $missing, 'extra' => $extra, 'scored' => 3];
        $customer = static fn(int $different): array => ['title' => 'Customer', 'percent' => 100.0, 'share' => 10.0, 'matched' => 1, 'different' => $different, 'missing' => 0, 'extra' => 0, 'scored' => 1];
        $address = ['title' => 'Delivery address', 'percent' => 50.0, 'share' => 10.0, 'matched' => 1, 'different' => 1, 'missing' => 0, 'extra' => 0, 'scored' => 2];

        $this->attempt('A10', 'TRAINEE', self::P1, self::S1, 101, 'COMPLETED', 70.0, 50, 'openai', '2031-10-20 15:00:00', 1, sections: [$items(0, 0, 1)]);
        $this->attempt(
            'A1',
            'TRAINEE',
            self::P1,
            self::S1,
            101,
            'COMPLETED',
            80.0,
            120,
            'openai',
            '2031-11-05 15:00:00',
            1,
            sections: [$items(0, 0, 1), $customer(0)],
            metrics: ['1' => ['error' => null, 'latencyMs' => [1000, 2000, 3000], 'usage' => ['reports' => 2, 'totalTokens' => 1000], 'reconnects' => 0, 'interruptions' => 2, 'connectMs' => 2000]],
            prompts: ['1' => 'openai-customer-test.1'],
            end: 'order_submitted',
        );
        $this->attempt(
            'A2',
            'AGENT',
            self::P1,
            self::S1,
            101,
            'COMPLETED',
            100.0,
            90,
            'gemini',
            '2031-11-06 15:00:00',
            2,
            sections: [$items(0, 0, 0)],
            metrics: ['1' => ['error' => null, 'latencyMs' => [500], 'usage' => ['reports' => 1, 'totalTokens' => 500], 'connectMs' => 1000], '2' => ['error' => null, 'latencyMs' => [700, 900], 'usage' => [], 'connectMs' => 3000]],
            prompts: ['1' => 'gemini-customer-test.1', '2' => 'gemini-customer-test.2'],
            end: 'order_submitted',
        );
        $this->attempt(
            'A3',
            'TRAINEE',
            self::P1,
            self::S2,
            201,
            'COMPLETED',
            60.0,
            200,
            'openai',
            '2031-11-07 15:00:00',
            1,
            sections: [$items(1, 0, 0), $address],
            critical: ['Wrong order type (pickup / delivery).', 'A product is missing.'],
            metrics: ['1' => ['error' => null, 'latencyMs' => [4000]]],
            orderType: 'delivery',
            end: 'order_submitted',
        );
        $this->attempt(
            'A4',
            'TRAINEE',
            self::P1,
            self::S2,
            202,
            'OPEN',
            null,
            30,
            'openai',
            '2031-11-08 15:00:00',
            1,
            metrics: ['1' => ['error' => 'boom', 'latencyMs' => []]],
            end: 'disconnected',
        );
        $this->attempt('A5', 'TRAINEE', self::P1, self::S2, 203, 'OPEN', null, null, 'openai', '2031-11-08 16:00:00', 0, started: false);
        $this->attempt(
            'A6',
            'TRAINEE',
            self::P2,
            self::S1,
            101,
            'COMPLETED',
            0.0,
            null,
            'gemini',
            '2031-11-10 15:00:00',
            1,
            sections: [$items(2, 1, 0), $customer(1)],
            critical: ['2 products are missing.', 'A product was added that was not ordered.', 'Wrong payment method.'],
            metrics: ['1' => ['error' => null, 'latencyMs' => [1100]]],
            end: 'silence',
        );
        $this->attempt('A7', 'TRAINEE', self::P2, self::S1, 102, 'COMPLETED', null, 60, 'openai', '2031-11-11 15:00:00', 1, withResult: false, end: 'order_submitted');
        $this->attempt('A8', 'AGENT', self::P3, self::S2, 201, 'CANCELLED', null, 15, 'gemini', '2031-11-12 15:00:00', 1, withResult: false, end: 'cancelled');
        $this->attempt('A9', 'ADMIN', self::ADMIN_ACTOR, self::S1, 101, 'COMPLETED', 90.0, 100, 'openai', '2031-11-13 15:00:00', 1, sections: [$items(0, 0, 0)], end: 'order_submitted');
        $this->attempt('A11', 'TRAINEE', self::P1, self::S1, 104, 'COMPLETED', 95.0, 40, 'openai', '2031-12-02 15:00:00', 1, sections: [$items(0, 0, 0)], end: 'order_submitted');

        // An administrator signed in as P2 (Login as User): a real impersonation session, as the module records it.
        $this->db->createCommand()->insert('{{%impersonation_sessions}}', [
            'public_id' => bin2hex(random_bytes(16)), 'admin_user_id' => self::ADMIN_ACTOR, 'admin_username' => self::IMPERSONATOR,
            'target_admin_id' => self::P2, 'target_username' => 'trf_bob', 'target_user_type' => 'trainee', 'target_status' => 'active',
            'started_at' => '2031-11-14 14:00:00', 'created_at' => '2031-11-14 14:00:00', 'updated_at' => '2031-11-14 14:00:00',
        ])->execute();
        $session = (int) $this->db->getLastInsertID();
        $this->attempt('A12', 'TRAINEE', self::P2, self::S1, 103, 'COMPLETED', 100.0, 80, 'openai', '2031-11-14 15:00:00', 1, sections: [$items(0, 0, 0)], end: 'order_submitted', impersonation: $session);
    }

    public function cleanup(): void
    {
        $this->db->createCommand()->delete('{{%ai_training_attempts}}', ['account_id' => self::STORES])->execute();
        $this->db->createCommand()->delete('{{%impersonation_sessions}}', ['admin_username' => self::IMPERSONATOR])->execute();
        $this->db->createCommand()->delete('{{%ai_training_original_orders}}', ['account_id' => self::STORES])->execute();
        $this->db->createCommand()->delete('{{%order58_stores}}', ['source_id' => self::STORES])->execute();
        $this->db->createCommand()->delete('{{%order58_agents}}', ['admin_id' => self::PEOPLE])->execute();
    }

    /**
     * @param list<array<string, mixed>> $sections
     * @param list<string> $critical
     * @param array<string, array<string, mixed>> $metrics
     * @param array<string, string> $prompts
     */
    private function attempt(
        string $label,
        string $actorType,
        int $actorId,
        int $store,
        int $order,
        string $status,
        ?float $score,
        ?int $seconds,
        string $provider,
        string $createdAt,
        int $connects,
        array $sections = [],
        array $critical = [],
        array $metrics = [],
        array $prompts = [],
        string $orderType = 'pickup',
        bool $started = true,
        bool $withResult = true,
        ?string $end = null,
        ?int $impersonation = null,
    ): void {
        $publicId = bin2hex(random_bytes(16));
        $state = ['next' => 0, 'connects' => $connects];
        if ($prompts !== []) {
            $state['prompts'] = $prompts;
        }
        if ($metrics !== []) {
            $state['metrics'] = $metrics;
        }
        $completed = $status === 'COMPLETED';

        $this->db->createCommand()->insert('{{%ai_training_attempts}}', [
            'public_id' => $publicId,
            'source' => 'original',
            'account_id' => $store,
            'source_order_id' => $order,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'actor_name' => 'Fixture ' . $label,
            'status' => $status,
            'call_status' => $started ? 'ENDED' : 'NOT_STARTED',
            'expected_json' => '{}',
            'scenario_json' => json_encode(['version' => 2, 'orderType' => $orderType, 'items' => [['name' => 'a'], ['name' => 'b']]], JSON_THROW_ON_ERROR),
            'state_json' => json_encode($state, JSON_THROW_ON_ERROR),
            'transcript_json' => '[]',
            'call_started_at' => $started ? $createdAt : null,
            'call_ended_at' => $started ? $createdAt : null,
            'call_seconds' => $seconds,
            'call_end_reason' => $end,
            'impersonation_session_id' => $impersonation,
            'ai_provider' => $provider,
            'ai_model' => $provider === 'openai' ? 'gpt-realtime-2.1' : 'gemini-4-live',
            'score' => $completed ? $score : null,
            'result_json' => $completed && $withResult ? json_encode(['version' => 2, 'overall' => $score, 'training' => $score, 'sections' => $sections, 'critical' => $critical], JSON_THROW_ON_ERROR) : null,
            'finished_at' => $completed ? $createdAt : null,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->execute();

        $this->ids[$label] = (int) $this->db->getLastInsertID();
        $this->publicIds[$label] = $publicId;
    }
}
