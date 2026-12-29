<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Support\Facades\Schema;

/**
 * Splits bulk AWB work by stored courier label so incompatible marketplace batches are not combined.
 */
class MarketplaceChannelOrderAwbCourierPartition
{
    /**
     * @param  list<string>  $orderRefs
     * @return list<list<string>> One batch per distinct shipping_agent (stable input order within batch)
     */
    public function partitionOrderRefs(string $channel, array $orderRefs): array
    {
        $orderRefs = array_values(array_filter(array_map(
            static fn ($ref) => trim((string) $ref),
            $orderRefs,
        )));
        if ($orderRefs === []) {
            return [];
        }

        if (! Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')) {
            return [$orderRefs];
        }

        $agentByRef = MarketplaceChannelOrder::query()
            ->where('channel', $channel)
            ->whereIn('order_ref', $orderRefs)
            ->get(['order_ref', 'shipping_agent'])
            ->keyBy('order_ref');

        $batches = [];
        foreach ($orderRefs as $orderRef) {
            $agent = $this->normalizeAgent($agentByRef->get($orderRef)?->shipping_agent);
            $batches[$agent][] = $orderRef;
        }

        return array_values($batches);
    }

    /**
     * @param  list<string>  $orderRefs
     */
    public function hasMultipleCouriers(string $channel, array $orderRefs): bool
    {
        return count($this->partitionOrderRefs($channel, $orderRefs)) > 1;
    }

    private function normalizeAgent(mixed $shippingAgent): string
    {
        $label = trim((string) $shippingAgent);

        return $label !== '' ? mb_strtolower($label) : '_unknown';
    }

    public function shopeeChannel(): string
    {
        return MarketplaceWebhookRecorder::CHANNEL_SHOPEE;
    }

    public function tiktokChannel(): string
    {
        return MarketplaceWebhookRecorder::CHANNEL_TIKTOK;
    }
}