<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Services\BookClosingService;
use Carbon\Carbon;

/**
 * The date a native SELL is written with.
 *
 * Normally the order's own date. Native posting has no age limit (ari, 2027-01-02), so an order can get its
 * SELL months late; its own date may then lie in a month that is closed for entry
 * ({@see BookClosingService}: before the first day of last month, the same rule the transaction form
 * applies to a SELL typed in by hand). Such a SELL is dated the day it is posted, and the closed month keeps
 * its numbers.
 */
class OmnichannelSellTransactionDate
{
    public function __construct(
        private BookClosingService $bookClosing,
    ) {}

    /**
     * @return array{date: string, order_date: ?string} `order_date` is set only when the SELL is not dated by it
     */
    public function forOrder(MarketplaceChannelOrder $order): array
    {
        $anchor = $order->marketplace_ordered_at ?? $order->last_event_at ?? $order->first_received_at;
        if ($anchor === null) {
            return ['date' => Carbon::now()->toDateString(), 'order_date' => null];
        }

        $orderDate = Carbon::parse($anchor);
        if ($this->bookClosing->isDateClosed($orderDate)) {
            return ['date' => Carbon::now()->toDateString(), 'order_date' => $orderDate->toDateString()];
        }

        return ['date' => $orderDate->toDateString(), 'order_date' => null];
    }

    /** Appended to the SELL's notes when {@see forOrder()} moved the date, so the reader sees why. */
    public static function lateNote(?string $orderDate): string
    {
        return $orderDate === null ? '' : " (order {$orderDate}, diposting terlambat: bulan order sudah ditutup)";
    }
}
