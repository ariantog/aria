<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Models\User;
use App\Services\LocationAccessService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

class OmnichannelAwbScanService
{
    public const REASON_CANCELLED = 'Pesanan sudah DIBATALKAN. Jangan dikirim, kembalikan barang ke rak.';

    public const REASON_CANCEL_REQUESTED = 'Pembeli minta BATAL. Jangan dikirim dulu, jawab di tab Request Batal.';

    public function __construct(
        private MarketplaceUnlinkedItemsService $unlinkedItems,
        private LocationAccessService $locationAccess,
        private OmnichannelPostSellOrderFlagsRefresher $flagsRefresher,
        private MarketplaceChannelOrderOpsBucket $opsBucket,
        private OmnichannelShopeeAwbScanLookup $shopeeScanLookup,
        private OmnichannelTikTokAwbScanLookup $tikTokScanLookup,
        private OmnichannelUserWarehouseScope $warehouseScope,
        private ShopeeFlexiAwbStagingMoveCoordinator $flexiStagingMove,
        private MarketplaceChannelOrderBuyerCancelEvaluator $buyerCancelEvaluator,
        private OmnichannelBuyerCancelMarketplaceReconcile $buyerCancelReconcile,
    ) {}

    /**
     * @return list<array{key: string, label: string}>
     */
    public function channelOptions(): array
    {
        return [
            ['key' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE, 'label' => 'Shopee'],
            ['key' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'label' => 'TikTok Shop'],
            ['key' => 'tokopedia', 'label' => 'Tokopedia'],
        ];
    }

    /**
     * @return list<array{id: int, name: string, channels: list<string>}>
     */
    public function warehouseOptions(User $user): array
    {
        $options = $this->unlinkedItems->warehouseOptions();
        $filtered = [];

        foreach ($options as $row) {
            $warehouseId = (int) ($row['id'] ?? 0);
            if ($warehouseId <= 0) {
                continue;
            }

            if (! $this->userMayScanWarehouse($user, $warehouseId)) {
                continue;
            }

            $filtered[] = [
                'id' => $warehouseId,
                'name' => (string) ($row['name'] ?? ('Gudang #'.$warehouseId)),
                'channels' => array_values($row['channels'] ?? []),
            ];
        }

        return $filtered;
    }

    public function assertWarehouseAccess(User $user, int $warehouseId): void
    {
        if ($warehouseId <= 0) {
            throw new InvalidArgumentException('Gudang tidak valid.');
        }

        $warehouse = Addrbook::query()->find($warehouseId);
        if (! $warehouse || (int) $warehouse->type !== Addrbook::TYPE_WAREHOUSE) {
            throw new InvalidArgumentException('Gudang tidak valid.');
        }

        if (! $this->locationAccess->canAccessAddrbook($user, $warehouse)) {
            throw new InvalidArgumentException('Anda tidak memiliki akses ke gudang ini.');
        }

        if (! $this->userMayScanWarehouse($user, $warehouseId)) {
            throw new InvalidArgumentException('Gudang tidak ada di scope omnichannel Anda.');
        }

        $mapped = collect($this->unlinkedItems->warehouseOptions())
            ->first(fn (array $row) => (int) ($row['id'] ?? 0) === $warehouseId);

        if ($mapped === null) {
            throw new InvalidArgumentException('Gudang belum punya mapping marketplace omnichannel.');
        }
    }

    /**
     * @param  list<string>  $rawBarcodes
     * @return array{
     *   created: list<array{id: int, order_ref: string, channel: string}>,
     *   updated: list<array{id: int, order_ref: string, channel: string}>,
     *   skipped: list<array{raw: string, order_ref: string|null, reason: string}>
     * }
     */
    public function scanBarcodes(User $user, int $warehouseId, array $rawBarcodes): array
    {
        $this->assertWarehouseAccess($user, $warehouseId);

        if (! Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at')) {
            throw new InvalidArgumentException('Fitur scan AWB belum tersedia di database.');
        }

        $created = [];
        $updated = [];
        $skipped = [];
        $seenOrders = [];

        foreach ($rawBarcodes as $raw) {
            $rawString = $this->sanitizeBarcode(is_string($raw) ? $raw : '');
            if ($rawString === '') {
                continue;
            }

            $order = $this->findOrderForBarcode($warehouseId, $rawString);
            if ($order === null) {
                $skipped[] = [
                    'raw' => $rawString,
                    'order_ref' => null,
                    'reason' => 'Pesanan omnichannel tidak ditemukan di gudang ini.',
                ];

                continue;
            }

            $orderKey = strtolower((string) $order->channel).':'.$order->order_ref;
            if (isset($seenOrders[$orderKey])) {
                $skipped[] = [
                    'raw' => $rawString,
                    'order_ref' => (string) $order->order_ref,
                    'reason' => 'Duplikat dalam pengiriman ini.',
                ];

                continue;
            }
            $seenOrders[$orderKey] = true;

            $result = $this->scanSingleOrder($user, $order, $rawString);
            if ($result['status'] === 'skipped') {
                $skipped[] = [
                    'raw' => $rawString,
                    'order_ref' => (string) $order->order_ref,
                    'reason' => $result['reason'],
                ];

                continue;
            }

            $payload = [
                'id' => (int) $order->id,
                'order_ref' => (string) $order->order_ref,
                'channel' => (string) $order->channel,
            ];

            if ($result['status'] === 'created') {
                $created[] = $payload;
            } else {
                $updated[] = $payload;
            }
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
        ];
    }

    /**
     * @return string|null User-visible FLEXI MOVE warning when skip-scan succeeded but MOVE failed; null otherwise
     */
    public function markScannedWithoutBarcode(User $user, MarketplaceChannelOrder $order): ?string
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at')) {
            throw new InvalidArgumentException('Fitur scan AWB belum tersedia di database.');
        }

        $warehouseId = (int) ($order->aria_warehouse_id ?? 0);
        $this->assertWarehouseAccess($user, $warehouseId);

        $channel = strtolower((string) $order->channel);
        if ($channel !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            throw new InvalidArgumentException('Lewati scan hanya untuk pesanan Shopee.');
        }

        if (! $this->opsBucket->awbMintaDoneForOrder($order)) {
            throw new InvalidArgumentException('Minta AWB dulu di Current orders.');
        }

        if ($order->awb_scanned_at !== null) {
            throw new InvalidArgumentException('Pesanan sudah discan.');
        }

        $cancelRefusal = $this->openCancelRequestRefusal($order);
        if ($cancelRefusal !== null) {
            throw new InvalidArgumentException($cancelRefusal);
        }

        if (! $this->opsBucket->qualifiesForAwaitingAwbScan($order)) {
            throw new InvalidArgumentException('Pesanan tidak menunggu scan AWB.');
        }

        $order->awb_scanned_at = now();
        if (Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_by')) {
            $order->awb_scanned_by = (int) $user->id;
        }

        $order->save();
        $this->flagsRefresher->refreshOrder($order->fresh() ?? $order);

        $shopId = (int) ($order->shop_ref ?? 0);
        $orderRef = trim((string) $order->order_ref);
        if ($shopId <= 0 || $orderRef === '') {
            return null;
        }

        return $this->flexiStagingMove->afterFlexiOpsTrigger($shopId, $orderRef);
    }

    public function findOrderForMarkReady(
        int $warehouseId,
        ?int $orderId = null,
        ?string $channel = null,
        ?string $orderRef = null,
    ): ?MarketplaceChannelOrder {
        if ($orderId !== null && $orderId > 0) {
            return MarketplaceChannelOrder::query()
                ->where('id', $orderId)
                ->where('aria_warehouse_id', $warehouseId)
                ->first();
        }

        $channelKey = strtolower(trim((string) $channel));
        $ref = trim((string) $orderRef);
        if ($channelKey === '' || $ref === '') {
            return null;
        }

        return MarketplaceChannelOrder::query()
            ->where('aria_warehouse_id', $warehouseId)
            ->where('channel', $channelKey)
            ->where('order_ref', $ref)
            ->orderByDesc('last_event_at')
            ->first();
    }

    /**
     * Why the parcel must stay while the buyer's cancel request is open, or null when there is none. The
     * marketplace is asked first, so a request the seller already rejected in Seller Center (or the buyer
     * withdrew) does not keep the parcel on the shelf until the next reconcile run.
     */
    private function openCancelRequestRefusal(MarketplaceChannelOrder $order): ?string
    {
        if (! $this->buyerCancelEvaluator->cancelInProgressNonTerminal($order)) {
            return null;
        }

        try {
            if ($this->buyerCancelReconcile->syncOrderFromMarketplace($order, logContext: 'awb_scan')) {
                return self::REASON_CANCELLED;
            }
            $order->refresh();
        } catch (Throwable $e) {
            Log::warning('AWB scan: buyer cancel request could not be re-checked', [
                'order_ref' => (string) $order->order_ref,
                'message' => $e->getMessage(),
            ]);

            return self::REASON_CANCEL_REQUESTED;
        }

        return $this->buyerCancelEvaluator->cancelInProgressNonTerminal($order)
            ? self::REASON_CANCEL_REQUESTED
            : null;
    }

    /**
     * @return array{status: 'created'|'updated'|'skipped', reason?: string}
     */
    private function scanSingleOrder(User $user, MarketplaceChannelOrder $order, string $rawBarcode): array
    {
        $channel = strtolower((string) $order->channel);
        if (app(MarketplaceWebhookStatusPresenter::class)->isTerminalCancelledStatus(
            $channel,
            MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status),
        )) {
            return [
                'status' => 'skipped',
                'reason' => self::REASON_CANCELLED,
            ];
        }

        // An open buyer cancel request: the parcel stays until the request is answered.
        $cancelRefusal = $this->openCancelRequestRefusal($order);
        if ($cancelRefusal !== null) {
            return [
                'status' => 'skipped',
                'reason' => $cancelRefusal,
            ];
        }

        $requiresAwbPrint = $channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE;

        if ($requiresAwbPrint && ! $this->opsBucket->awbMintaDoneForOrder($order)) {
            return [
                'status' => 'skipped',
                'reason' => 'Minta AWB dulu di Current orders.',
            ];
        }

        $alreadyScanned = $order->awb_scanned_at !== null;
        $now = now();
        $userId = (int) $user->id;

        if ($alreadyScanned) {
            if (Schema::hasColumn('marketplace_channel_orders', 'tracking_number')
                && ! filled($order->tracking_number ?? null)
                && $this->barcodeLooksLikeTracking($rawBarcode, $order)) {
                $order->tracking_number = mb_substr(trim($rawBarcode), 0, 128);
                $order->save();
                $this->flagsRefresher->refreshOrder($order);

                return ['status' => 'updated'];
            }

            return [
                'status' => 'skipped',
                'reason' => 'Pesanan sudah discan.',
            ];
        }

        $order->awb_scanned_at = $now;
        if (Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_by')) {
            $order->awb_scanned_by = $userId;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'tracking_number')
            && ! filled($order->tracking_number ?? null)
            && $this->barcodeLooksLikeTracking($rawBarcode, $order)) {
            $order->tracking_number = mb_substr(trim($rawBarcode), 0, 128);
        }

        $order->save();
        $this->flagsRefresher->refreshOrder($order->fresh() ?? $order);

        return ['status' => 'created'];
    }

    private function findOrderForBarcode(int $warehouseId, string $barcode): ?MarketplaceChannelOrder
    {
        $barcode = $this->sanitizeBarcode($barcode);
        $candidates = $this->barcodeOrderRefCandidates($barcode);

        $query = MarketplaceChannelOrder::query()
            ->where('aria_warehouse_id', $warehouseId)
            ->whereIn('channel', [
                MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            ]);

        $order = $query->where(function ($outer) use ($candidates): void {
            foreach ($candidates as $candidate) {
                $outer->orWhere('order_ref', $candidate);
            }
        })->orderByDesc('last_event_at')->first();

        if ($order === null) {
            $order = $this->findLocalOrderByTrackingCompare($warehouseId, $barcode);
        }

        if ($order !== null) {
            return $order;
        }

        if ($this->shouldAttemptTrackingApiFallback($barcode)) {
            $order = $this->shopeeScanLookup->tryResolveOrderByTrackingBarcode($warehouseId, $barcode);
            if ($order !== null) {
                return $order;
            }

            return $this->tikTokScanLookup->tryResolveOrderByTrackingBarcode($warehouseId, $barcode);
        }

        return null;
    }

    private function findLocalOrderByTrackingCompare(int $warehouseId, string $barcode): ?MarketplaceChannelOrder
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'tracking_number')
            || OmnichannelTrackingCompare::normalize($barcode) === '') {
            return null;
        }

        $trackingUpper = strtoupper(trim($barcode));
        if ($trackingUpper !== '') {
            $exact = MarketplaceChannelOrder::query()
                ->where('aria_warehouse_id', $warehouseId)
                ->whereIn('channel', [
                    MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                    MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
                ])
                ->whereNotNull('tracking_number')
                ->whereRaw('UPPER(TRIM(tracking_number)) = ?', [$trackingUpper])
                ->orderByDesc('last_event_at')
                ->first();

            if ($exact !== null && OmnichannelTrackingCompare::matches($barcode, (string) $exact->tracking_number)) {
                return $exact;
            }
        }

        $orders = MarketplaceChannelOrder::query()
            ->where('aria_warehouse_id', $warehouseId)
            ->whereIn('channel', [
                MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            ])
            ->whereNotNull('tracking_number')
            ->where('tracking_number', '!=', '')
            ->orderByDesc('last_event_at')
            ->limit(80)
            ->get();

        foreach ($orders as $candidate) {
            if (OmnichannelTrackingCompare::matches($barcode, (string) $candidate->tracking_number)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function barcodeOrderRefCandidates(string $barcode): array
    {
        $barcode = $this->sanitizeBarcode($barcode);
        $normalized = $this->normalizeBarcodeToOrderRef($barcode);
        $candidates = array_values(array_unique(array_filter([
            $barcode,
            $normalized,
        ], static fn (string $v) => trim($v) !== '')));

        foreach ([$barcode, $normalized] as $value) {
            $value = trim($value);
            if ($value === '' || preg_match('/^\d+$/', $value) !== 1) {
                continue;
            }
            $stripped = ltrim($value, '0');
            if ($stripped !== '' && $stripped !== $value) {
                $candidates[] = $stripped;
            }
        }

        return array_values(array_unique($candidates));
    }

    private function shouldAttemptTrackingApiFallback(string $barcode): bool
    {
        $barcode = trim($barcode);
        if ($barcode === '') {
            return false;
        }

        // Invoice-style SP-/TT-/TP- scans are order-ref only (local query already covered them).
        return preg_match('/^(SP|TT|TP)-/i', $barcode) !== 1;
    }

    private function sanitizeBarcode(string $barcode): string
    {
        $barcode = preg_replace('/[\x00-\x1F\x7F]/u', '', $barcode) ?? $barcode;

        return trim($barcode);
    }

    private function normalizeBarcodeToOrderRef(string $barcode): string
    {
        $trimmed = trim($barcode);
        if (preg_match('/^SP-(.+)$/i', $trimmed, $m) === 1) {
            return trim((string) $m[1]);
        }

        if (preg_match('/^TT-(.+)$/i', $trimmed, $m) === 1) {
            return trim((string) $m[1]);
        }

        if (preg_match('/^TP-(.+)$/i', $trimmed, $m) === 1) {
            return trim((string) $m[1]);
        }

        return $trimmed;
    }

    private function barcodeLooksLikeTracking(string $barcode, MarketplaceChannelOrder $order): bool
    {
        $barcode = trim($barcode);
        $orderRef = trim((string) $order->order_ref);

        return $barcode !== '' && strcasecmp($barcode, $orderRef) !== 0;
    }

    private function userMayScanWarehouse(User $user, int $warehouseId): bool
    {
        if ($this->warehouseScope->seesAllWarehousesIncludingUnmapped($user)) {
            return true;
        }

        $allowed = $this->warehouseScope->allowedWarehouseIdsForUser($user);

        return in_array($warehouseId, $allowed, true);
    }
}
