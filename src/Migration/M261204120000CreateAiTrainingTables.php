<?php

declare(strict_types=1);

namespace App\Migration;

use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;

/**
 * AI Order Training, phase 1: Original Orders, their items, and the jobs that synchronise them.
 *
 * ## Additive, and isolated from the Case Order mirror on purpose
 *
 * `order58_orders` holds Case Orders, and Manage Orders, Practice Orders, the store pickers, topics and
 * recordings all read every row of it as one. Writing Original Orders there would put them on those pages
 * without a single query changing. So they get tables of their own, keyed the same way — the pair
 * `(account_id, source_order_id)`, because an order id is unique only within its store — and an order
 * returned by both APIs lives once in each, neither ever overwriting the other.
 *
 * No existing table is altered. `down()` drops only what `up()` created; it is destructive for the
 * synchronised Original Order data alone, which can be fetched again from Order58.
 */
final class M261204120000CreateAiTrainingTables implements RevertibleMigrationInterface
{
    public function up(MigrationBuilder $b): void
    {
        /*
         * One row per Original Order. The typed columns are what the listing filters and sorts on; the
         * provider's whole record, payment secrets removed, is kept in `payload_json` for the next phase.
         */
        $b->execute(<<<'SQL'
            CREATE TABLE `ai_training_original_orders` (
              `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
              `account_id` BIGINT UNSIGNED NOT NULL,
              `source_order_id` BIGINT UNSIGNED NOT NULL,
              `uid` VARCHAR(64) NULL,
              `seq` VARCHAR(32) NULL,
              `type` VARCHAR(32) NULL,
              `status` VARCHAR(32) NULL,
              `payment_method` VARCHAR(32) NULL,
              `reservation_phone` VARCHAR(32) NULL,
              `total_amount` DECIMAL(12,5) NULL,
              `timezone` VARCHAR(64) NULL,
              `source_created_at` INT UNSIGNED NULL,
              `source_updated_at` INT UNSIGNED NULL,
              `payload_json` JSON NOT NULL,
              `content_hash` CHAR(64) NOT NULL,
              `items_status` VARCHAR(16) NOT NULL DEFAULT 'PENDING',
              `items_count` INT UNSIGNED NULL,
              `items_response_hash` CHAR(64) NULL,
              `items_synced_at` DATETIME NULL,
              `items_error` VARCHAR(255) NULL,
              `first_synced_at` DATETIME NOT NULL,
              `synced_at` DATETIME NOT NULL,
              `created_at` DATETIME NOT NULL,
              `updated_at` DATETIME NOT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `ux_ai_training_orders_identity` (`account_id`, `source_order_id`),
              KEY `ix_ai_training_orders_created` (`source_created_at`, `source_order_id`),
              KEY `ix_ai_training_orders_store_created` (`account_id`, `source_created_at`, `source_order_id`),
              CONSTRAINT `chk_ai_training_orders_items_status`
                CHECK (`items_status` IN ('PENDING', 'SYNCED', 'EMPTY', 'FAILED'))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);

        // The lines, column for column what `order58_order_items` holds, so the same mapper and the
        // same canonical comparison form serve both — and the next phase reads one shape.
        $b->execute(<<<'SQL'
            CREATE TABLE `ai_training_original_order_items` (
              `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
              `store_account_id` BIGINT UNSIGNED NOT NULL,
              `source_order_id` BIGINT UNSIGNED NOT NULL,
              `source_item_id` BIGINT UNSIGNED NOT NULL,
              `name` TEXT NOT NULL,
              `qty` DECIMAL(12,3) NOT NULL DEFAULT '0.000',
              `desc` TEXT NULL,
              `price` DECIMAL(15,5) NULL,
              `cost_price` DECIMAL(15,5) NULL,
              `type` VARCHAR(100) NULL,
              `account_id` BIGINT UNSIGNED NULL,
              `user_id` BIGINT UNSIGNED NULL,
              `order_id` BIGINT UNSIGNED NULL,
              `data` LONGTEXT NULL,
              `customer_id` BIGINT UNSIGNED NULL,
              `product_id` BIGINT UNSIGNED NULL,
              `tag` TEXT NULL,
              `pack_idx` INT NULL,
              `flag` VARCHAR(50) NULL,
              `print_idx` INT NULL,
              `deleted` TINYINT NULL,
              `free_qty` DECIMAL(12,3) NULL,
              `position` INT UNSIGNED NOT NULL,
              `comparison_json` JSON NOT NULL,
              `content_hash` CHAR(64) NOT NULL,
              `created_at` DATETIME NOT NULL,
              `updated_at` DATETIME NOT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `ux_ai_training_items_identity` (`store_account_id`, `source_order_id`, `source_item_id`),
              KEY `ix_ai_training_items_order` (`store_account_id`, `source_order_id`, `position`),
              CONSTRAINT `fk_ai_training_items_order` FOREIGN KEY (`store_account_id`, `source_order_id`)
                REFERENCES `ai_training_original_orders` (`account_id`, `source_order_id`)
                ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);

        /*
         * One synchronisation request: a store and an inclusive date range.
         *
         * `active_store` is the store while the job is unfinished and NULL after, so the unique key on it
         * allows exactly one unfinished job per store — two people pressing Sync for the same store join
         * one job instead of racing two — while finished jobs pile up freely as history.
         */
        $b->execute(<<<'SQL'
            CREATE TABLE `ai_training_sync_jobs` (
              `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
              `account_id` BIGINT UNSIGNED NOT NULL,
              `date_from` DATE NOT NULL,
              `date_to` DATE NOT NULL,
              `status` VARCHAR(16) NOT NULL DEFAULT 'PENDING',
              `stage` VARCHAR(16) NOT NULL DEFAULT 'LIST',
              `requested_by_type` VARCHAR(16) NOT NULL,
              `requested_by_id` BIGINT UNSIGNED NOT NULL,
              `orders_received` INT UNSIGNED NOT NULL DEFAULT 0,
              `orders_inserted` INT UNSIGNED NOT NULL DEFAULT 0,
              `orders_updated` INT UNSIGNED NOT NULL DEFAULT 0,
              `orders_unchanged` INT UNSIGNED NOT NULL DEFAULT 0,
              `orders_skipped` INT UNSIGNED NOT NULL DEFAULT 0,
              `items_synced` INT UNSIGNED NOT NULL DEFAULT 0,
              `items_skipped` INT UNSIGNED NOT NULL DEFAULT 0,
              `items_failed` INT UNSIGNED NOT NULL DEFAULT 0,
              `list_attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
              `error_summary` VARCHAR(500) NULL,
              `retry_after` DATETIME NULL,
              `lease_token` CHAR(32) NULL,
              `lease_expires_at` DATETIME NULL,
              `active_store` BIGINT UNSIGNED
                GENERATED ALWAYS AS (CASE WHEN `status` IN ('PENDING', 'RUNNING') THEN `account_id` END) STORED,
              `started_at` DATETIME NULL,
              `finished_at` DATETIME NULL,
              `created_at` DATETIME NOT NULL,
              `updated_at` DATETIME NOT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `ux_ai_training_sync_jobs_active_store` (`active_store`),
              KEY `ix_ai_training_sync_jobs_status` (`status`, `id`),
              KEY `ix_ai_training_sync_jobs_store` (`account_id`, `id`),
              CONSTRAINT `chk_ai_training_sync_jobs_status`
                CHECK (`status` IN ('PENDING', 'RUNNING', 'COMPLETED', 'PARTIAL', 'FAILED')),
              CONSTRAINT `chk_ai_training_sync_jobs_stage` CHECK (`stage` IN ('LIST', 'ITEMS', 'DONE')),
              CONSTRAINT `chk_ai_training_sync_jobs_requester`
                CHECK (`requested_by_type` IN ('ADMIN', 'OPERATION')),
              CONSTRAINT `chk_ai_training_sync_jobs_range` CHECK (`date_to` >= `date_from`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);

        /*
         * Each order a job received, and where its items stand within that job. The primary key is what
         * stops one job asking for the same order's items twice; the state is what makes a job resumable
         * after an interruption and retryable after a failure.
         */
        $b->execute(<<<'SQL'
            CREATE TABLE `ai_training_sync_job_orders` (
              `job_id` BIGINT UNSIGNED NOT NULL,
              `account_id` BIGINT UNSIGNED NOT NULL,
              `source_order_id` BIGINT UNSIGNED NOT NULL,
              `order_outcome` VARCHAR(16) NOT NULL,
              `items_state` VARCHAR(16) NOT NULL DEFAULT 'PENDING',
              `items_attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
              `next_attempt_at` DATETIME NULL,
              `items_error` VARCHAR(255) NULL,
              `created_at` DATETIME NOT NULL,
              `updated_at` DATETIME NOT NULL,
              PRIMARY KEY (`job_id`, `account_id`, `source_order_id`),
              KEY `ix_ai_training_job_orders_queue` (`job_id`, `items_state`, `next_attempt_at`),
              CONSTRAINT `fk_ai_training_job_orders_job` FOREIGN KEY (`job_id`)
                REFERENCES `ai_training_sync_jobs` (`id`) ON DELETE CASCADE,
              CONSTRAINT `chk_ai_training_job_orders_outcome`
                CHECK (`order_outcome` IN ('INSERTED', 'UPDATED', 'UNCHANGED')),
              CONSTRAINT `chk_ai_training_job_orders_items`
                CHECK (`items_state` IN ('PENDING', 'SYNCED', 'EMPTY', 'SKIPPED', 'FAILED'))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
    }

    public function down(MigrationBuilder $b): void
    {
        $b->execute('DROP TABLE IF EXISTS `ai_training_sync_job_orders`');
        $b->execute('DROP TABLE IF EXISTS `ai_training_sync_jobs`');
        $b->execute('DROP TABLE IF EXISTS `ai_training_original_order_items`');
        $b->execute('DROP TABLE IF EXISTS `ai_training_original_orders`');
    }
}
