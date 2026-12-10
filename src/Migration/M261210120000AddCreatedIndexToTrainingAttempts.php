<?php

declare(strict_types=1);

namespace App\Migration;

use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;

/**
 * AI Training Reports: an index on the attempt's start time.
 *
 * Every report is a date range over `ai_training_attempts.created_at` (the attempt's start, the documented
 * date of a training). The existing indexes lead with the order (`account_id, source_order_id, created_at`)
 * or the person (`actor_type, actor_id, created_at`), so a range over all people and stores could only be
 * answered by reading the whole table — fine for today's few hundred rows, not for the volumes the reports
 * are built for.
 *
 * Additive and online (InnoDB builds a secondary index without blocking writes); no row is touched.
 * Rollback: `./yii migrate:down` drops the index and nothing else — the reports keep working, only slower.
 */
final class M261210120000AddCreatedIndexToTrainingAttempts implements RevertibleMigrationInterface
{
    private const TABLE = '{{%ai_training_attempts}}';
    private const INDEX = 'ix_ai_training_attempts_created';

    public function up(MigrationBuilder $b): void
    {
        $b->createIndex(self::TABLE, self::INDEX, ['created_at']);
    }

    public function down(MigrationBuilder $b): void
    {
        $b->dropIndex(self::TABLE, self::INDEX);
    }
}
