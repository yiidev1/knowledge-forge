<?php

declare(strict_types=1);

namespace App\Tests\Integration\UserManagement;

use App\OrderTesting\Domain\InitiatorType;
use App\OrderTesting\Infrastructure\DbTestAttemptRepository;
use App\Shared\Application\Impersonation\ImpersonationMarker;
use App\Tests\Support\IntegrationDb;
use App\Training\Infrastructure\DbTrainingAttemptRepository;
use App\UserManagement\Infrastructure\DbImpersonationAuditRepository;
use Codeception\Test\Unit;
use DateTimeImmutable;
use DateTimeZone;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

use function json_decode;
use function str_ends_with;

/**
 * The permanent impersonation audit, against the real schema: one session row per impersonation, closed once
 * with its reason and duration; refusals and actions as events; and the training attempts and Practice
 * Orders created during an impersonation stamped with it — while the ones a user makes stay NULL.
 */
final class ImpersonationAuditTest extends Unit
{
    private const ADMIN = 987655001;
    private const TARGET = 987655902;
    private const STORE = 987655903;

    private ConnectionInterface $connection;
    private DbImpersonationAuditRepository $audit;

    protected function _before(): void
    {
        $this->connection = IntegrationDb::connectOrSkip();

        if (!str_ends_with((string) $this->connection->createCommand('SELECT DATABASE()')->queryScalar(), '_test')) {
            self::markTestSkipped('Writes rows; run with DB_NAME set to a *_test database.');
        }

        $this->audit = new DbImpersonationAuditRepository($this->connection);
        $this->cleanup();
    }

    protected function _after(): void
    {
        if (isset($this->connection)) {
            $this->cleanup();
        }
    }

    public function testASessionIsOpenedAndClosedOnceWithItsReasonAndDuration(): void
    {
        $session = $this->open('disable');

        $this->audit->closeSession($session['id'], 'returned', $this->at('10:12:30'), 'corr-end');
        $this->audit->closeSession($session['id'], 'session_cleared', $this->at('10:20:00'), 'corr-late');

        $row = $this->session($session['id']);
        self::assertSame($session['publicId'], $row['public_id']);
        self::assertSame('agent', $row['target_user_type']);
        self::assertSame('disable', $row['target_status'], 'the status Order58 reported is kept as it was');
        self::assertSame('returned', $row['end_reason'], 'the first end wins');
        self::assertSame('750', (string) $row['duration_seconds']);
        self::assertSame('corr-start', $row['start_correlation_id']);
        self::assertSame('corr-end', $row['end_correlation_id']);
    }

    public function testRefusalsAndActionsAreEvents(): void
    {
        $session = $this->open('active');

        $this->audit->recordRefusal(self::ADMIN, 'boss', 0, 'invalid_id', $this->at('10:01:00'), 'corr-r');
        $this->audit->recordAction($session['id'], self::ADMIN, 'boss', self::TARGET, 'POST', '/agent/ai-training/session/abc/finish', 'agent.ai-training.session.finish', ['attemptId' => 'abc'], 200, $this->at('10:02:00'), 'corr-a');

        $events = (new Query($this->connection))->from('{{%impersonation_events}}')->where(['admin_user_id' => self::ADMIN])->orderBy(['id' => SORT_ASC])->all();
        self::assertCount(2, $events);
        self::assertSame('refused', $events[0]['event']);
        self::assertNull($events[0]['session_id']);
        self::assertNull($events[0]['target_admin_id'], 'an invalid id is stored as no id');
        self::assertSame('invalid_id', $events[0]['reason']);
        self::assertSame('action', $events[1]['event']);
        self::assertSame((string) $session['id'], (string) $events[1]['session_id']);
        self::assertSame('agent.ai-training.session.finish', $events[1]['route_name']);
        self::assertSame(['attemptId' => 'abc'], json_decode((string) $events[1]['route_arguments'], true));
        self::assertSame('200', (string) $events[1]['http_status']);
    }

    public function testTheSchemaRefusesMalformedRows(): void
    {
        $this->expectException(\Throwable::class);
        // An end time without a reason breaks the CHECK pairing them.
        $this->connection->createCommand()->insert('{{%impersonation_sessions}}', [
            'public_id' => str_repeat('a', 32), 'admin_user_id' => self::ADMIN, 'admin_username' => 'boss', 'target_admin_id' => self::TARGET,
            'target_username' => 'x', 'target_user_type' => 'agent', 'target_status' => 'active', 'started_at' => '2026-12-07 10:00:00',
            'ended_at' => '2026-12-07 10:05:00', 'created_at' => '2026-12-07 10:00:00', 'updated_at' => '2026-12-07 10:00:00',
        ])->execute();
    }

    /** Rows created while impersonating carry the session; rows the user creates do not. */
    public function testAttemptsCreatedDuringAnImpersonationAreStamped(): void
    {
        $session = $this->open('active');
        $marker = new ImpersonationMarker();
        $marker->set($session['id']);
        $now = $this->at('10:03:00');

        $assisted = (new DbTrainingAttemptRepository($this->connection, $marker))
            ->openOrCreate('original', self::STORE, 1, 'AGENT', self::TARGET, 'P', ['items' => []], ['items' => []], $now);
        $genuine = (new DbTrainingAttemptRepository($this->connection))
            ->openOrCreate('original', self::STORE, 2, 'AGENT', self::TARGET, 'P', ['items' => []], ['items' => []], $now);

        self::assertSame((string) $session['id'], (string) $this->column('{{%ai_training_attempts}}', ['public_id' => $assisted->publicId]));
        self::assertNull($this->column('{{%ai_training_attempts}}', ['public_id' => $genuine->publicId]));

        $practice = (new DbTestAttemptRepository($this->connection, $marker))
            ->start(self::STORE, 1, InitiatorType::Agent, self::TARGET, $now, $now->modify('+1 hour'));
        $own = (new DbTestAttemptRepository($this->connection))
            ->start(self::STORE, 2, InitiatorType::Agent, self::TARGET, $now, $now->modify('+1 hour'));

        self::assertTrue($practice->created);
        self::assertSame((string) $session['id'], (string) $this->column('{{%order_testing_attempts}}', ['public_id' => $practice->attempt->publicId]));
        self::assertNull($this->column('{{%order_testing_attempts}}', ['public_id' => $own->attempt->publicId]));
    }

    /** @return array{id: int, publicId: string} */
    private function open(string $status): array
    {
        return $this->audit->openSession(self::ADMIN, 'boss', self::TARGET, 'person', 'agent', $status, $this->at('10:00:00'), 'corr-start');
    }

    /** @return array<string, mixed> */
    private function session(int $id): array
    {
        $row = (new Query($this->connection))->from('{{%impersonation_sessions}}')->where(['id' => $id])->one();
        self::assertIsArray($row);

        return $row;
    }

    /** @param array<string, mixed> $where */
    private function column(string $table, array $where): mixed
    {
        return (new Query($this->connection))->select('impersonation_session_id')->from($table)->where($where)->scalar();
    }

    private function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-07 ' . $time, new DateTimeZone('UTC'));
    }

    private function cleanup(): void
    {
        $this->connection->createCommand()->delete('{{%ai_training_attempts}}', ['account_id' => self::STORE])->execute();
        $this->connection->createCommand()->delete('{{%order_testing_attempts}}', ['store_source_id' => self::STORE])->execute();
        $this->connection->createCommand()->delete('{{%impersonation_events}}', ['admin_user_id' => self::ADMIN])->execute();
        $this->connection->createCommand()->delete('{{%impersonation_sessions}}', ['admin_user_id' => self::ADMIN])->execute();
    }
}
