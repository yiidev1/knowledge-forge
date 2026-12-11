<?php

declare(strict_types=1);

namespace App\Migration;

use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;

/**
 * Training call recordings (owner request 2026-12-10: "save one call recording for every five training attempts").
 *
 * ## The decision, on the attempt
 *
 * `recording_seq` is the attempt's number in its person's sequence (agents and trainees are one person: the same
 * Order58 `admin_id`, as everywhere in AI Order Training); `recording_selected` says whether that number was a
 * multiple of the interval in force when it was handed out. Both are written ONCE, when the attempt's first call
 * connects (with the attempt row locked), so a later change of the interval or a Call Again never re-decides it.
 * NULL `recording_seq` = not counted: started before the feature was on, while it was off, by an administrator or
 * operation user, or under Login as User. Existing rows stay NULL — no recording is invented for history.
 *
 * ## The counter, per person
 *
 * `ai_training_recording_counters` holds each person's last handed-out number. It is advanced with
 * `INSERT … ON DUPLICATE KEY UPDATE last_seq = LAST_INSERT_ID(last_seq + 1)` inside the same transaction as the
 * attempt update: the row lock serialises two attempts of one person started at the same moment (different
 * workers, tabs or browsers), so no number is handed out twice and none is skipped — never a COUNT + 1.
 *
 * ## The files, per call
 *
 * `ai_training_call_recordings` has one row per recorded call (Call Again adds a row): the private file's name
 * (relative to AI_TRAINING_RECORDING_DIR — the audio itself is never stored in the database), its size, the chunks
 * received, the duration and a status (`recording` while it arrives, `available` once finished and checked,
 * `partial` when the call ended without its last part, `failed` when nothing usable arrived).
 *
 * Additive; no existing row is touched. Rollback: `./yii migrate:down` drops both tables and the two columns
 * (recorded files stay on disk and can be deleted by hand).
 */
final class M261210200000CreateTrainingCallRecordings implements RevertibleMigrationInterface
{
    private const ATTEMPTS = 'ai_training_attempts';
    private const COUNTERS = 'ai_training_recording_counters';
    private const RECORDINGS = 'ai_training_call_recordings';
    private const TABLE_OPTIONS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci';

    public function up(MigrationBuilder $b): void
    {
        $b->execute(
            'ALTER TABLE `' . self::ATTEMPTS . '` '
            . 'ADD COLUMN `recording_seq` INT UNSIGNED NULL AFTER `ai_voice`, '
            . 'ADD COLUMN `recording_selected` TINYINT(1) NOT NULL DEFAULT 0 AFTER `recording_seq`',
        );
        $b->execute(
            'CREATE TABLE `' . self::COUNTERS . '` (
                `person_key` VARCHAR(40) NOT NULL,
                `last_seq` INT UNSIGNED NOT NULL,
                `updated_at` DATETIME NOT NULL,
                PRIMARY KEY (`person_key`)
            ) ' . self::TABLE_OPTIONS,
        );
        $b->execute(
            'CREATE TABLE `' . self::RECORDINGS . '` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `public_id` CHAR(32) NOT NULL,
                `attempt_id` BIGINT UNSIGNED NOT NULL,
                `call_no` SMALLINT UNSIGNED NOT NULL,
                `status` VARCHAR(16) NOT NULL,
                `file_name` VARCHAR(80) NOT NULL,
                `mime` VARCHAR(32) NOT NULL,
                `bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `chunks` INT UNSIGNED NOT NULL DEFAULT 0,
                `duration_seconds` INT UNSIGNED NULL,
                `ai_provider` VARCHAR(16) NOT NULL,
                `started_at` DATETIME NOT NULL,
                `finished_at` DATETIME NULL,
                `created_at` DATETIME NOT NULL,
                `updated_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `ux_ai_training_call_recordings_public` (`public_id`),
                UNIQUE KEY `ux_ai_training_call_recordings_call` (`attempt_id`, `call_no`),
                CONSTRAINT `fk_ai_training_call_recordings_attempt` FOREIGN KEY (`attempt_id`) REFERENCES `' . self::ATTEMPTS . '` (`id`) ON DELETE CASCADE,
                CONSTRAINT `chk_ai_training_call_recordings_status` CHECK (`status` IN (\'recording\', \'available\', \'partial\', \'failed\'))
            ) ' . self::TABLE_OPTIONS,
        );
    }

    public function down(MigrationBuilder $b): void
    {
        $b->execute('DROP TABLE `' . self::RECORDINGS . '`');
        $b->execute('DROP TABLE `' . self::COUNTERS . '`');
        $b->execute(
            'ALTER TABLE `' . self::ATTEMPTS . '` '
            . 'DROP COLUMN `recording_selected`, '
            . 'DROP COLUMN `recording_seq`',
        );
    }
}
