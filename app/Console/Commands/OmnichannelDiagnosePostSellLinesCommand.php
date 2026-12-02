<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceWebhookEvent;
use App\Models\MarketplaceWarehouseSync;
use App\Models\TiktokShopSync;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelPostSellLineResolver;
use App\Services\Marketplace\TikTokOrderLineSummary;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class OmnichannelDiagnosePostSellLinesCommand extends Command
{
    protected $signature = 'omnichannel:diagnose-post-sell-lines
                            {--order-ref= : marketplace_channel_orders.order_ref (required)}
                            {--channel=tiktok : Channel filter when locating the row}';

    protected $description = 'Diagnose post-sell line sources for one channel order (TikTok get_order_detail + resolver).';

    public function handle(
        OmnichannelPostSellLineResolver $lineResolver,
        TikTokShopOpenApiService $tikTokOpenApi,
        TikTokOrderLineSummary $tikTokLineSummary,
    ): int {
        $orderRef = trim((string) $this->option('order-ref'));
        if ($orderRef === '') {
            $this->error('--order-ref wajib.');

            return self::FAILURE;
        }

        if (! Schema::hasTable('marketplace_channel_orders')) {
            $this->error('marketplace_channel_orders missing.');

            return self::FAILURE;
        }

        $channel = strtolower(trim((string) $this->option('channel')));
        $order = MarketplaceChannelOrder::query()
            ->where('order_ref', $orderRef)
            ->when($channel !== '', fn ($q) => $q->where('channel', $channel))
            ->first();

        if ($order === null) {
            $this->error("Order tidak ditemukan: {$orderRef} (channel={$channel}).");

            return self::FAILURE;
        }

        $shopRef = filled($order->shop_ref) ? (string) $order->shop_ref : null;
        $cipherFromSync = null;
        if ($shopRef !== null && Schema::hasTable('tiktok_shop_syncs')) {
            $cipherFromSync = TiktokShopSync::query()->where('shop_ref', $shopRef)->value('shop_cipher');
        }

        $marketplaceSyncRowCount = 0;
        $marketplaceSyncCipher = '—';
        if ($shopRef !== null && Schema::hasTable('marketplace_warehouse_syncs')) {
            $marketplaceRows = MarketplaceWarehouseSync::query()
                ->where('channel', MarketplaceWarehouseSync::CHANNEL_TIKTOK)
                ->where('shop_ref', $shopRef)
                ->get();
            $marketplaceSyncRowCount = $marketplaceRows->count();
            $withCipher = $marketplaceRows->filter(fn ($row) => filled(trim((string) ($row->shop_cipher ?? ''))));
            if ($withCipher->isNotEmpty()) {
                $ariaWarehouseId = (int) ($order->aria_warehouse_id ?? 0);
                $pick = $ariaWarehouseId > 0
                    ? $withCipher->first(fn ($row) => (int) $row->warehouse_id === $ariaWarehouseId)
                    : null;
                $pick ??= $withCipher->first(fn ($row) => (int) $row->warehouse_id > 0)
                    ?? $withCipher->first();
                $marketplaceSyncCipher = (string) ($pick->shop_cipher ?? '—');
            }
        }

        $unitLineConfig = $tikTokLineSummary->tiktokUnitLineQtyDefaultEnabled();

        $this->table(['Field', 'Value'], [
            ['channel', (string) $order->channel],
            ['order_ref', $orderRef],
            ['shop_ref', $shopRef ?? '—'],
            ['aria_warehouse_id', (string) ($order->aria_warehouse_id ?? '—')],
            ['commerce_platform', filled($order->commerce_platform) ? (string) $order->commerce_platform : '—'],
            ['marketplace_warehouse_syncs rows', (string) $marketplaceSyncRowCount],
            ['marketplace_warehouse_syncs.shop_cipher', $marketplaceSyncCipher],
            ['tiktok_shop_syncs.shop_cipher', filled($cipherFromSync) ? (string) $cipherFromSync : '—'],
            ['config shop_cipher', (string) config('tiktok_shop.shop_cipher', '') ?: '—'],
            ['tiktok_unit_line_qty_default', $unitLineConfig ? 'true' : 'false'],
        ]);

        $webhookEvents = 0;
        $webhookWithLines = 0;
        if (Schema::hasTable('marketplace_webhook_events')) {
            $events = MarketplaceWebhookEvent::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                ->where('order_ref', $orderRef)
                ->orderByDesc('received_at')
                ->limit(25)
                ->get();
            $webhookEvents = $events->count();
            foreach ($events as $event) {
                if (! is_array($event->payload)) {
                    continue;
                }
                $fromWebhook = $tikTokLineSummary->fromWebhookPayload($event->payload);
                $fromDetail = $tikTokLineSummary->fromOrderDetailResponse($event->payload);
                if ($fromWebhook !== [] || $fromDetail !== []) {
                    $webhookWithLines++;
                }
            }
        }

        $reservationRows = 0;
        if (Schema::hasTable('marketplace_on_order_reservations')) {
            $reservationRows = MarketplaceOnOrderReservation::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                ->where('order_ref', $orderRef)
                ->count();
        }

        $persistedCount = count($lineResolver->persistedLinesForOrder($order));
        $fullCount = count($lineResolver->linesForOrder($order));

        $this->line("Resolver — persisted (no live API): {$persistedCount} baris, linesForOrder (full): {$fullCount} baris");
        $this->line("Webhook events (last 25): {$webhookEvents}, dengan baris parseable: {$webhookWithLines}");
        $this->line("on_order reservations: {$reservationRows} row(s)");

        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            return self::SUCCESS;
        }

        $ariaWarehouseId = (int) ($order->aria_warehouse_id ?? 0);
        $ariaWarehouseId = $ariaWarehouseId > 0 ? $ariaWarehouseId : null;

        $resolvedCipher = $tikTokOpenApi->resolveShopCipherForOrderDetail(
            null,
            $shopRef,
            $ariaWarehouseId,
        );

        $detail = $tikTokOpenApi->getOrderDetail($orderRef, null, $shopRef, $ariaWarehouseId);
        if ($detail === null) {
            $this->warn('getOrderDetail mengembalikan null (OAuth / credentials / API error).');

            return self::SUCCESS;
        }

        $firstOrder = $tikTokOpenApi->extractFirstOrder($detail);
        $rawRows = $tikTokLineSummary->collectRawLineRowsFromDetailResponse($detail);
        $parsed = $tikTokLineSummary->fromOrderDetailResponse($detail);
        $parsedUnitSimulated = $tikTokLineSummary->fromOrderDetailResponse($detail, true);
        $parsedStrict = $tikTokLineSummary->fromOrderDetailResponse($detail, false);

        $orderKeys = is_array($firstOrder) ? implode(', ', array_keys($firstOrder)) : '—';
        $this->line('extractFirstOrder: '.(is_array($firstOrder) ? 'ada' : 'null'));
        $this->line('Order keys: '.$orderKeys);
        $this->line(sprintf(
            'Raw line row count: %d, parsed (config): %d, parsed (strict): %d, parsed (unit-line simulated): %d',
            count($rawRows),
            count($parsed),
            count($parsedStrict),
            count($parsedUnitSimulated),
        ));

        if ($rawRows !== []) {
            $preview = [];
            foreach (array_slice($rawRows, 0, 10) as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $preview[] = [
                    (string) ($row['seller_sku'] ?? $row['sku'] ?? ''),
                    (string) ($row['product_id'] ?? ''),
                    (string) ($row['sku_id'] ?? ''),
                    (string) ($row['quantity'] ?? $row['qty'] ?? $row['sku_count'] ?? '—'),
                    $tikTokLineSummary->previewResolvedQtyForRawRow($row),
                    $tikTokLineSummary->previewResolvedQtyForRawRow($row, true),
                ];
            }
            $this->table(
                ['seller_sku/sku', 'product_id', 'sku_id', 'qty (raw)', 'qty resolved (config)', 'qty (unit sim)'],
                $preview,
            );
        }

        if ($parsed !== []) {
            $parsedPreview = [];
            foreach (array_slice($parsed, 0, 10) as $row) {
                $parsedPreview[] = [
                    (string) ($row['sku'] ?? ''),
                    (string) ($row['tiktok_shop_product_id'] ?? ''),
                    (string) ($row['tiktok_shop_sku_id'] ?? ''),
                    (string) ($row['qty'] ?? ''),
                ];
            }
            $this->table(['parsed sku', 'product_id', 'sku_id', 'qty'], $parsedPreview);
        }

        return self::SUCCESS;
    }
}