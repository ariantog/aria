<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\WarehouseItem;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\WarehouseOnOrderService;
use App\Support\ShopeeTestPushDetector;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Increment warehouse_item.on_order when Shopee ops must pack / print AWB (no Jubelio placeholder).
 */
class ShopeePushWebhookOnOrderApplicator
{
    public function __construct(
        private MarketplaceOnOrderReserveEligibility $reserveEligibility,
        private ShopeeSyncWarehouseResolver $shopeeSyncWarehouseResolver,
        private ShopeeOrderLineSummary $lineSummary,
        private WarehouseOnOrderService $warehouseOnOrder,
        private ShopeeSyncInvoicePrefix $shopeeInvoicePrefix,
        private ShopeeAdminOpenApiService $shopeeApi,
        private OmnichannelPostSellItemMatcher $itemMatcher,
        private ShopeeFlexiOnOrderFollowUp $flexiOnOrderFollowUp,
        private OmnichannelOnOrderPendingLineService $pendingLines,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('marketplace.on_order.enabled', true);
    }

    /**
     * @param  array<string, mixed>  $fullPayload  Whole Shopee push envelope (code, shop_id, data, …)
     */
    public function applyFromPush(array $fullPayload): void
    {
        if (! $this->enabled() || ! $this->warehouseOnOrder->columnAvailable()) {
            return;
        }

        $pushCode = isset($fullPayload['code']) ? (int) $fullPayload['code'] : 0;
        if ($pushCode !== 3) {
            return;
        }

        $shopId = isset($fullPayload['shop_id']) ? (int) $fullPayload['shop_id'] : null;

        $pushData = is_array($fullPayload['data'] ?? null) ? $fullPayload['data'] : [];
        $orderRef = $this->resolveOrderSn($pushData);
        $orderStatus = isset($pushData['status']) ? (string) $pushData['status'] : null;

        if ($orderRef === ''
            || ShopeeTestPushDetector::isTestPush($orderRef, $pushData, $fullPayload)) {
            return;
        }

        $channelOrder = $this->channelOrderForEligibility($orderRef, $orderStatus);
        if (! $this->reserveEligibility->shouldReserve($channelOrder, $fullPayload)) {
            return;
        }

        $this->applyFromShopeeContext($shopId, $orderRef, $orderStatus, $pushData);
    }

    /**
     * After detail enrich when push omitted item_list but aria gudang is known.
     *
     * @param  array<string, mixed>|null  $orderDetailRow  get_order_detail order_list[0]
     */
    public function applyFromEnrichedChannelOrder(
        ?int $shopId,
        string $orderRef,
        ?string $orderStatus,
        ?array $orderDetailRow = null,
        int $preferredWarehouseId = 0,
    ): void {
        $this->applyFromShopeeContext(
            $shopId,
            $orderRef,
            $orderStatus,
            [],
            $orderDetailRow,
            $preferredWarehouseId,
        );
    }

    /**
     * @param  array<string, mixed>  $pushData
     * @param  array<string, mixed>|null  $orderDetailRow
     */
    public function applyFromShopeeContext(
        ?int $shopId,
        string $orderRef,
        ?string $orderStatus,
        array $pushData = [],
        ?array $orderDetailRow = null,
        int $preferredWarehouseId = 0,
    ): void {
        if (! $this->enabled() || ! $this->warehouseOnOrder->columnAvailable()) {
            return;
        }

        if ($orderRef === ''
            || ShopeeTestPushDetector::isTestPush($orderRef, $pushData, $pushData)) {
            return;
        }

        $channelOrder = $this->channelOrderForEligibility($orderRef, $orderStatus);
        $eligibilityPayload = $pushData !== []
            ? ['data' => $pushData]
            : (is_array($orderDetailRow) ? $orderDetailRow : null);
        if (! $this->reserveEligibility->shouldReserve($channelOrder, $eligibilityPayload)) {
            return;
        }

        $detailRow = $orderDetailRow;
        $lines = $this->lineSummary->fromOrderRow($detailRow ?? $pushData)['lines'] ?? [];

        if ($lines === []) {
            $detailRow = $this->fetchOrderDetailRow($orderRef, $shopId) ?? $detailRow;
            if ($detailRow !== null) {
                $lines = $this->lineSummary->fromOrderRow($detailRow)['lines'] ?? [];
            }
        }

        if ($lines === []) {
            return;
        }

        $warehouseId = $preferredWarehouseId > 0
            ? $preferredWarehouseId
            : $this->shopeeSyncWarehouseResolver->ariaWarehouseIdFromPickupPayload($shopId, $pushData, $detailRow);

        if ($warehouseId <= 0) {
            return;
        }

        $this->applyLines(
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            $orderRef,
            $warehouseId,
            $lines,
        );

        if ($this->shopeeInvoicePrefix->isFlexiExportShop($shopId)) {
            $this->flexiOnOrderFollowUp->afterReserve($shopId, $orderRef, $warehouseId, $lines);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    public function applyLines(string $channel, string $orderRef, int $warehouseId, array $lines): void
    {
        if ($warehouseId <= 0 || $lines === [] || ! Schema::hasTable('marketplace_on_order_reservations')) {
            return;
        }

        foreach ($lines as $line) {
            $qty = (float) ($line['qty'] ?? 0);
            if ($qty <= 0) {
                continue;
            }

            $item = $this->itemMatcher->resolveItemForOnOrderReservation($channel, $line);
            if ($item === null) {
                $this->pendingLines->queueUnlinkedLine($channel, $orderRef, $warehouseId, $line);

                continue;
            }

            $itemId = (int) $item->id;

            $existing = MarketplaceOnOrderReservation::query()
                ->where('channel', $channel)
                ->where('order_ref', $orderRef)
                ->where('warehouse_id', $warehouseId)
                ->where('item_id', $itemId)
                ->first();

            if ($existing !== null) {
                continue;
            }

            MarketplaceOnOrderReservation::query()->create([
                'channel' => $channel,
                'order_ref' => $orderRef,
                'warehouse_id' => $warehouseId,
                'item_id' => $itemId,
                'qty' => $qty,
            ]);

            if ($this->warehouseOnOrder->columnAvailable()) {
                WarehouseItem::applyOnOrderDelta($warehouseId, $itemId, $qty);
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchOrderDetailRow(string $orderSn, ?int $shopId): ?array
    {
        $orderSn = trim($orderSn);
        if ($orderSn === '') {
            return null;
        }

        try {
            $detail = $this->shopeeApi->getOrderDetail(
                $orderSn,
                $shopId,
                ShopeeFlexiOrderDetailFields::OPTIONAL,
            );
            $row = is_array($detail) ? ($detail['response']['order_list'][0] ?? null) : null;

            return is_array($row) ? $row : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $pushData
     */
    private function channelOrderForEligibility(string $orderRef, ?string $fallbackStatus): MarketplaceChannelOrder
    {
        $order = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order !== null) {
            return $order;
        }

        return new MarketplaceChannelOrder([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'order_ref' => $orderRef,
            'order_status' => $fallbackStatus,
        ]);
    }

    /**
     * @param  array<string, mixed>  $pushData
     */
    private function resolveOrderSn(array $pushData): string
    {
        if (isset($pushData['ordersn']) && $pushData['ordersn'] !== '') {
            return trim((string) $pushData['ordersn']);
        }

        if (isset($pushData['order_sn']) && $pushData['order_sn'] !== '') {
            return trim((string) $pushData['order_sn']);
        }

        return '';
    }
}