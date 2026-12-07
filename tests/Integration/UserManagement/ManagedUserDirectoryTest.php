<?php

declare(strict_types=1);

namespace App\Tests\Integration\UserManagement;

use App\Tests\Support\IntegrationDb;
use App\UserManagement\Domain\UserListQuery;
use App\UserManagement\Infrastructure\DbManagedUserReader;
use Codeception\Test\Unit;
use Yiisoft\Db\Connection\ConnectionInterface;

use function array_map;
use function count;
use function gmdate;
use function sort;
use function str_ends_with;
use function str_repeat;
use function strlen;
use function substr;

/**
 * User Management's list: every agent, operation user and trainee in the Order58 directory — any status,
 * signed in or not — with their sign-in history, filtered and paged in SQL.
 */
final class ManagedUserDirectoryTest extends Unit
{
    private const BASE = 987655800;
    private const PREFIX = '__kf_it_um_';

    private ConnectionInterface $connection;
    private DbManagedUserReader $reader;

    protected function _before(): void
    {
        $this->connection = IntegrationDb::connectOrSkip();

        if (!str_ends_with((string) $this->connection->createCommand('SELECT DATABASE()')->queryScalar(), '_test')) {
            self::markTestSkipped('Writes rows; run with DB_NAME set to a *_test database.');
        }

        $this->reader = new DbManagedUserReader($this->connection);
        $this->cleanup();
        $this->seed();
    }

    protected function _after(): void
    {
        if (isset($this->connection)) {
            $this->cleanup();
        }
    }

    public function testEveryEligibleTypeAndStatusIsListedAndOtherTypesAreNot(): void
    {
        $users = $this->users([]);

        self::assertSame(['agent_active', 'agent_disabled', 'operation_active', 'trainee_active', 'trainee_inactive'], $this->names($users));
        self::assertSame(5, $this->reader->count($this->query([])));
    }

    public function testSignInHistoryComesFromLoginActivityAndNeverSignedInIsZero(): void
    {
        $byName = [];
        foreach ($this->users([]) as $user) {
            $byName[$user->username] = $user;
        }

        self::assertSame(4, $byName[self::PREFIX . 'agent_active']->loginCount);
        self::assertNotNull($byName[self::PREFIX . 'agent_active']->lastLoginAt);
        self::assertSame(0, $byName[self::PREFIX . 'trainee_inactive']->loginCount);
        self::assertNull($byName[self::PREFIX . 'trainee_inactive']->firstLoginAt);
        self::assertSame('Disabled', $byName[self::PREFIX . 'agent_disabled']->statusLabel());
        // Every listed type offers Login as User, whatever the status; Order58 is asked when it is pressed.
        self::assertTrue($byName[self::PREFIX . 'agent_active']->offersImpersonation());
        self::assertTrue($byName[self::PREFIX . 'agent_disabled']->offersImpersonation());
        self::assertTrue($byName[self::PREFIX . 'trainee_inactive']->offersImpersonation());
    }

    public function testFilters(): void
    {
        self::assertSame(['trainee_active', 'trainee_inactive'], $this->names($this->users(['type' => 'trainee'])));
        self::assertSame(['agent_disabled'], $this->names($this->users(['status' => 'disabled'])));
        self::assertSame(['trainee_inactive'], $this->names($this->users(['status' => 'inactive'])));
        // The login-status filter was removed from the page; a stray parameter is ignored.
        self::assertSame(5, count($this->users(['login' => 'never'])));
        self::assertSame(['operation_active'], $this->names($this->users(['q' => (string) (self::BASE + 3)])));
        self::assertSame(['trainee_active'], $this->names($this->users(['q' => 'Tina Trainee'])));
        self::assertSame(1, $this->reader->count($this->query(['type' => 'agent', 'status' => 'active'])));
    }

    public function testPagingWithTheMostRecentSignInFirst(): void
    {
        $first = $this->reader->page(UserListQuery::fromRequest(['q' => self::PREFIX, 'per_page' => '25']));

        self::assertSame(self::PREFIX . 'operation_active', $first[0]->username, 'the most recent sign-in leads');
        self::assertSame(self::PREFIX . 'agent_active', $first[1]->username);
    }

    /** @param array<string, string> $filters */
    private function query(array $filters): UserListQuery
    {
        return UserListQuery::fromRequest(['q' => self::PREFIX] + $filters + ['per_page' => '100']);
    }

    /**
     * @param array<string, string> $filters
     *
     * @return list<\App\UserManagement\Domain\ManagedUser>
     */
    private function users(array $filters): array
    {
        if (isset($filters['q'])) {
            return $this->reader->page(UserListQuery::fromRequest($filters + ['per_page' => '100']));
        }

        return $this->reader->page($this->query($filters));
    }

    /**
     * @param list<\App\UserManagement\Domain\ManagedUser> $users
     *
     * @return list<string>
     */
    private function names(array $users): array
    {
        $names = array_map(static fn($u): string => substr($u->username, strlen(self::PREFIX)), $users);
        sort($names);

        return $names;
    }

    private function seed(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $rows = [
            [1, 'agent_active', 'Andy', 'Agent', 'agent', 'active'],
            [2, 'agent_disabled', 'Dora', 'Disabled', 'agent', 'disable'],
            [3, 'operation_active', 'Opal', 'Ops', 'operation', 'active'],
            [4, 'trainee_active', 'Tina', 'Trainee', 'trainee', 'active'],
            [5, 'trainee_inactive', 'Ivan', 'Inactive', 'trainee', 'inactive'],
            [6, 'merchant_active', 'Mona', 'Merchant', 'merchant', 'active'],
            [7, 'trainer_active', 'Tom', 'Trainer', 'trainer', 'active'],
        ];

        foreach ($rows as [$n, $name, $first, $last, $type, $status]) {
            $this->connection->createCommand()->insert('{{%order58_agents}}', [
                'admin_id' => self::BASE + $n, 'username' => self::PREFIX . $name, 'first_name' => $first, 'last_name' => $last,
                'status' => $status, 'user_type' => $type, 'sync_hash' => str_repeat('0', 64), 'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }

        foreach ([[1, 4, '2026-12-01 09:00:00'], [3, 1, '2026-12-05 09:00:00']] as [$n, $count, $last]) {
            $this->connection->createCommand()->insert('{{%agent_login_activity}}', [
                'agent_admin_id' => self::BASE + $n, 'username' => 'x', 'display_name' => 'x', 'user_type' => null,
                'first_login_at' => '2026-11-01 09:00:00', 'last_login_at' => $last, 'login_count' => $count, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
    }

    private function cleanup(): void
    {
        $ids = [];
        for ($n = 1; $n <= 7; $n++) {
            $ids[] = self::BASE + $n;
        }
        $this->connection->createCommand()->delete('{{%agent_login_activity}}', ['agent_admin_id' => $ids])->execute();
        $this->connection->createCommand()->delete('{{%order58_agents}}', ['admin_id' => $ids])->execute();
    }
}
