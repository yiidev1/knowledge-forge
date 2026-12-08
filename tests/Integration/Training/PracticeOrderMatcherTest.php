<?php

declare(strict_types=1);

namespace App\Tests\Integration\Training;

use App\OrderTesting\Application\ImportReport;
use App\OrderTesting\Application\SyncOutcome;
use App\OrderTesting\Infrastructure\DbTestAttemptRepository;
use App\Tests\Support\IntegrationDb;
use App\Training\Application\Session\PracticeOrderMatcher;
use App\Training\Domain\TrainingAttempt;
use App\Training\Infrastructure\DbTrainingAttemptRepository;
use Codeception\Test\Unit;
use DateTimeImmutable;
use DateTimeZone;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

use function bin2hex;
use function gmdate;
use function random_bytes;
use function str_ends_with;
use function str_repeat;

/**
 * Finish Training finds the Practice Order the existing import linked to THIS attempt's practice — and,
 * when there is none, says why. It never links an order itself.
 */
final class PracticeOrderMatcherTest extends Unit
{
    private const STORE = 987655985;
    private const ORDER = 15275271;

    private ConnectionInterface $connection;
    private DateTimeImmutable $now;

    protected function _before(): void
    {
        $this->connection = IntegrationDb::connectOrSkip();

        if (!str_ends_with((string) $this->connection->createCommand('SELECT DATABASE()')->queryScalar(), '_test')) {
            self::markTestSkipped('Writes rows; run with DB_NAME set to a *_test database.');
        }

        $this->cleanup();
        $this->now = new DateTimeImmutable('2026-12-04 20:30:00', new DateTimeZone('UTC'));
    }

    protected function _after(): void
    {
        if (isset($this->connection)) {
            $this->cleanup();
        }
    }

    public function testTheLinkedPracticeOrderIsUsed(): void
    {
        $practice = $this->practice('ADMIN', 7, '-10 minutes', '+50 minutes');
        $this->demo(1001, '-2 minutes', $practice);
        $found = $this->matcher()->find($this->training($practice), $this->ran(), $this->now);

        self::assertSame('linked', $found['reason']);
        self::assertSame(1001, (int) $found['row']['demo_order_id']);
    }

    /** Matching is the import's alone: an order it left unlinked is reported, never linked here. */
    public function testAnUnlinkedOrderIsReportedNotLinked(): void
    {
        $mine = $this->practice('ADMIN', 7, '-10 minutes', '+50 minutes');
        $this->practice('AGENT', 99, '-8 minutes', '+52 minutes'); // another trainee on the same order
        $this->demo(1003, '-2 minutes', null);
        $found = $this->matcher()->find($this->training($mine), $this->ran(), $this->now);

        self::assertNull($found['row']);
        self::assertSame('unlinked', $found['reason']);
        self::assertNull((new Query($this->connection))->select('matched_attempt_id')->from('{{%order_testing_demo_orders}}')->where(['demo_order_id' => 1003])->scalar());
    }

    /**
     * The same person may start the same order again while their practice is still open (Start resumes it):
     * the order counted for the first training never completes the second. The first can still Finish again.
     */
    public function testAnOrderAlreadyCountedForAnotherTrainingIsNotUsedAgain(): void
    {
        $practice = $this->practice('ADMIN', 7, '-10 minutes', '+50 minutes');
        $row = $this->demo(1009, '-2 minutes', $practice);
        $first = $this->training($practice);
        (new DbTrainingAttemptRepository($this->connection))->update($first->id, ['demo_order_id' => $row], $this->now);
        $second = $this->training($practice, 'other');

        $found = $this->matcher()->find($second, $this->ran(), $this->now);
        self::assertNull($found['row']);
        self::assertSame('counted', $found['reason']);
        self::assertStringContainsString('already counted', $found['message']);

        self::assertSame('linked', $this->matcher()->find($first, $this->ran(), $this->now)['reason']);
    }

    public function testAnOrderLinkedToAnotherPracticeIsNotUsed(): void
    {
        $mine = $this->practice('ADMIN', 7, '-10 minutes', '+50 minutes');
        $theirs = $this->practice('AGENT', 99, '-9 minutes', '+51 minutes');
        $this->demo(1007, '-2 minutes', $theirs);
        $found = $this->matcher()->find($this->training($mine), $this->ran(), $this->now);

        self::assertNull($found['row']);
        self::assertSame('taken', $found['reason']);
    }

    public function testAnOlderSubmissionIsNeverUsed(): void
    {
        $practice = $this->practice('ADMIN', 7, '-10 minutes', '+50 minutes');
        $this->demo(1004, '-3 hours', null);
        $found = $this->matcher()->find($this->training($practice), $this->ran(), $this->now);

        self::assertNull($found['row']);
        self::assertSame('not_arrived', $found['reason']);
        self::assertStringContainsString('#' . self::ORDER, $found['message']);
    }

    /** A result is saved once: a second Finish (a re-check and a click at once) never re-scores. */
    public function testAResultIsSavedOnce(): void
    {
        $repo = new DbTrainingAttemptRepository($this->connection);
        $attempt = $this->training($this->practice('ADMIN', 7, '-10 minutes', '+50 minutes'));

        self::assertTrue($repo->complete($attempt->id, ['score' => 80.0], $this->now));
        self::assertFalse($repo->complete($attempt->id, ['score' => 10.0], $this->now));
        self::assertSame('80.0', (string) (new Query($this->connection))->select('score')->from('{{%ai_training_attempts}}')->where(['id' => $attempt->id])->scalar());
    }

    public function testAFolderProblemIsReportedAsSuch(): void
    {
        $practice = $this->practice('ADMIN', 7, '-10 minutes', '+50 minutes');
        $found = $this->matcher()->find($this->training($practice), SyncOutcome::unusable('the folder does not exist'), $this->now);

        self::assertSame('import_unusable', $found['reason']);
        self::assertStringContainsString('the folder does not exist', $found['message']);
    }

    public function testARefusedFileIsReportedAsSuch(): void
    {
        $practice = $this->practice('ADMIN', 7, '-10 minutes', '+50 minutes');
        $report = new ImportReport();
        $report->refuse(self::ORDER . '-1006.json', 'is_test is not 1, so this is not a demo order');
        $found = $this->matcher()->find($this->training($practice), SyncOutcome::ran($report), $this->now);

        self::assertSame('refused', $found['reason']);
    }

    private function matcher(): PracticeOrderMatcher
    {
        return new PracticeOrderMatcher($this->connection, new DbTestAttemptRepository($this->connection));
    }

    private function ran(): SyncOutcome
    {
        return SyncOutcome::ran(new ImportReport());
    }

    private function practice(string $type, int $actor, string $started, string $expires): int
    {
        $this->connection->createCommand()->insert('{{%order_testing_attempts}}', [
            'public_id' => bin2hex(random_bytes(16)),
            'store_source_id' => self::STORE,
            'source_order_id' => self::ORDER,
            'initiated_by_type' => $type,
            'initiated_by_id' => $actor,
            'status' => 'STARTED',
            'started_at' => $this->now->modify($started)->format('Y-m-d H:i:s'),
            'expires_at' => $this->now->modify($expires)->format('Y-m-d H:i:s'),
            'created_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ])->execute();

        return (int) $this->connection->getLastInsertID();
    }

    private function demo(int $demoId, string $created, ?int $matched): int
    {
        $this->connection->createCommand()->insert('{{%order_testing_demo_orders}}', [
            'public_id' => bin2hex(random_bytes(16)),
            'store_source_id' => self::STORE,
            'source_order_id' => self::ORDER,
            'demo_order_id' => $demoId,
            'matched_attempt_id' => $matched,
            'order_created_at' => $this->now->modify($created)->getTimestamp(),
            'source_filename' => self::ORDER . '-' . $demoId . '.json',
            'content_hash' => str_repeat('0', 64),
            'raw_payload' => '{}',
            'imported_at' => gmdate('Y-m-d H:i:s'),
            'created_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ])->execute();

        return (int) $this->connection->getLastInsertID();
    }

    private function training(int $practice, string $actor = 'me'): TrainingAttempt
    {
        $repo = new DbTrainingAttemptRepository($this->connection);
        $attempt = $repo->openOrCreate('case', self::STORE, self::ORDER, 'ADMIN', $actor === 'me' ? 7 : 8, 'Test', ['items' => []], ['items' => []], $this->now);
        $repo->update($attempt->id, ['practice_attempt_id' => $practice], $this->now);

        return $repo->find($attempt->publicId) ?? self::fail('attempt missing');
    }

    private function cleanup(): void
    {
        $this->connection->createCommand()->delete('{{%ai_training_attempts}}', ['account_id' => self::STORE])->execute();
        $this->connection->createCommand()->delete('{{%order_testing_demo_orders}}', ['store_source_id' => self::STORE])->execute();
        $this->connection->createCommand()->delete('{{%order_testing_attempts}}', ['store_source_id' => self::STORE])->execute();
    }
}
