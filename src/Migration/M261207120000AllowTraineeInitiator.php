<?php

declare(strict_types=1);

namespace App\Migration;

use RuntimeException;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;

use function sprintf;

/**
 * Admits the TRAINEE realm to Order Testing attempts.
 *
 * ## One constraint, nothing else — a third time
 *
 * The same ALTER as {@see M261012120000AllowOperationInitiator} and {@see M261014180000AllowAgentInitiator}:
 * the table was built polymorphic from the start, so admitting a realm costs one constraint and no
 * reshaping. No new column, no backfill, no touched row; every existing attempt keeps the pair it already
 * had.
 *
 * Order58 trainees open a Practice Order from inside an AI Order Training session, and that writes an
 * attempt here attributed to them. Without this the write is refused by the CHECK.
 *
 * ## TRAINEE ids are Order58's `admin_id`, the same space OPERATION and AGENT use
 *
 * Which is why the realm is stored beside the id: a trainee and an agent are rows in the same mirror and
 * are told apart by this column. The name-resolving joins that read attempts are qualified by realm and
 * were widened to include TRAINEE in the same change.
 *
 * ## Dropping and re-adding is the only way
 *
 * MySQL has no "alter check constraint". In 8.0 the two statements leave the column merely unconstrained
 * in between — never wrong — so a concurrent insert can only write a value the new constraint accepts.
 */
final class M261207120000AllowTraineeInitiator implements RevertibleMigrationInterface
{
    private const ATTEMPTS = '{{%order_testing_attempts}}';
    private const CONSTRAINT = 'chk_order_testing_attempts_type';

    public function up(MigrationBuilder $b): void
    {
        $b->execute('ALTER TABLE ' . self::ATTEMPTS . ' DROP CHECK `' . self::CONSTRAINT . '`');
        $b->execute(
            'ALTER TABLE ' . self::ATTEMPTS . ' ADD CONSTRAINT `' . self::CONSTRAINT . '` '
            . 'CHECK (`initiated_by_type` IN (\'ADMIN\',\'OPERATION\',\'AGENT\',\'TRAINEE\'))',
        );
    }

    /**
     * Refuses while any trainee-attributed attempt exists.
     *
     * Narrowing the constraint under rows it forbids is the destructive direction, and a practice somebody
     * did is still a record of who practised what — the same posture as the two migrations before it.
     */
    public function down(MigrationBuilder $b): void
    {
        $attributed = (int) $b->getDb()
            ->createCommand(
                'SELECT COUNT(*) FROM ' . self::ATTEMPTS . ' WHERE `initiated_by_type` = \'TRAINEE\'',
            )
            ->queryScalar();

        if ($attributed > 0) {
            throw new RuntimeException(sprintf(
                '%d Order Testing attempt(s) are attributed to the TRAINEE realm. Reverting would narrow '
                . 'the constraint under rows it forbids and lose who ran those tests. Remove or '
                . 're-attribute them deliberately first.',
                $attributed,
            ));
        }

        $b->execute('ALTER TABLE ' . self::ATTEMPTS . ' DROP CHECK `' . self::CONSTRAINT . '`');
        $b->execute(
            'ALTER TABLE ' . self::ATTEMPTS . ' ADD CONSTRAINT `' . self::CONSTRAINT . '` '
            . 'CHECK (`initiated_by_type` IN (\'ADMIN\',\'OPERATION\',\'AGENT\'))',
        );
    }
}
