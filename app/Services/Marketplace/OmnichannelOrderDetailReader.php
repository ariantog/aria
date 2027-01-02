<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubelioorder;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceChannelOrderAwbPrint;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWebhookEvent;
use App\Models\TiktokShopSync;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only order detail from stored webhook/shadow rows; optional TikTok API enrich on expand.
 */
class OmnichannelOrderDetailReader
{
    public function __construct(
        protected OmnichannelReceivedTimes $receivedTimes,
        protected MarketplaceTikTokCommercePlatformEnricher $commercePlatformEnricher,
        protected TikTokShopOpenApiService $tikTokOpenApi,
        protected TikTokOrderLineSummary $tikTokLineSummary,
        protected ShopeeSyncInvoicePrefix $shopeeInvoicePrefix,
        protected MarketplaceWebhookShopWarehouseResolver $shopWarehouseResolver,
        protected OmnichannelPostSellEligibility $postSellEligibility,
        protected OmnichannelOnOrderPendingLineService $onOrderPendingLines,
        protected OmnichannelPostSellLineResolver $postSellLineResolver,
        protected OmnichannelMarketplaceOrderTrackingPersist $orderTrackingPersist,
        protected OmnichannelPostSellOrderFlagsRefresher $postSellFlagsRefresher,
        protected MarketplaceChannelOrderWarehouseRelocation $warehouseRelocation,
        protected OmnichannelMarketplaceTrackingExtractor $trackingExtractor,
        protected TikTokOrderReturnNotices $tikTokReturnNotices,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(string $channel, string $orderRef): array
    {
        $channel = strtolower($channel);
        if ($channel === 'tokopedia') {
            $channel = MarketplaceWebhookRecorder::CHANNEL_TIKTOK;
        }
        $orderRef = trim($orderRef);

        $channelOrder = null;
        $commercePlatform = null;
        if (Schema::hasTable('marketplace_channel_orders')) {
            $channelOrder = MarketplaceChannelOrder::query()
                ->where('channel', $channel)
                ->where('order_ref', $orderRef)
                ->first();
            if ($channelOrder !== null) {
                $this->postSellFlagsRefresher->refreshOrder($channelOrder);
            }
            $commercePlatform = filled($channelOrder?->commerce_platform)
                ? strtoupper((string) $channelOrder->commerce_platform)
                : null;
        }

        $webhookPayloads = [];
        $webhookEvents = [];
        if (Schema::hasTable('marketplace_webhook_events')) {
            $webhookRows = MarketplaceWebhookEvent::query()
                ->where('channel', $channel)
                ->where('order_ref', $orderRef)
                ->orderByDesc('received_at')
                ->orderByDesc('id')
                ->limit(20)
                ->get(['id', 'event_type', 'order_status', 'shop_ref', 'signature_ok', 'received_at', 'commerce_platform', 'payload']);

            foreach ($webhookRows as $row) {
                if (is_array($row->payload) && $row->payload !== []) {
                    $webhookPayloads[] = $row->payload;
                }
            }

            $webhookEvents = $webhookRows
                ->map(fn (MarketplaceWebhookEvent $row) => [
                    'id' => $row->id,
                    'event_type' => $row->event_type,
                    'order_status' => $row->order_status,
                    'shop_ref' => $row->shop_ref,
                    'signature_ok' => (bool) $row->signature_ok,
                    'received_at' => $row->received_at?->toIso8601String(),
                    'commerce_platform' => filled($row->commerce_platform)
                        ? strtoupper((string) $row->commerce_platform)
                        : null,
                    // A TikTok return notice carries no order status; its return status is shown in that column.
                    'return_status' => TikTokOrderReturnNotices::noticeFromPayload(
                        is_array($row->payload) ? $row->payload : [],
                    )['status'] ?? null,
                ])
                ->all();
        }

        $lineSummary = [];
        $channelOrderSnippet = null;
        $apiDetailLoaded = false;
        $apiError = null;
        $apiDetail = null;

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $tiktokApi = $this->loadTikTokOrderApiDetail($orderRef, $webhookEvents, $channelOrder);
            $lineSummary = $tiktokApi['line_summary'];
            $channelOrderSnippet = $tiktokApi['channel_order'];
            $apiDetailLoaded = $tiktokApi['api_detail_loaded'];
            $apiError = $tiktokApi['api_error'];
            $apiDetail = $tiktokApi['api_detail'];

            if ($commercePlatform === null && filled($tiktokApi['commerce_platform'] ?? null)) {
                $commercePlatform = $tiktokApi['commerce_platform'];
                $this->commercePlatformEnricher->persistCommercePlatform(
                    MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
                    $orderRef,
                    $commercePlatform,
                    $channelOrder,
                );
            }

            if ($lineSummary === [] && $channelOrder !== null) {
                $lineSummary = $this->postSellLineResolver->persistedLinesForOrder($channelOrder);
            }

            $lineSummary = $this->enrichPostSellLinesWithItemUrls($lineSummary);
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK && $commercePlatform === null) {
            $commercePlatform = $this->commercePlatformEnricher->enrichOrder($orderRef);
        }

        $shadow = null;
        $ingress = null;
        $shadowModel = null;
        if ($channel === MarketplaceOrderShadow::CHANNEL_SHOPEE && Schema::hasTable('marketplace_order_shadows')) {
            $shadowModel = MarketplaceOrderShadow::query()
                ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
                ->where('external_order_sn', $orderRef)
                ->first();

            if ($shadowModel !== null) {
                $shadowLineSummary = $shadowModel->line_summary;
                if (is_array($shadowLineSummary) && is_array($shadowLineSummary['lines'] ?? null)) {
                    $shadowLineSummary['lines'] = $this->enrichPostSellLinesWithItemUrls($shadowLineSummary['lines']);
                }

                $shadow = [
                    'id' => $shadowModel->id,
                    'compare_status' => $shadowModel->compare_status,
                    'line_compare_status' => $shadowModel->line_compare_status,
                    'channel_status' => $shadowModel->channel_status,
                    'compare_note' => $shadowModel->compare_note,
                    'line_summary' => $shadowLineSummary,
                    'jubelio_line_summary' => $shadowModel->jubelio_line_summary,
                    'detail_loaded' => $shadowModel->detailLoaded(),
                ];
                $ingress = $this->receivedTimes->forSingle($shadowModel);
            }
        }

        $jubelioOrder = $this->resolveJubelioOrder($channel, $orderRef, $shadowModel);

        $warehouse = $this->attachAriaWarehouseUrl(
            $this->resolveWarehouseForDetail($channel, $channelOrder, $webhookEvents, $shadowModel),
            $channel,
            $channelOrder,
            $webhookEvents,
            $shadowModel,
        );
        $warehouseRelocation = $this->warehouseRelocation->displayForOrder($channelOrder);
        $trackingDisplay = $this->resolveTrackingForDetail(
            $channel,
            $channelOrder,
            $webhookPayloads,
            $channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK ? $apiDetail : null,
            $shadowModel,
        );

        $payload = [
            'channel' => $channel,
            'order_ref' => $orderRef,
            'commerce_platform' => $commercePlatform,
            'warehouse' => $warehouse,
            'warehouse_relocation' => $warehouseRelocation,
            'webhook_events' => $webhookEvents,
            'shadow' => $shadow,
            'ingress' => $ingress,
            'jubelio' => $jubelioOrder !== null ? [
                'id' => $jubelioOrder->id,
                'invoice' => $jubelioOrder->invoice,
                'order_status' => $jubelioOrder->order_status,
                'status' => $jubelioOrder->status,
                'show_url' => Gate::check(\App\Models\Jubelio::getPermissions()['view'])
                    ? route('jubelio.show', $jubelioOrder->id)
                    : null,
            ] : null,
            'links' => $this->resolveLinks($channel, $orderRef, $jubelioOrder),
            'awb_print' => $this->resolveAwbPrintForDetail($channelOrder),
            'awb_print_history' => $this->resolveAwbPrintHistoryForDetail($channel, $orderRef),
            'sell_post' => $this->resolveSellPostForDetail($channelOrder),
            'on_order_pending_open_count' => $this->onOrderPendingLines->countOpenForOrder($channel, $orderRef),
            'tracking_numbers' => $trackingDisplay['tracking_numbers'],
            'tracking_number' => $trackingDisplay['tracking_number'],
        ];

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $payload['marketplace_return'] = $this->resolveMarketplaceReturnForDetail($channelOrder);
            $payload['line_summary'] = $lineSummary;
            $payload['channel_order'] = $channelOrderSnippet;
            $payload['api_detail_loaded'] = $apiDetailLoaded;
            $payload['api_error'] = $apiError;
            $payload['api_detail'] = $apiDetail;
        }

        return $payload;
    }

    /**
     * @param  list<array<string, mixed>>  $webhookEvents
     * @return array{aria_name: ?string, platform_label: ?string, unmapped: bool}
     */
    protected function resolveWarehouseForDetail(
        string $channel,
        ?MarketplaceChannelOrder $channelOrder,
        array $webhookEvents,
        ?MarketplaceOrderShadow $shadow,
    ): array {
        $shopRef = $channelOrder?->shop_ref;
        $commercePlatform = $channelOrder?->commerce_platform;
        $payload = null;

        if ($channelOrder !== null) {
            $channelOrder->loadMissing('lastWebhookEvent');
            $payload = $this->shopWarehouseResolver->payloadForListRow($channelOrder);
        }

        if ($payload === null && $shadow !== null && is_array($shadow->channel_payload)) {
            $orderRow = $shadow->channel_payload['response']['order_list'][0] ?? null;
            if (is_array($orderRow)) {
                $payload = ['item_list' => $orderRow['item_list'] ?? []];
                if (isset($orderRow['package_list'])) {
                    $payload['package_list'] = $orderRow['package_list'];
                }
            }
            if ($shopRef === null && $shadow->shop_id !== null && (int) $shadow->shop_id > 0) {
                $shopRef = (string) $shadow->shop_id;
            }
        }

        if ($shopRef === null) {
            foreach ($webhookEvents as $event) {
                if (filled($event['shop_ref'] ?? null)) {
                    $shopRef = (string) $event['shop_ref'];
                    break;
                }
            }
        }

        $row = (object) [
            'channel' => $channel,
            'shop_ref' => $shopRef,
            'commerce_platform' => $commercePlatform,
            'payload' => $payload,
            'platform_warehouse_id' => $channelOrder?->platform_warehouse_id,
        ];

        if ($channelOrder !== null) {
            return $this->shopWarehouseResolver->warehouseDisplayForRow(
                $channelOrder,
                $this->shopWarehouseResolver->shopRefToWarehouseMap(),
                $this->shopWarehouseResolver->warehouseOptions(),
            );
        }

        return $this->shopWarehouseResolver->warehouseDisplayForRow(
            $row,
            $this->shopWarehouseResolver->shopRefToWarehouseMap(),
            $this->shopWarehouseResolver->warehouseOptions(),
        );
    }

    /**
     * @param  array{aria_name: ?string, platform_label: ?string, unmapped: bool}  $warehouse
     * @param  list<array<string, mixed>>  $webhookEvents
     * @return array{aria_name: ?string, platform_label: ?string, unmapped: bool, aria_warehouse_id?: int, aria_warehouse_url?: string}
     */
    protected function attachAriaWarehouseUrl(
        array $warehouse,
        string $channel,
        ?MarketplaceChannelOrder $channelOrder,
        array $webhookEvents,
        ?MarketplaceOrderShadow $shadow,
    ): array {
        if ($channelOrder !== null) {
            $warehouseId = $this->shopWarehouseResolver->resolveAriaWarehouseIdForListRow(
                $channelOrder,
                $this->shopWarehouseResolver->shopRefToWarehouseMap(),
            );
        } else {
            $shopRef = null;
            if ($shadow !== null && $shadow->shop_id !== null && (int) $shadow->shop_id > 0) {
                $shopRef = (string) $shadow->shop_id;
            }
            if ($shopRef === null) {
                foreach ($webhookEvents as $event) {
                    if (filled($event['shop_ref'] ?? null)) {
                        $shopRef = (string) $event['shop_ref'];
                        break;
                    }
                }
            }
            $row = (object) [
                'channel' => $channel,
                'shop_ref' => $shopRef,
            ];
            $warehouseId = $this->shopWarehouseResolver->resolveAriaWarehouseIdForListRow(
                $row,
                $this->shopWarehouseResolver->shopRefToWarehouseMap(),
            );
        }

        if ($warehouseId <= 0) {
            return $warehouse;
        }

        $addrbook = Addrbook::query()->find($warehouseId);
        if ($addrbook === null) {
            return $warehouse;
        }

        return array_merge($warehouse, [
            'aria_warehouse_id' => $warehouseId,
            'aria_warehouse_url' => $addrbook->transactionsUrl(),
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    protected function enrichPostSellLinesWithItemUrls(array $lines): array
    {
        if ($lines === []) {
            return [];
        }

        $itemIds = [];
        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }
            $itemId = (int) ($line['item_id'] ?? 0);
            if ($itemId > 0) {
                $itemIds[] = $itemId;
            }
        }

        $itemsById = $itemIds === []
            ? collect()
            : Item::query()->whereIn('id', array_values(array_unique($itemIds)))->get()->keyBy('id');

        $enriched = [];
        foreach ($lines as $line) {
            if (! is_array($line)) {
                $enriched[] = $line;

                continue;
            }

            $item = null;
            $itemId = (int) ($line['item_id'] ?? 0);
            if ($itemId > 0) {
                $item = $itemsById->get($itemId);
            }
            if ($item === null) {
                $sku = trim((string) ($line['sku'] ?? ''));
                if ($sku !== '') {
                    $item = Item::findBySkuOrName($sku);
                }
            }
            if ($item !== null) {
                $line['item_id'] = $item->id;
                $line['item_url'] = $item->showUrl();
            }

            $enriched[] = $line;
        }

        return $enriched;
    }

    /**
     * @param  list<array<string, mixed>>  $webhookEvents
     * @return array{
     *     line_summary: list<array{sku: string, qty: float}>,
     *     channel_order: array<string, mixed>|null,
     *     api_detail_loaded: bool,
     *     api_error: string|null,
     *     api_detail: array<string, mixed>|null,
     *     commerce_platform: string|null,
     * }
     */
    protected function loadTikTokOrderApiDetail(
        string $orderRef,
        array $webhookEvents,
        ?MarketplaceChannelOrder $channelOrder,
    ): array {
        $empty = [
            'line_summary' => [],
            'channel_order' => null,
            'api_detail_loaded' => false,
            'api_error' => null,
            'api_detail' => null,
            'commerce_platform' => null,
        ];

        $shopRef = $this->resolveShopRefForTikTok($webhookEvents, $channelOrder);
        $ariaWarehouseId = (int) ($channelOrder?->aria_warehouse_id ?? 0);
        $ariaWarehouseId = $ariaWarehouseId > 0 ? $ariaWarehouseId : null;
        $shopCipher = $this->tikTokOpenApi->resolveShopCipherForOrderDetail(
            $this->resolveTikTokShopCipher($shopRef),
            $shopRef,
            $ariaWarehouseId,
        );

        if (! $this->tikTokOpenApi->isMock() && ! $this->tikTokOpenApi->liveCredentialsReady($shopCipher, $shopRef)) {
            return array_merge($empty, [
                'api_error' => 'Kredensial TikTok Shop tidak lengkap (access_token / shop_cipher).',
            ]);
        }

        $apiResponse = $this->tikTokOpenApi->getOrderDetail($orderRef, $shopCipher, $shopRef, $ariaWarehouseId);
        if ($apiResponse === null) {
            return array_merge($empty, [
                'api_error' => 'Get Order Detail gagal atau tidak ada respons.',
            ]);
        }

        $platform = $this->tikTokOpenApi->extractCommercePlatform($apiResponse);
        $lines = $this->tikTokLineSummary->fromOrderDetailResponse($apiResponse);
        if ($lines === [] && $channelOrder !== null) {
            $lines = $this->postSellLineResolver->persistedLinesForOrder($channelOrder);
        }
        $snippet = $this->tikTokOpenApi->buildDisplaySnippet($apiResponse);
        if ($snippet === [] && $channelOrder !== null) {
            $snippet = array_filter([
                'status' => $channelOrder->order_status,
                'commerce_platform' => filled($channelOrder->commerce_platform)
                    ? strtoupper((string) $channelOrder->commerce_platform)
                    : null,
            ], fn ($v) => filled($v));
        }

        if ($channelOrder !== null) {
            $tracking = $this->orderTrackingPersist->trackingFromTikTokOrderDetail($apiResponse, $orderRef);
            if ($tracking !== '') {
                $this->orderTrackingPersist->applyTrackingIfAllowed($channelOrder, $tracking);
                $channelOrder->refresh();
            }
        }

        return [
            'line_summary' => $lines,
            'channel_order' => $snippet !== [] ? $snippet : null,
            'api_detail_loaded' => true,
            'api_error' => null,
            'api_detail' => $this->tikTokOpenApi->redactDetailForDisplay($apiResponse),
            'commerce_platform' => filled($platform) ? strtoupper((string) $platform) : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $webhookEvents
     */
    protected function resolveShopRefForTikTok(array $webhookEvents, ?MarketplaceChannelOrder $channelOrder): ?string
    {
        foreach ($webhookEvents as $event) {
            if (filled($event['shop_ref'] ?? null)) {
                return (string) $event['shop_ref'];
            }
        }

        if (filled($channelOrder?->shop_ref)) {
            return (string) $channelOrder->shop_ref;
        }

        return null;
    }

    protected function resolveTikTokShopCipher(?string $shopRef): ?string
    {
        if (filled($shopRef) && Schema::hasTable('tiktok_shop_syncs')) {
            $cipher = TiktokShopSync::query()
                ->where('shop_ref', $shopRef)
                ->value('shop_cipher');
            if (filled($cipher)) {
                return trim((string) $cipher);
            }
        }

        $fallback = trim((string) config('tiktok_shop.shop_cipher', ''));

        return $fallback !== '' ? $fallback : null;
    }

    /**
     * @return array<string, string|null>
     */
    private function resolveLinks(string $channel, string $orderRef, ?Jubelioorder $jubelioOrder): array
    {
        $links = [
            'detail_url' => null,
            'jubelio' => null,
        ];

        if ($channel === MarketplaceOrderShadow::CHANNEL_SHOPEE) {
            $links['detail_url'] = route('omnichannel.shopee.show', $orderRef);
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $links['detail_url'] = route('omnichannel.tiktok.show', ['orderRef' => $orderRef]);
        }

        if ($jubelioOrder !== null && Gate::check(\App\Models\Jubelio::getPermissions()['view'])) {
            $links['jubelio'] = route('jubelio.show', $jubelioOrder->id);
        }

        return $links;
    }

    private function resolveJubelioOrder(
        string $channel,
        string $orderRef,
        ?MarketplaceOrderShadow $shadow,
    ): ?Jubelioorder {
        if ($shadow?->jubelio_order_id) {
            $hit = Jubelioorder::query()->find($shadow->jubelio_order_id);
            if ($hit !== null) {
                return $hit;
            }
        }

        if (filled($shadow?->jubelio_invoice)) {
            $hit = Jubelioorder::query()
                ->where('type', 'SELL')
                ->where('invoice', $shadow->jubelio_invoice)
                ->first();
            if ($hit !== null) {
                return $hit;
            }
        }

        $query = Jubelioorder::query()->where('type', 'SELL');
        $query->where(function ($q) use ($channel, $orderRef, $shadow): void {
            if ($channel === 'shopee') {
                $shopId = $shadow?->shop_id !== null ? (int) $shadow->shop_id : null;
                $prefix = $this->shopeeInvoicePrefix->prefixForShopId($shopId > 0 ? $shopId : null);
                $base = $prefix.'-'.$orderRef;
                $q->where('invoice', $base)
                    ->orWhere('invoice', 'like', $prefix.'-'.$orderRef.'-%');
                if ($shopId === null || $shopId <= 0) {
                    foreach ($this->shopeeInvoicePrefix->allKnownPrefixes() as $altPrefix) {
                        if ($altPrefix === $prefix) {
                            continue;
                        }
                        $altBase = $altPrefix.'-'.$orderRef;
                        $q->orWhere('invoice', $altBase)
                            ->orWhere('invoice', 'like', $altPrefix.'-'.$orderRef.'-%');
                    }
                }
            } elseif ($channel === 'tiktok') {
                $q->where('invoice', $orderRef)
                    ->orWhere('invoice', 'like', 'TT-'.$orderRef.'%')
                    ->orWhere('invoice', 'like', '%'.$orderRef.'%');
            } else {
                $q->where('invoice', $orderRef);
            }
        });

        return $query->orderByDesc('id')->first();
    }

    /**
     * @return array{user_id: int, username: ?string, printed_at: ?string}|null
     */
    protected function resolveAwbPrintForDetail(?MarketplaceChannelOrder $channelOrder): ?array
    {
        if ($channelOrder === null
            || ! Schema::hasTable('marketplace_channel_orders')
            || ! Schema::hasColumn('marketplace_channel_orders', 'awb_printed_by')) {
            return null;
        }

        $userId = (int) ($channelOrder->awb_printed_by ?? 0);
        if ($userId <= 0) {
            return null;
        }

        $username = null;
        if ($channelOrder->relationLoaded('awbPrintedBy')) {
            $username = $channelOrder->awbPrintedBy?->username;
        } else {
            $username = User::query()->whereKey($userId)->value('username');
        }

        return [
            'user_id' => $userId,
            'username' => $username !== null ? (string) $username : null,
            'printed_at' => $channelOrder->awb_printed_at?->toIso8601String(),
        ];
    }

    /**
     * The return TikTok reported for this order after delivery, with where it stands on the Returns page.
     *
     * @return array<string, mixed>|null
     */
    protected function resolveMarketplaceReturnForDetail(?MarketplaceChannelOrder $channelOrder): ?array
    {
        if ($channelOrder === null) {
            return null;
        }

        $return = $this->tikTokReturnNotices->displayForOrder($channelOrder);
        if ($return === null) {
            return null;
        }

        $aria = match (true) {
            (int) ($channelOrder->posted_return_transaction_id ?? 0) > 0 => 'RETURN sudah diposting',
            $channelOrder->return_dismissed_at !== null => 'Di-skip di halaman Returns',
            $channelOrder->return_verified_at !== null => 'Sudah diverifikasi',
            $return['brings_goods_back'] => 'Menunggu verifikasi barang diterima',
            default => 'Tidak ada barang yang kembali',
        };

        return [
            'return_ref' => $return['return_ref'],
            'status' => $return['status'],
            'status_label' => $return['status_label'],
            'type_label' => $return['type_label'],
            'updated_at' => $return['updated_at']?->format('Y-m-d H:i'),
            'brings_goods_back' => $return['brings_goods_back'],
            'aria_label' => $aria,
            'returns_url' => route('omnichannel.returns.index', ['order_ref' => (string) $channelOrder->order_ref]),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function resolveSellPostForDetail(?MarketplaceChannelOrder $channelOrder): ?array
    {
        if ($channelOrder === null) {
            return null;
        }

        $invoice = $this->postSellEligibility->resolveInvoice($channelOrder);
        $postedTransactionId = (int) ($channelOrder->posted_transaction_id ?? 0);

        $transaction = null;
        if ($postedTransactionId > 0) {
            $transaction = Transaction::query()->find($postedTransactionId);
        }
        if ($transaction === null && $invoice !== '') {
            $transaction = Transaction::query()
                ->where('type', Transaction::TYPE_SELL)
                ->where('invoice', $invoice)
                ->orderByDesc('id')
                ->first();
        }

        $submitType = $transaction !== null ? (int) $transaction->submit_type : null;

        return [
            'invoice' => $invoice,
            'posted_transaction_id' => $postedTransactionId > 0 ? $postedTransactionId : ($transaction?->id),
            'posted_at' => $channelOrder->posted_at?->toIso8601String(),
            'submit_type' => $submitType,
            'submit_type_label' => $submitType !== null ? Transaction::submitTypeLabel($submitType) : null,
            'transaction_url' => $transaction !== null
                ? route('transactions.show', $transaction->id)
                : null,
        ];
    }

    /**
     * @return list<array{user_id: int, username: ?string, printed_at: string, is_reprint: bool}>
     */
    protected function resolveAwbPrintHistoryForDetail(string $channel, string $orderRef): array
    {
        if (! Schema::hasTable('marketplace_channel_order_awb_prints')) {
            return [];
        }

        $rows = MarketplaceChannelOrderAwbPrint::query()
            ->with('user:id,username')
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->orderByDesc('printed_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        $history = [];
        foreach ($rows as $row) {
            $history[] = [
                'user_id' => (int) $row->user_id,
                'username' => $row->user?->username,
                'printed_at' => $row->printed_at?->toIso8601String() ?? '',
                'is_reprint' => (bool) $row->is_reprint,
            ];
        }

        return $history;
    }

    /**
     * @param  list<array<string, mixed>>  $webhookPayloads
     * @return array{tracking_numbers: list<string>, tracking_number: ?string}
     */
    protected function resolveTrackingForDetail(
        string $channel,
        ?MarketplaceChannelOrder $channelOrder,
        array $webhookPayloads,
        ?array $apiDetail,
        ?MarketplaceOrderShadow $shadowModel,
    ): array {
        $payloads = $webhookPayloads;

        if ($shadowModel !== null && is_array($shadowModel->channel_payload) && $shadowModel->channel_payload !== []) {
            $payloads[] = $shadowModel->channel_payload;
        }

        if ($apiDetail !== null && $apiDetail !== []) {
            $payloads[] = $apiDetail;
        }

        $numbers = $this->trackingExtractor->collect(
            $channel,
            filled($channelOrder?->tracking_number ?? null) ? (string) $channelOrder->tracking_number : null,
            $payloads,
        );

        if ($channelOrder !== null
            && Schema::hasColumn('marketplace_channel_orders', 'tracking_number')
            && ! filled($channelOrder->tracking_number ?? null)
            && $numbers !== []) {
            $this->orderTrackingPersist->applyTrackingIfAllowed($channelOrder, $numbers[0]);
            $channelOrder->refresh();
            if (filled($channelOrder->tracking_number)) {
                $numbers = $this->trackingExtractor->collect(
                    $channel,
                    (string) $channelOrder->tracking_number,
                    $payloads,
                );
            }
        }

        return [
            'tracking_numbers' => $numbers,
            'tracking_number' => $numbers[0] ?? null,
        ];
    }
}
