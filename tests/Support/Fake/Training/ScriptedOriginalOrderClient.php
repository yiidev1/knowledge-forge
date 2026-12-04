<?php

declare(strict_types=1);

namespace App\Tests\Support\Fake\Training;

use App\Training\Client\OriginalOrderApiFailed;
use App\Training\Client\OriginalOrderClientInterface;
use Closure;
use RuntimeException;

use function array_shift;
use function count;
use function hash;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * Order58's Original Order endpoints, scripted — the sync tests make no network request.
 *
 * Each account's list and each order's items answer from a queue. The last entry of a queue repeats,
 * so a test scripts only what changes; an entry that is a failure is returned (items) or thrown (list).
 */
final class ScriptedOriginalOrderClient implements OriginalOrderClientInterface
{
    /** @var array<int, list<list<array<string, mixed>>|OriginalOrderApiFailed>> */
    private array $lists = [];

    /** @var array<int, list<list<array<string, mixed>>|OriginalOrderApiFailed>> */
    private array $items = [];

    /** @var list<array{int, string, string}> */
    public array $listCalls = [];

    /** @var list<array{int, int}> every item request, in order */
    public array $itemCalls = [];

    /** @var list<list<int>> the order ids of each parallel round */
    public array $rounds = [];

    /** @var list<int> the concurrency each round was asked for */
    public array $concurrency = [];

    /** @param list<array<string, mixed>>|OriginalOrderApiFailed ...$answers */
    public function scriptList(int $accountId, array|OriginalOrderApiFailed ...$answers): void
    {
        $this->lists[$accountId] = $answers;
    }

    /** @param list<array<string, mixed>>|OriginalOrderApiFailed ...$answers */
    public function scriptItems(int $orderId, array|OriginalOrderApiFailed ...$answers): void
    {
        $this->items[$orderId] = $answers;
    }

    public function listOrders(int $accountId, string $dateFrom, string $dateTo): array
    {
        $this->listCalls[] = [$accountId, $dateFrom, $dateTo];
        $answer = self::next($this->lists[$accountId]);

        if ($answer instanceof OriginalOrderApiFailed) {
            throw $answer;
        }

        return $answer;
    }

    public function listItemsFor(int $accountId, array $sourceOrderIds, int $concurrency, ?Closure $onAnswer = null): array
    {
        $this->rounds[] = $sourceOrderIds;
        $this->concurrency[] = $concurrency;
        $answers = [];

        foreach ($sourceOrderIds as $orderId) {
            $this->itemCalls[] = [$accountId, $orderId];
            $answer = self::next($this->items[$orderId]);
            $answers[$orderId] = $answer instanceof OriginalOrderApiFailed
                ? $answer
                : ['items' => $answer, 'hash' => hash('sha256', json_encode($answer, JSON_THROW_ON_ERROR))];

            if ($onAnswer !== null) {
                $onAnswer($orderId);
            }
        }

        return $answers;
    }

    /** @return list<int> the order ids whose items were asked for, in order */
    public function itemOrderIds(): array
    {
        $ids = [];

        foreach ($this->itemCalls as [, $orderId]) {
            $ids[] = $orderId;
        }

        return $ids;
    }

    /**
     * @param list<list<array<string, mixed>>|OriginalOrderApiFailed>|null $queue
     *
     * @return list<array<string, mixed>>|OriginalOrderApiFailed
     */
    private static function next(?array &$queue): array|OriginalOrderApiFailed
    {
        if ($queue === null || $queue === []) {
            throw new RuntimeException('The test did not script this request.');
        }

        return count($queue) > 1 ? array_shift($queue) : $queue[0];
    }
}
