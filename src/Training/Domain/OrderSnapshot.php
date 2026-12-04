<?php

declare(strict_types=1);

namespace App\Training\Domain;

use App\Order58\Domain\Items\Order58OrderItem;
use App\Order58\Domain\Orders\Order58Order;

/**
 * One order as a sync is about to store it: the order and its complete item list, together — or the
 * order and the reason its items could not be fetched.
 *
 * The two travel together so they are written together: an order never appears without its items, and
 * items never appear under an order that was not saved.
 */
final readonly class OrderSnapshot
{
    /**
     * @param list<Order58OrderItem>|null $items null when the items could not be fetched
     */
    private function __construct(
        public Order58Order $order,
        public bool $exists,
        public ?array $items,
        public ?string $itemsHash,
        public bool $itemsChanged,
        public ?string $error,
    ) {}

    /**
     * @param list<Order58OrderItem> $items
     * @param bool $itemsChanged false when the provider's answer is byte-for-byte the stored one
     */
    public static function complete(Order58Order $order, bool $exists, array $items, string $itemsHash, bool $itemsChanged): self
    {
        return new self($order, $exists, $items, $itemsHash, $itemsChanged, null);
    }

    public static function failed(Order58Order $order, bool $exists, string $error): self
    {
        return new self($order, $exists, null, null, false, $error);
    }

    public function isComplete(): bool
    {
        return $this->items !== null;
    }
}
