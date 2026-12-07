<?php

declare(strict_types=1);

namespace App\Migration;

use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;

/**
 * The permanent audit of administrator impersonation ("Login as User" on User Management).
 *
 * ## `impersonation_sessions` — one row per impersonation
 *
 * Who acted (`admin_user_id` = `admin_users.id`, with the username as it was), as whom (Order58's
 * `admin_id`, username, `user_type` and `status` exactly as Order58 reported them when the impersonation
 * began), when it began and ended, how long it lasted, and how it ended (`end_reason`: `returned`,
 * `expired`, `session_cleared` — sign-out, a revoked session or another sign-in — `admin_invalid`,
 * `session_mismatch`). `public_id` is a random 32-hex id that also appears in the application log lines, so
 * the two records can be matched. An open row (`ended_at IS NULL`) is an impersonation still in progress,
 * or one whose browser simply went away (its session expired without another request).
 *
 * ## `impersonation_events` — what happened around them
 *
 * `refused`: a "Login as User" that did not start (no session row), with the reason code. `action`: one
 * state-changing request made while impersonating — method, path, route name and route arguments (the ids
 * of whatever it acted on), the HTTP status and the request's correlation id. Never a request body, query
 * string, password, token or session id.
 *
 * Usernames are snapshots: a later rename in either system does not rewrite the audit. No foreign key to
 * `admin_users`, so the record outlives an administrator account.
 *
 * ## Reverting
 *
 * `down()` drops both tables (and with them the audit history). Run the companion migration's `down()`
 * first, which removes the columns that point here.
 */
final class M261207140000CreateImpersonationAudit implements RevertibleMigrationInterface
{
    public function up(MigrationBuilder $b): void
    {
        $b->execute(<<<'SQL'
            CREATE TABLE `impersonation_sessions` (
              `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
              `public_id` CHAR(32) NOT NULL,
              `admin_user_id` BIGINT UNSIGNED NOT NULL,
              `admin_username` VARCHAR(190) NOT NULL,
              `target_admin_id` BIGINT UNSIGNED NOT NULL,
              `target_username` VARCHAR(150) NOT NULL,
              `target_user_type` VARCHAR(16) NOT NULL,
              `target_status` VARCHAR(32) NOT NULL,
              `started_at` DATETIME NOT NULL,
              `start_correlation_id` VARCHAR(64) NULL,
              `ended_at` DATETIME NULL,
              `duration_seconds` INT UNSIGNED NULL,
              `end_reason` VARCHAR(32) NULL,
              `end_correlation_id` VARCHAR(64) NULL,
              `created_at` DATETIME NOT NULL,
              `updated_at` DATETIME NOT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `ux_impersonation_sessions_public` (`public_id`),
              KEY `ix_impersonation_sessions_admin` (`admin_user_id`, `started_at`),
              KEY `ix_impersonation_sessions_target` (`target_admin_id`, `started_at`),
              KEY `ix_impersonation_sessions_open` (`ended_at`),
              CONSTRAINT `chk_impersonation_sessions_type` CHECK (`target_user_type` IN ('agent', 'operation', 'trainee')),
              CONSTRAINT `chk_impersonation_sessions_reason` CHECK (`end_reason` IS NULL OR `end_reason` IN ('returned', 'expired', 'session_cleared', 'admin_invalid', 'session_mismatch')),
              CONSTRAINT `chk_impersonation_sessions_end` CHECK ((`ended_at` IS NULL) = (`end_reason` IS NULL))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);

        $b->execute(<<<'SQL'
            CREATE TABLE `impersonation_events` (
              `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
              `session_id` BIGINT UNSIGNED NULL,
              `event` VARCHAR(16) NOT NULL,
              `admin_user_id` BIGINT UNSIGNED NOT NULL,
              `admin_username` VARCHAR(190) NOT NULL,
              `target_admin_id` BIGINT UNSIGNED NULL,
              `reason` VARCHAR(32) NULL,
              `http_method` VARCHAR(8) NULL,
              `path` VARCHAR(255) NULL,
              `route_name` VARCHAR(128) NULL,
              `route_arguments` JSON NULL,
              `http_status` SMALLINT UNSIGNED NULL,
              `correlation_id` VARCHAR(64) NULL,
              `created_at` DATETIME NOT NULL,
              PRIMARY KEY (`id`),
              KEY `ix_impersonation_events_session` (`session_id`, `id`),
              KEY `ix_impersonation_events_event` (`event`, `created_at`),
              KEY `ix_impersonation_events_target` (`target_admin_id`, `created_at`),
              CONSTRAINT `fk_impersonation_events_session` FOREIGN KEY (`session_id`) REFERENCES `impersonation_sessions` (`id`) ON DELETE CASCADE,
              CONSTRAINT `chk_impersonation_events_event` CHECK (`event` IN ('action', 'refused')),
              CONSTRAINT `chk_impersonation_events_shape` CHECK ((`event` = 'action' AND `session_id` IS NOT NULL) OR (`event` = 'refused' AND `session_id` IS NULL AND `reason` IS NOT NULL))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
    }

    public function down(MigrationBuilder $b): void
    {
        $b->execute('DROP TABLE IF EXISTS `impersonation_events`');
        $b->execute('DROP TABLE IF EXISTS `impersonation_sessions`');
    }
}
