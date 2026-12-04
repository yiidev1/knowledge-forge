<?php

declare(strict_types=1);

namespace App\Training\Application;

use App\Shared\Order58\DemoLinkStatus;
use App\Shared\Order58\DemoOrderUrl;
use App\Training\Domain\OrderSource;
use App\Training\Domain\Readiness;
use App\Training\Domain\TrainingOrder;

/**
 * Whether an order can open a Practice Order: its details are complete, and the existing link rules
 * accept it.
 *
 * {@see DemoOrderUrl} is what Manage Orders and Practice Orders build their link with: the store's own
 * host (on a trusted Order58 domain), the order number, and the customer's phone in the shape Order58's
 * demo page takes. On top of that, an Original Order is only ready once its items are stored completely
 * — an order whose details failed or never arrived is listed, but never offered for training. A Case
 * Order carries its lines inside the order, so it has no such state. Computed from the row the listing
 * already read: no request, no extra query.
 */
final class PracticeReadiness
{
    public static function of(TrainingOrder $order): Readiness
    {
        if (!$order->storeKnown) {
            return Readiness::notReady(DemoLinkStatus::StoreNotFound->message());
        }

        if ($order->source === OrderSource::Original && $order->itemsStatus !== 'SYNCED' && $order->itemsStatus !== 'EMPTY') {
            return Readiness::notReady($order->itemsStatus === 'FAILED'
                ? 'Order details could not be fetched — sync again'
                : 'Order details not synchronised yet');
        }

        $link = DemoOrderUrl::for($order->host, $order->sourceOrderId, $order->phone);

        return $link->isReady() && $link->url !== null
            ? Readiness::ready($link->url)
            : Readiness::notReady($link->status->message());
    }
}
