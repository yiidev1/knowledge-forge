<?php

declare(strict_types=1);

namespace App\Migration;

use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;

/**
 * Which AI voice provider an AI Order Training attempt used, and each person's choice for their next one.
 *
 * ## On the attempt: copied once, never re-read from the setting
 *
 * `ai_provider`, `ai_model` and `ai_voice` are written when an attempt is created (a draft whose call never
 * connected may still take the person's current choice), so a later change of the setting never rewrites
 * what an attempt used — Continue Training and Call Again keep the attempt's own provider and model. This is
 * the reasoning of {@see M260915100000AddTranscriptionProvider} (a job records its engine at enqueue).
 *
 * ## Existing rows
 *
 * Every attempt before this migration was voiced by OpenAI Realtime — the only provider the module ever had —
 * so the column's DEFAULT 'openai' states a fact for them. Their model and voice are NOT back-filled: the
 * configured model may have changed since, and a guessed value would be a fabricated history. NULL reads as
 * "not recorded".
 *
 * ## The preference
 *
 * `ai_training_preferences` holds one row per person (the attempt's actor identity: type + id), so trainees
 * and staff choose independently. A missing row means the default provider. No module had per-user settings
 * to reuse — the only settings table (`audio_to_text_settings`) is one global row.
 *
 * ## Indexes
 *
 * None on `ai_provider`: every list that shows or filters it already narrows to one order or one person
 * through the existing order/actor indexes, so the filter runs over a handful of rows.
 *
 * Raw SQL for the CHECK constraints, as the neighbouring migrations do.
 */
final class M261209100000AddAiProviderToTrainingAttempts implements RevertibleMigrationInterface
{
    private const ATTEMPTS = 'ai_training_attempts';
    private const PREFERENCES = 'ai_training_preferences';
    private const TABLE_OPTIONS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci';

    public function up(MigrationBuilder $b): void
    {
        $b->execute(
            'ALTER TABLE `' . self::ATTEMPTS . '` '
            . 'ADD COLUMN `ai_provider` VARCHAR(16) NOT NULL DEFAULT \'openai\' AFTER `call_end_reason`, '
            . 'ADD COLUMN `ai_model` VARCHAR(64) NULL AFTER `ai_provider`, '
            . 'ADD COLUMN `ai_voice` VARCHAR(64) NULL AFTER `ai_model`, '
            . 'ADD CONSTRAINT `chk_ai_training_attempts_provider` CHECK (`ai_provider` IN (\'openai\', \'gemini\'))',
        );

        $b->execute(
            'CREATE TABLE `' . self::PREFERENCES . '` (
                `actor_type` VARCHAR(16) NOT NULL,
                `actor_id` BIGINT UNSIGNED NOT NULL,
                `ai_provider` VARCHAR(16) NOT NULL,
                `updated_at` DATETIME NOT NULL,
                PRIMARY KEY (`actor_type`, `actor_id`),
                CONSTRAINT `chk_ai_training_preferences_provider` CHECK (`ai_provider` IN (\'openai\', \'gemini\'))
            ) ' . self::TABLE_OPTIONS,
        );
    }

    public function down(MigrationBuilder $b): void
    {
        $b->execute('DROP TABLE `' . self::PREFERENCES . '`');
        $b->execute(
            'ALTER TABLE `' . self::ATTEMPTS . '` '
            . 'DROP CHECK `chk_ai_training_attempts_provider`, '
            . 'DROP COLUMN `ai_voice`, '
            . 'DROP COLUMN `ai_model`, '
            . 'DROP COLUMN `ai_provider`',
        );
    }
}
