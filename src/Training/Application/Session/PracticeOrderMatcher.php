<?php

declare(strict_types=1);

namespace App\Training\Application\Session;

use App\OrderTesting\Application\SyncOutcome;
use App\OrderTesting\Domain\TestAttemptRepositoryInterface;
use App\Training\Domain\TrainingAttempt;
use DateTimeImmutable;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

use function is_array;
use function preg_match;
use function preg_quote;
use function sprintf;

/**
 * Finds the Practice Order a training attempt produced — and, when there is none, says why.
 *
 * Matching is the EXISTING rule, unchanged: the demo-order import links an arriving order to the
 * practice attempt whose open window covers the moment Order58 created it, when exactly one does. This
 * class only reads that link. When there is none, it explains the situation in words a trainee (or an
 * administrator reading the log) can act on; it never links anything itself.
 */
final readonly class PracticeOrderMatcher
{
    public function __construct(
        private ConnectionInterface $connection,
        private TestAttemptRepositoryInterface $practiceAttempts,
    ) {}

    /**
     * @return array{row: array<array-key, mixed>|null, reason: string, message: string}
     */
    public function find(TrainingAttempt $attempt, ?SyncOutcome $import, DateTimeImmutable $now): array
    {
        $practiceId = (int) $attempt->practiceAttemptId;

        // A practice stays open for its whole time limit and the same person pressing Start again resumes
        // it, so one practice can serve two trainings of the same order. A Practice Order already counted
        // for another training is never counted again: each training needs its own submitted order.
        $linked = (new Query($this->connection))
            ->select(['d.*'])
            ->from(['d' => '{{%order_testing_demo_orders}}'])
            ->where(['d.matched_attempt_id' => $practiceId, 'd.store_source_id' => $attempt->accountId, 'd.source_order_id' => $attempt->sourceOrderId])
            ->andWhere(['not exists', $this->countedElsewhere($attempt)])
            ->orderBy(['d.order_created_at' => SORT_DESC, 'd.id' => SORT_DESC])
            ->one();

        if (is_array($linked)) {
            return ['row' => $linked, 'reason' => 'linked', 'message' => ''];
        }

        return ['row' => null] + $this->whyNot($attempt, $practiceId, $import, $now);
    }

    /** Another training attempt that already holds the demo order `d`. */
    private function countedElsewhere(TrainingAttempt $attempt): Query
    {
        return (new Query($this->connection))
            ->select(['t.id'])
            ->from(['t' => '{{%ai_training_attempts}}'])
            ->where('{{t}}.[[demo_order_id]] = {{d}}.[[id]]')
            ->andWhere(['<>', 't.id', $attempt->id]);
    }

    /** @return array{reason: string, message: string} */
    private function whyNot(TrainingAttempt $attempt, int $practiceId, ?SyncOutcome $import, DateTimeImmutable $now): array
    {
        $practice = $this->practiceAttempts->byIds([$practiceId])[$practiceId] ?? null;

        if ($practice === null) {
            return ['reason' => 'no_practice', 'message' => 'Open Practice Order from this page, submit the order, then press Finish Training.'];
        }

        if ($import !== null && $import->problem !== null) {
            return ['reason' => 'import_unusable', 'message' => 'Submitted Practice Orders cannot be read on this server (' . $import->problem . '). Please tell your administrator.'];
        }

        foreach ($import?->report?->refusals ?? [] as $refusal) {
            if (preg_match('/^' . preg_quote((string) $attempt->sourceOrderId, '/') . '-\d+\.json: /', $refusal) === 1) {
                return ['reason' => 'refused', 'message' => 'Your Practice Order arrived but could not be read (' . $refusal . '). Please tell your administrator.'];
            }
        }

        // Orders for this order that arrived since the practice opened, by whom they are linked.
        $since = $practice->startedAt->getTimestamp();
        $arrived = (new Query($this->connection))
            ->select(['matched_attempt_id'])
            ->from('{{%order_testing_demo_orders}}')
            ->where(['store_source_id' => $attempt->accountId, 'source_order_id' => $attempt->sourceOrderId])
            ->andWhere(['>=', 'order_created_at', $since])
            ->andWhere(['<=', 'order_created_at', $now->getTimestamp()])
            ->column();

        foreach ($arrived as $matched) {
            if ($matched === null) {
                return ['reason' => 'unlinked', 'message' => 'A Practice Order for this order arrived but could not be linked to your practice (for example, someone else was practising the same order at that moment). Please tell your administrator.'];
            }
        }

        $counted = (new Query($this->connection))
            ->from(['d' => '{{%order_testing_demo_orders}}'])
            ->where(['d.matched_attempt_id' => $practiceId, 'd.store_source_id' => $attempt->accountId, 'd.source_order_id' => $attempt->sourceOrderId])
            ->exists();

        if ($counted) {
            return ['reason' => 'counted', 'message' => 'The Practice Order submitted for this order was already counted for your earlier training. Submit a new order in your Practice Order tab, then press Finish Training.'];
        }

        if ($arrived !== []) {
            return ['reason' => 'taken', 'message' => 'The Practice Orders that arrived for this order belong to another practice. Submit your order in your Practice Order tab.'];
        }

        return ['reason' => 'not_arrived', 'message' => sprintf(
            'Waiting for your Practice Order: nothing submitted for order #%d has reached Knowledge Forge yet%s.',
            $attempt->sourceOrderId,
            $import !== null && $import->busy ? ' (the import was busy just now)' : '',
        )];
    }
}
