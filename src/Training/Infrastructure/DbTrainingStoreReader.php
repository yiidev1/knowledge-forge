<?php

declare(strict_types=1);

namespace App\Training\Infrastructure;

use App\Shared\Web\Actor\PracticeStoreScope;
use App\Training\Domain\TrainingStore;
use App\Training\Domain\TrainingStoreReaderInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Expression\Expression;
use Yiisoft\Db\Query\Query;

use function is_array;

/**
 * Stores from the existing `order58_stores` mirror — never the Store API, and never our own primary key:
 * `source_id` is the account id Order58's endpoints take.
 */
final readonly class DbTrainingStoreReader implements TrainingStoreReaderInterface
{
    public function __construct(private ConnectionInterface $connection) {}

    public function all(bool $agentScope): array
    {
        $query = (new Query($this->connection))
            ->select(['source_id', 'name', 'company'])
            ->from(['tst' => 'order58_stores'])
            ->orderBy(['name' => SORT_ASC, 'source_id' => SORT_ASC]);

        if ($agentScope) {
            $query->where(new Expression(PracticeStoreScope::storeSql('tst', 'source_id')));
        }

        $stores = [];

        foreach ($query->all() as $row) {
            if (is_array($row)) {
                $stores[] = $this->hydrate($row);
            }
        }

        return $stores;
    }

    public function find(int $accountId): ?TrainingStore
    {
        $row = (new Query($this->connection))
            ->select(['source_id', 'name', 'company'])
            ->from('order58_stores')
            ->where(['source_id' => $accountId])
            ->one();

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /** @param array<array-key, mixed> $row */
    private function hydrate(array $row): TrainingStore
    {
        return new TrainingStore(
            (int) $row['source_id'],
            (string) $row['name'],
            isset($row['company']) ? (string) $row['company'] : null,
        );
    }
}
