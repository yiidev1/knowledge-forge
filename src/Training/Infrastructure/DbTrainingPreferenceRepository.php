<?php

declare(strict_types=1);

namespace App\Training\Infrastructure;

use App\Shared\Infrastructure\Db\DbDateTime;
use DateTimeImmutable;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

use function is_string;

/**
 * `ai_training_preferences`: each person's AI voice provider for their NEXT trainings, keyed by the same actor
 * identity the attempts carry (type + id), so staff, agents and trainees choose independently. No row = the
 * default provider.
 */
final readonly class DbTrainingPreferenceRepository
{
    private const TABLE = '{{%ai_training_preferences}}';

    public function __construct(private ConnectionInterface $connection) {}

    public function providerFor(string $actorType, int $actorId): ?string
    {
        $value = (new Query($this->connection))
            ->select(['ai_provider'])
            ->from(self::TABLE)
            ->where(['actor_type' => $actorType, 'actor_id' => $actorId])
            ->scalar();

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function save(string $actorType, int $actorId, string $provider, DateTimeImmutable $now): void
    {
        $this->connection->createCommand(
            'INSERT INTO {{%ai_training_preferences}} (actor_type, actor_id, ai_provider, updated_at)
             VALUES (:type, :id, :provider, :now)
             ON DUPLICATE KEY UPDATE ai_provider = VALUES(ai_provider), updated_at = VALUES(updated_at)',
            [':type' => $actorType, ':id' => $actorId, ':provider' => $provider, ':now' => DbDateTime::format($now)],
        )->execute();
    }
}
