<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\WarehouseItem;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only stock truth + maintainer on_order context for channel order detail (native post).
 */
class OmnichannelOrderStockPostPresenter
{
    public function __construct(
        private OmnichannelPostSellEligibility $eligibility,
        private OmnichannelPostSellLineResolver $lineResolver,
        private OmnichannelPostSellItemMatcher $itemMatcher,
        private OmnichannelSettingStore $settings,
        private OmnichannelShippedOrderPoster $poster,
        private OmnichannelOrderPostFixActions $fixActions,
    ) {}

    /**
     * @return array{
     *     show: bool,
     *     post_sell_block_reason: ?string,
     *     warehouse: array{id: int, name: ?string},
     *     lines: list<array<string, mixed>>,
     *     listing_buffer: int,
     *     adjust_url: ?string,
     *     can_adjust_on_order: bool,
     *     order_fix_actions: list<array{id: string, label: string, url: string, style: string, description?: string}>,
     * }
     */
    public function forOrder(MarketplaceChannelOrder $order, string $urlChannel): array
    {
        $empty = [
            'show' => false,
            'post_sell_block_reason' => null,
            'warehouse' => ['id' => 0, 'name' => null],
            'lines' => [],
            'listing_buffer' => 0,
            'adjust_url' => null,
            'can_adjust_on_order' => false,
            'order_fix_actions' => [],
        ];

        if (! $this->shouldShow($order)) {
            return $empty;
        }

        $warehouseId = (int) ($order->aria_warehouse_id ?? 0);
        $warehouseName = null;
        if ($warehouseId > 0) {
            $warehouseName = Addrbook::query()->whereKey($warehouseId)->value('name');
        }

        $blockReason = $this->resolvePostSellBlockReason($order);

        $rawLines = $this->lineResolver->persistedLinesForOrder($order);
        $listingBuffer = $this->settings->getInt(OmnichannelSettingStore::KEY_SHOPEE_LOW_STOCK_THRESHOLD, 0);

        $lines = [];
        $channel = (string) $order->channel;
        $orderRef = (string) $order->order_ref;

        foreach ($rawLines as $index => $rawLine) {
            $lines[] = $this->buildLineRow(
                $channel,
                $orderRef,
                $warehouseId,
                $warehouseName,
                $rawLine,
                $index,
                $listingBuffer,
            );
        }

        $adjustUrl = $warehouseId > 0 && $orderRef !== ''
            ? route('omnichannel.orders.adjust-on-order', [
                'channel' => strtolower($urlChannel),
                'orderRef' => $orderRef,
            ])
            : null;

        return [
            'show' => true,
            'post_sell_block_reason' => $blockReason,
            'warehouse' => [
                'id' => $warehouseId,
                'name' => $warehouseName !== null ? (string) $warehouseName : null,
            ],
            'lines' => $lines,
            'listing_buffer' => $listingBuffer,
            'adjust_url' => $adjustUrl,
            'can_adjust_on_order' => $adjustUrl !== null,
            'order_fix_actions' => $this->fixActions->forOrder($order, $blockReason, $lines),
        ];
    }

    private function shouldShow(MarketplaceChannelOrder $order): bool
    {
        if (! $this->eligibility->masterEnabled()) {
            return false;
        }
        if (! $this->eligibility->passesChannelAllowlist($order)) {
            return false;
        }
        if ((int) ($order->aria_warehouse_id ?? 0) <= 0) {
            return false;
        }
        if ($this->eligibility->alreadyPosted($order)) {
            return false;
        }
        if ($this->hasPersistedBlockReason($order)) {
            return true;
        }

        return $this->eligibility->canOfferManualPost($order);
    }

    private function hasPersistedBlockReason(MarketplaceChannelOrder $order): bool
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_block_reason')) {
            return false;
        }

        return trim((string) ($order->post_sell_block_reason ?? '')) !== '';
    }

    private function resolvePostSellBlockReason(MarketplaceChannelOrder $order): ?string
    {
        if (Schema::hasColumn('marketplace_channel_orders', 'post_sell_block_reason')) {
            $raw = trim((string) ($order->post_sell_block_reason ?? ''));
            if ($raw !== '') {
                return $raw;
            }
        }

        $diagnose = $this->poster->diagnosePrimarySkipReason($order);

        return $diagnose !== '(would post)' ? $diagnose : null;
    }

    /**
     * @param  array<string, mixed>  $rawLine
     * @return array<string, mixed>
     */
    private function buildLineRow(
        string $channel,
        string $orderRef,
        int $warehouseId,
        ?string $warehouseName,
        array $rawLine,
        int $index,
        int $listingBuffer,
    ): array {
        $qtyNeeded = (float) ($rawLine['qty'] ?? 0);
        $marketplaceLineId = $this->marketplaceLineId($channel, $rawLine);

        $match = $this->itemMatcher->match($channel, [$rawLine]);
        $matchError = $match['error'];
        $item = null;
        $itemId = 0;
        $itemCode = null;
        $physical = null;
        $onOrder = null;
        $reservationQty = null;
        $sellableListing = null;
        $physicalShort = false;
        $itemLinksUrl = null;

        if ($matchError === null && $match['items'] !== []) {
            $matched = $match['items'][0];
            $itemId = (int) $matched['itemId'];
            $itemCode = (string) $matched['code'];
            $item = Item::query()->find($itemId);

            $wi = WarehouseItem::query()
                ->where('warehouse_id', $warehouseId)
                ->where('item_id', $itemId)
                ->first();

            $physical = $wi ? (float) $wi->quantity : 0.0;
            $onOrder = $wi ? (float) $wi->on_order : 0.0;
            $reservationQty = $this->reservationSum($channel, $orderRef, $warehouseId, $itemId);
            $sellableListing = max(0.0, $physical - $onOrder - $listingBuffer);
            $physicalShort = $qtyNeeded > $physical;

            $itemLinksUrl = route('omnichannel.item-links.index', array_filter([
                'warehouse_id' => $warehouseId > 0 ? $warehouseId : null,
                'channel' => $channel,
                'q' => $itemCode !== '' ? $itemCode : ($rawLine['sku'] ?? null),
            ]));
        } elseif ($matchError !== null) {
            $sku = strtoupper(trim((string) ($rawLine['sku'] ?? '')));
            $itemLinksUrl = route('omnichannel.item-links.index', array_filter([
                'warehouse_id' => $warehouseId > 0 ? $warehouseId : null,
                'channel' => $channel,
                'q' => $sku !== '' ? $sku : null,
            ]));
        }

        $lineFixActions = $this->fixActions->forLine(
            $channel,
            $warehouseId,
            $rawLine,
            $matchError,
            $item,
            $physicalShort,
        );

        return [
            'line_index' => $index,
            'marketplace_line_id' => $marketplaceLineId,
            'marketplace_sku' => strtoupper(trim((string) ($rawLine['sku'] ?? ''))),
            'item_id' => $itemId > 0 ? $itemId : null,
            'item_code' => $itemCode,
            'item_name' => $item?->name,
            'warehouse_id' => $warehouseId,
            'warehouse_name' => $warehouseName,
            'qty_needed' => $qtyNeeded,
            'physical_qty' => $physical,
            'on_order' => $onOrder,
            'reservation_qty' => $reservationQty,
            'sellable_listing_hint' => $sellableListing,
            'listing_buffer' => $listingBuffer,
            'physical_short_for_native_post' => $physicalShort,
            'match_error' => $matchError,
            'fix_actions' => $lineFixActions,
            'item_links_url' => $itemLinksUrl,
            'shopee_item_id' => isset($rawLine['shopee_item_id']) ? (int) $rawLine['shopee_item_id'] : null,
            'shopee_model_id' => isset($rawLine['shopee_model_id']) ? (int) $rawLine['shopee_model_id'] : null,
            'jubelio_stock_check_url' => $itemId > 0
                ? route('jubelio.stock.cek', ['item_id' => $itemId])
                : null,
            'sell_create_url' => route('transactions.create', ['type' => 'sell']),
        ];
    }

    /**
     * @param  array<string, mixed>  $rawLine
     */
    private function marketplaceLineId(string $channel, array $rawLine): string
    {
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $modelId = (int) ($rawLine['shopee_model_id'] ?? 0);
            $itemId = (int) ($rawLine['shopee_item_id'] ?? 0);
            if ($modelId > 0) {
                return $itemId > 0 ? "{$itemId}/{$modelId}" : (string) $modelId;
            }
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $skuId = trim((string) ($rawLine['tiktok_shop_sku_id'] ?? ''));
            if ($skuId !== '') {
                return $skuId;
            }
            $productId = trim((string) ($rawLine['tiktok_shop_product_id'] ?? ''));
            if ($productId !== '') {
                return $productId;
            }
        }

        $sku = trim((string) ($rawLine['sku'] ?? ''));

        return $sku !== '' ? $sku : '—';
    }

    private function reservationSum(string $channel, string $orderRef, int $warehouseId, int $itemId): ?float
    {
        if (! Schema::hasTable('marketplace_on_order_reservations')) {
            return null;
        }

        $sum = MarketplaceOnOrderReservation::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->sum('qty');

        return (float) $sum;
    }
}
