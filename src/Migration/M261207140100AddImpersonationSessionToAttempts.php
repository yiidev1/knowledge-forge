<?php

declare(strict_types=1);

namespace App\Migration;

use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;

use function array_keys;

/**
 * Marks the training attempts and Practice Orders an administrator created while impersonating.
 *
 * `impersonation_session_id` (nullable) on `ai_training_attempts` and `order_testing_attempts` names the
 * `impersonation_sessions` row in force when the row was created. NULL — every existing row, and every row a
 * user creates themselves — means the user did it. The actor columns (`actor_type`/`actor_id`,
 * `initiated_by_type`/`initiated_by_id`) are unchanged: they still name the effective user, whose history,
 * ownership and scores those rows belong to; the new column is what tells an administrator-assisted row
 * apart.
 *
 * ## Additive only
 *
 * Two nullable columns, two indexes, two foreign keys (`ON DELETE SET NULL`). No existing value changes; no
 * score, actor type or status is touched.
 *
 * ## Reverting
 *
 * `down()` drops the foreign keys, indexes and columns; the impersonation audit tables keep their own record.
 */
final class M261207140100AddImpersonationSessionToAttempts implements RevertibleMigrationInterface
{
    private const TABLES = [
        'ai_training_attempts' => 'actor_name',
        'order_testing_attempts' => 'initiated_by_id',
    ];

    public function up(MigrationBuilder $b): void
    {
        foreach (self::TABLES as $table => $after) {
            $b->execute(
                'ALTER TABLE `' . $table . '` '
                . 'ADD COLUMN `impersonation_session_id` BIGINT UNSIGNED NULL AFTER `' . $after . '`, '
                . 'ADD KEY `ix_' . $table . '_impersonation` (`impersonation_session_id`), '
                . 'ADD CONSTRAINT `fk_' . $table . '_impersonation` FOREIGN KEY (`impersonation_session_id`) '
                . 'REFERENCES `impersonation_sessions` (`id`) ON DELETE SET NULL',
            );
        }
    }

    public function down(MigrationBuilder $b): void
    {
        foreach (array_keys(self::TABLES) as $table) {
            $b->execute(
                'ALTER TABLE `' . $table . '` '
                . 'DROP FOREIGN KEY `fk_' . $table . '_impersonation`, '
                . 'DROP KEY `ix_' . $table . '_impersonation`, '
                . 'DROP COLUMN `impersonation_session_id`',
            );
        }
    }
}
