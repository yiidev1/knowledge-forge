<?php

declare(strict_types=1);

namespace App\Migration;

use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;

/**
 * AI Order Training (Phase 2): one row per training attempt — a person, an order, a voice call, the
 * Practice Order they entered and the result.
 *
 * Additive only. One new table; no existing table is altered.
 *
 *  - `expected_json` is the expected order as it stood when the attempt started, so a later sync of
 *    the source order never changes an attempt's answer key or its score.
 *  - `scenario_json`, `state_json` and `transcript_json` are server-side only: the customer scenario,
 *    what the AI customer has said so far, and the conversation.
 *  - `practice_attempt_id` is the existing Order Testing attempt the Practice Order link opened; the
 *    demo order Order58 records for it is matched through that row, never by store and time alone.
 *  - One OPEN attempt per person and order: a generated column and a UNIQUE key, so a double click or
 *    two tabs resume the same attempt rather than create two.
 */
final class M261204160000CreateAiTrainingAttempts implements RevertibleMigrationInterface
{
    public function up(MigrationBuilder $b): void
    {
        $b->execute(<<<'SQL'
            CREATE TABLE `ai_training_attempts` (
              `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
              `public_id` CHAR(32) NOT NULL,
              `source` VARCHAR(16) NOT NULL,
              `account_id` BIGINT UNSIGNED NOT NULL,
              `source_order_id` BIGINT UNSIGNED NOT NULL,
              `actor_type` VARCHAR(16) NOT NULL,
              `actor_id` BIGINT UNSIGNED NOT NULL,
              `actor_name` VARCHAR(190) NULL,
              `status` VARCHAR(16) NOT NULL DEFAULT 'OPEN',
              `call_status` VARCHAR(16) NOT NULL DEFAULT 'NOT_STARTED',
              `expected_json` JSON NOT NULL,
              `scenario_json` JSON NOT NULL,
              `state_json` JSON NOT NULL,
              `transcript_json` JSON NOT NULL,
              `call_started_at` DATETIME NULL,
              `call_ended_at` DATETIME NULL,
              `call_seconds` INT UNSIGNED NULL,
              `call_end_reason` VARCHAR(32) NULL,
              `practice_attempt_id` BIGINT UNSIGNED NULL,
              `demo_order_id` BIGINT UNSIGNED NULL,
              `score` DECIMAL(5,1) NULL,
              `result_json` JSON NULL,
              `failure_reason` VARCHAR(255) NULL,
              `finished_at` DATETIME NULL,
              `created_at` DATETIME NOT NULL,
              `updated_at` DATETIME NOT NULL,
              `open_slot` TINYINT UNSIGNED
                GENERATED ALWAYS AS (CASE WHEN `status` IN ('OPEN', 'AWAITING') THEN 1 END) STORED,
              PRIMARY KEY (`id`),
              UNIQUE KEY `ux_ai_training_attempts_public` (`public_id`),
              UNIQUE KEY `ux_ai_training_attempts_open` (`actor_type`, `actor_id`, `source`, `account_id`, `source_order_id`, `open_slot`),
              KEY `ix_ai_training_attempts_order` (`account_id`, `source_order_id`, `created_at`),
              KEY `ix_ai_training_attempts_actor` (`actor_type`, `actor_id`, `created_at`),
              KEY `ix_ai_training_attempts_practice` (`practice_attempt_id`),
              CONSTRAINT `chk_ai_training_attempts_source` CHECK (`source` IN ('original', 'case')),
              CONSTRAINT `chk_ai_training_attempts_status` CHECK (`status` IN ('OPEN', 'AWAITING', 'COMPLETED', 'CANCELLED')),
              CONSTRAINT `chk_ai_training_attempts_call` CHECK (`call_status` IN ('NOT_STARTED', 'IN_CALL', 'ENDED'))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
    }

    public function down(MigrationBuilder $b): void
    {
        $b->execute('DROP TABLE IF EXISTS `ai_training_attempts`');
    }
}
