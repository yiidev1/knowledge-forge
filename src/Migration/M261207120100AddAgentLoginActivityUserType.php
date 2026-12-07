<?php

declare(strict_types=1);

namespace App\Migration;

use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;

/**
 * Records which kind of Order58 user each `agent_login_activity` row belongs to.
 *
 * The table already tracks agents, operation users and — since trainees could sign in — trainees, one row
 * per Order58 account, but nothing in the row said which. `user_type` says so: `AGENT`, `OPERATION` or
 * `TRAINEE`, written on every successful sign-in from the type Order58 (or the trusted mirror) reported
 * for that sign-in, so a user whose role changes in Order58 is re-labelled at their next sign-in.
 *
 * ## Additive only
 *
 * One nullable column and one CHECK. No existing value is changed: login counts, first and last login
 * times, usernames and display names are left exactly as they are, and the one-row-per-user unique key is
 * untouched.
 *
 * ## The backfill, and what it deliberately does not do
 *
 * Existing rows are labelled from the `order58_agents` mirror, joined on Order58's `admin_id`, but only
 * when the mirror's `user_type` is exactly `agent`, `operation` or `trainee` — compared as BINARY so the
 * case-sensitive allow-list of {@see \App\Agent\Domain\Order58Role} is matched exactly (`PreTraining`
 * stays out). Status is not consulted: an inactive agent was still an agent when they signed in.
 *
 * A row with no mirror row, or whose mirror type is anything else, is left NULL rather than guessed. Such
 * rows are reported after the migration and are labelled correctly the next time that person signs in.
 * The mirror holds a user's CURRENT type, so a backfilled label describes them as they are now, which
 * may differ from what they were at their last sign-in; their next sign-in replaces it with the truth.
 *
 * ## Reverting
 *
 * `down()` drops the CHECK and the column, so only the type labels are lost; every count and timestamp
 * survives. The labels are re-derivable from the mirror and are rewritten on each sign-in.
 */
final class M261207120100AddAgentLoginActivityUserType implements RevertibleMigrationInterface
{
    private const TABLE = '{{%agent_login_activity}}';
    private const MIRROR = '{{%order58_agents}}';
    private const CONSTRAINT = 'chk_agent_login_activity_user_type';

    public function up(MigrationBuilder $b): void
    {
        $b->execute(
            'ALTER TABLE ' . self::TABLE . ' '
            . 'ADD COLUMN `user_type` VARCHAR(16) NULL AFTER `display_name`, '
            . 'ADD CONSTRAINT `' . self::CONSTRAINT . '` '
            . 'CHECK (`user_type` IS NULL OR `user_type` IN (\'AGENT\',\'OPERATION\',\'TRAINEE\'))',
        );

        $b->execute(
            'UPDATE ' . self::TABLE . ' l '
            . 'JOIN ' . self::MIRROR . ' a ON a.`admin_id` = l.`agent_admin_id` '
            . 'SET l.`user_type` = UPPER(a.`user_type`) '
            . 'WHERE l.`user_type` IS NULL '
            . 'AND BINARY a.`user_type` IN (\'agent\', \'operation\', \'trainee\')',
        );
    }

    public function down(MigrationBuilder $b): void
    {
        $b->execute(
            'ALTER TABLE ' . self::TABLE . ' '
            . 'DROP CHECK `' . self::CONSTRAINT . '`, '
            . 'DROP COLUMN `user_type`',
        );
    }
}
