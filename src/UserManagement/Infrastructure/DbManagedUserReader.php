<?php

declare(strict_types=1);

namespace App\UserManagement\Infrastructure;

use App\Shared\Infrastructure\Db\DbDateTime;
use App\UserManagement\Domain\ManagedUser;
use App\UserManagement\Domain\UserListQuery;
use DateTimeImmutable;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Expression\Expression;
use Yiisoft\Db\Query\Query;

use function array_keys;
use function ctype_digit;
use function is_array;
use function is_string;
use function strlen;
use function trim;

/**
 * User Management's list: the read-only Order58 directory (`order58_agents`, filled by the Agents sync from
 * the Integration API) joined to Knowledge Forge's own sign-in history (`agent_login_activity`).
 *
 * Every agent, operation user and trainee the directory holds is listed — active, inactive and disabled, and
 * whether or not they ever signed in here. One query for the page and one for its count, whatever the
 * filters: never a query or an Order58 request per row. Nothing here decides who may be impersonated; that
 * is asked of Order58 itself when the button is pressed.
 */
final readonly class DbManagedUserReader
{
    public function __construct(private ConnectionInterface $connection) {}

    public function count(UserListQuery $query): int
    {
        return (int) $this->base($query)->count('*');
    }

    /** @return list<ManagedUser> */
    public function page(UserListQuery $query): array
    {
        $rows = $this->base($query)
            ->select([
                'a.admin_id', 'a.username', 'a.first_name', 'a.last_name', 'a.user_type', 'a.status',
                'l.first_login_at', 'l.last_login_at', 'l.login_count',
            ])
            // Most recent sign-in first, then everybody who never signed in, alphabetically.
            ->orderBy(new Expression('l.last_login_at IS NULL, l.last_login_at DESC, a.username ASC, a.admin_id ASC'))
            ->limit($query->perPage)
            ->offset($query->offset())
            ->all();

        $users = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $users[] = $this->hydrate($row);
            }
        }

        return $users;
    }

    /** When the directory was last refreshed from Order58, for the freshness note on the page. */
    public function lastSyncedAt(): ?DateTimeImmutable
    {
        $value = (new Query($this->connection))
            ->from('{{%order58_agents}}')
            ->where(['user_type' => array_keys(UserListQuery::TYPES)])
            ->max('synced_at');

        return is_string($value) && $value !== '' ? DbDateTime::parse($value) : null;
    }

    private function base(UserListQuery $query): Query
    {
        $q = (new Query($this->connection))
            ->from(['a' => '{{%order58_agents}}'])
            ->leftJoin(['l' => '{{%agent_login_activity}}'], 'l.agent_admin_id = a.admin_id')
            ->where(['a.user_type' => $query->type !== null ? [$query->type] : array_keys(UserListQuery::TYPES)]);

        $status = $query->storedStatus();

        if ($status !== null) {
            $q->andWhere(['a.status' => $status]);
        }

        if ($query->search !== '') {
            $or = [
                'or',
                ['like', 'a.username', $query->search],
                ['like', new Expression("CONCAT_WS(' ', a.first_name, a.last_name)"), $query->search],
            ];

            if (ctype_digit($query->search) && strlen($query->search) <= 18) {
                $or[] = ['a.admin_id' => (int) $query->search];
            }

            $q->andWhere($or);
        }

        return $q;
    }

    /** @param array<array-key, mixed> $row */
    private function hydrate(array $row): ManagedUser
    {
        $username = (string) $row['username'];
        $name = trim(self::text($row['first_name'] ?? null) . ' ' . self::text($row['last_name'] ?? null));
        $first = self::text($row['first_login_at'] ?? null);
        $last = self::text($row['last_login_at'] ?? null);

        return new ManagedUser(
            adminId: (int) $row['admin_id'],
            username: $username,
            displayName: $name === '' ? $username : $name,
            userType: (string) $row['user_type'],
            status: (string) $row['status'],
            firstLoginAt: $first === '' ? null : DbDateTime::parse($first),
            lastLoginAt: $last === '' ? null : DbDateTime::parse($last),
            loginCount: isset($row['login_count']) ? (int) $row['login_count'] : 0,
        );
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
