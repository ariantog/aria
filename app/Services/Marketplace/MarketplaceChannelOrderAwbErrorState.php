<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Support\Facades\Schema;

/**
 * Persist AWB prepare/download failures on marketplace_channel_orders for the Error ops pill.
 */
class MarketplaceChannelOrderAwbErrorState
{
    public function __construct(
        private MarketplaceChannelOrderWorkflowResolver $workflowResolver,
    ) {}

    public function columnsReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'error_status');
    }

    public function persistFailure(string $channel, string $orderRef, string $message): void
    {
        $this->persistFailures($channel, [$orderRef], $message);
    }

    /**
     * @param  list<string>  $orderRefs
     */
    public function persistFailures(string $channel, array $orderRefs, string $message): void
    {
        if (! $this->columnsReady()) {
            return;
        }

        $channel = strtolower(trim($channel));
        $message = mb_substr(trim($message), 0, 255);
        if ($channel === '' || $message === '') {
            return;
        }

        $blockReason = mb_substr('AWB: '.$message, 0, 255);

        foreach ($this->normalizeOrderRefs($orderRefs) as $orderRef) {
            $order = MarketplaceChannelOrder::query()
                ->where('channel', $channel)
                ->where('order_ref', $orderRef)
                ->first();

            if ($order === null) {
                continue;
            }

            if (Schema::hasColumn('marketplace_channel_orders', 'post_sell_block_reason')) {
                $order->post_sell_block_reason = $blockReason;
            }
            $this->workflowResolver->refreshOrder($order);
        }
    }

    /**
     * @param  list<string>  $orderRefs
     */
    public function clearForSuccessfulAwb(string $channel, array $orderRefs): void
    {
        if (! $this->columnsReady()) {
            return;
        }

        $channel = strtolower(trim($channel));
        if ($channel === '') {
            return;
        }

        foreach ($this->normalizeOrderRefs($orderRefs) as $orderRef) {
            $order = MarketplaceChannelOrder::query()
                ->where('channel', $channel)
                ->where('order_ref', $orderRef)
                ->first();

            if ($order === null) {
                continue;
            }

            if ((string) ($order->error_status ?? '') !== MarketplaceChannelOrderWorkflowStatus::ERROR_AWB_FAILED) {
                continue;
            }

            if (Schema::hasColumn('marketplace_channel_orders', 'post_sell_block_reason')) {
                $block = trim((string) ($order->post_sell_block_reason ?? ''));
                if ($block !== '' && (str_contains(strtolower($block), 'awb') || str_contains(strtolower($block), 'label'))) {
                    $order->post_sell_block_reason = null;
                }
            }
            $order->error_status = null;
            $order->error_message = null;
            $this->workflowResolver->refreshOrder($order);
        }
    }

    /**
     * @param  list<string>  $orderRefs
     * @return list<string>
     */
    private function normalizeOrderRefs(array $orderRefs): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn ($ref) => trim((string) $ref),
            $orderRefs,
        ))));
    }
}
