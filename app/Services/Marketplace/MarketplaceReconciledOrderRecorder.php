<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceMissedPushGap;
use App\Models\MarketplaceReconciledOrder;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only audit of orders brought in through missed-push reconcile (one logical row per channel + order_ref;
 * a later successful ingest updates the same row — latest wins).
 */
class MarketplaceReconciledOrderRecorder
{
    public function recordSuccessfulIngest(
        string $channel,
        string $shopRef,
        string $orderRef,
        string $ingestVia,
        ?CarbonInterface $platformCreatedAt = null,
        ?CarbonInterface $platformUpdateAt = null,
        ?string $orderStatusAtDetect = null,
        ?CarbonInterface $detectedAt = null,
        ?int $missedPushGapId = null,
        ?string $reconcileRunId = null,
        ?CarbonInterface $ingestedAt = null,
    ): void {
        if (! Schema::hasTable('marketplace_reconciled_orders')) {
            return;
        }

        $channel = strtolower(trim($channel));
        $orderRef = trim($orderRef);
        if ($channel === '' || $orderRef === '') {
            return;
        }

        $ariaOrder = MarketplaceChannelOrder::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($ariaOrder === null) {
            return;
        }

        if ($platformCreatedAt === null && $ariaOrder->marketplace_ordered_at !== null) {
            $platformCreatedAt = $ariaOrder->marketplace_ordered_at;
        }

        if ($missedPushGapId === null) {
            $gap = MarketplaceMissedPushGap::query()
                ->where('channel', $channel)
                ->where('order_ref', $orderRef)
                ->first();
            $missedPushGapId = $gap?->id;
            $detectedAt ??= $gap?->detected_at;
            $orderStatusAtDetect ??= $gap?->order_status;
            $platformUpdateAt ??= $gap?->platform_update_at;
        }

        MarketplaceReconciledOrder::query()->updateOrCreate(
            [
                'channel' => $channel,
                'order_ref' => $orderRef,
            ],
            [
                'shop_ref' => $shopRef !== '' ? $shopRef : $ariaOrder->shop_ref,
                'order_status_at_detect' => $orderStatusAtDetect,
                'platform_created_at' => $platformCreatedAt,
                'platform_update_at' => $platformUpdateAt,
                'detected_at' => $detectedAt,
                'ingested_at' => $ingestedAt ?? now(),
                'aria_channel_order_id' => $ariaOrder->id,
                'aria_order_first_received_at' => $ariaOrder->first_received_at,
                'ingest_via' => $ingestVia,
                'reconcile_run_id' => $reconcileRunId,
                'missed_push_gap_id' => $missedPushGapId,
            ],
        );
    }
}
