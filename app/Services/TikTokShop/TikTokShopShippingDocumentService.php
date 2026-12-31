<?php

namespace App\Services\TikTokShop;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceAwbPickListLineResolver;
use App\Services\Marketplace\MarketplaceAwbPickListPdfAppender;
use App\Services\Marketplace\MarketplaceShippingAgentResolver;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelMarketplaceOrderTrackingPersist;
use App\Services\Marketplace\TikTokAwbLabelContextResolver;
use App\Services\Marketplace\TikTokAwbPdfInspector;
use App\Services\Marketplace\TikTokIntegratedAwbPdfBuilder;
use App\Services\Shopee\ShopeeAwbPdfPortraitNormalizer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;

/**
 * Bulk AWB via TikTok Shop Fulfillment API (Ship Package + Get Package Shipping Document).
 *
 * Tokopedia orders on TikTok commerce_platform use the same flow and shop_cipher.
 *
 * The label is always TikTok's own PDF: only the courier's document carries the barcode and sort code.
 * Aria never replaces it. It may append a DAFTAR BARANG page when the label does not list the items, and
 * it draws its own page ({@see TikTokIntegratedAwbPdfBuilder}) only for instant / same-day couriers,
 * which never publish a printable label. See doc/omnichannel.md ("TikTok label is never replaced").
 */
class TikTokShopShippingDocumentService
{
    public const MAX_ORDERS_PER_BATCH = 50;

    public const POLL_MAX_SECONDS = 90;

    /**
     * Courier wording that means "handed to a driver with a booking code, no printable label"
     * (GoSend Instant, GrabExpress Instant, any instant / same-day service).
     *
     * @var list<string>
     */
    private const INSTANT_COURIER_TOKENS = ['instan', 'same day', 'same_day', 'sameday', 'gosend', 'gojek', 'grabexpress', 'grab express'];

    /** @var list<string> GoSend booking codes look like GK-1-901983289. */
    private const INSTANT_BOOKING_CODE_PREFIXES = ['GK-'];

    /** @var list<string> */
    private const COURIER_LABEL_KEYS = [
        'shipping_provider_name', 'shipping_provider', 'delivery_option_name', 'delivery_option', 'delivery_type',
    ];

    public function __construct(
        private TikTokShopOpenApiService $openApi,
        private ShopeeAwbPdfPortraitNormalizer $awbPdfPortraitNormalizer,
        private MarketplaceAwbPickListLineResolver $pickListLineResolver,
        private MarketplaceAwbPickListPdfAppender $pickListPdfAppender,
        private TikTokAwbPdfInspector $awbPdfInspector,
        private TikTokIntegratedAwbPdfBuilder $integratedAwbPdfBuilder,
        private TikTokAwbLabelContextResolver $awbLabelContextResolver,
        private OmnichannelMarketplaceOrderTrackingPersist $orderTrackingPersist,
        private MarketplaceShippingAgentResolver $shippingAgentResolver,
    ) {}

    public function resolveShopCipher(?string $shopRef): ?string
    {
        return $this->openApi->resolveShopCipherForOrderDetail(null, $shopRef);
    }

    /**
     * Ship package(s) per order and verify shipping document URL is available (no PDF download).
     *
     * @param  list<string>  $orderIds
     */
    public function prepareShippingDocumentsForShop(string $shopCipher, array $orderIds, ?float $wallClockDeadline = null): void
    {
        $orderIds = $this->normalizeOrderIdList($orderIds);
        if ($orderIds === []) {
            throw new \InvalidArgumentException('Tidak ada order TikTok yang dipilih.');
        }

        $shopCipher = trim($shopCipher);
        if ($shopCipher === '') {
            throw new \InvalidArgumentException('shop_cipher tidak valid.');
        }

        $this->assertShopAuthorized($shopCipher);

        foreach (array_chunk($orderIds, self::MAX_ORDERS_PER_BATCH) as $chunk) {
            foreach ($chunk as $orderId) {
                $this->assertWallClockBudget($wallClockDeadline);
                $this->ensureShippingDocumentReadyForOrder($shopCipher, $orderId);
            }
        }
    }

    /**
     * @param  list<string>  $orderIds
     * @return list<string> One PDF binary string per order (multiple packages concatenated per order)
     */
    public function downloadPdfBatchesForShop(string $shopCipher, array $orderIds, bool $assumeDocumentsPrepared = false): array
    {
        $orderIds = $this->normalizeOrderIdList($orderIds);
        if ($orderIds === []) {
            throw new \InvalidArgumentException('Tidak ada order TikTok yang dipilih.');
        }

        $shopCipher = trim($shopCipher);
        if ($shopCipher === '') {
            throw new \InvalidArgumentException('shop_cipher tidak valid.');
        }

        $this->assertShopAuthorized($shopCipher);

        $pdfs = [];
        foreach (array_chunk($orderIds, self::MAX_ORDERS_PER_BATCH) as $chunk) {
            foreach ($chunk as $orderId) {
                if (! $assumeDocumentsPrepared) {
                    $this->ensureShippingDocumentReadyForOrder($shopCipher, $orderId);
                }
                $pdfs[] = $this->downloadShippingDocumentPdfForOrder($shopCipher, $orderId, $assumeDocumentsPrepared);
            }
        }

        if ($pdfs === []) {
            throw new \RuntimeException('Gagal mengunduh dokumen pengiriman TikTok — tidak ada PDF.');
        }

        if (count($pdfs) > 1) {
            try {
                $merged = $this->concatenatePdfBinaries($pdfs);
                if (str_starts_with($merged, '%PDF')) {
                    return [$merged];
                }
            } catch (\RuntimeException $e) {
                Log::info('TikTok bulk AWB merge failed — returning separate PDFs', [
                    'pdf_count' => count($pdfs),
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return $pdfs;
    }

    private function ensureShippingDocumentReadyForOrder(string $shopCipher, string $orderId): void
    {
        if ($this->openApi->isMock()) {
            return;
        }

        $orderDetail = $this->fetchOrderDetailResponse($shopCipher, $orderId);
        $this->persistResolvedTrackingForOrderDetail($orderId, $orderDetail);

        $needsShip = $this->orderDetailNeedsShipPackage($orderDetail);

        foreach ($this->extractPackageIdsFromOrder($orderDetail, $orderId) as $packageId) {
            $doc = $this->fetchShippingDocument($shopCipher, $packageId);

            if ($needsShip || $doc === null) {
                $this->shipPackageWithRetry($shopCipher, $packageId, $orderDetail);
            }

            if ($doc === null) {
                $doc = $this->fetchShippingDocument($shopCipher, $packageId);
            }

            if ($doc === null && $this->orderShipsWithoutPrintableLabel($orderId, $orderDetail)) {
                Log::info('TikTok Minta AWB: skip label poll — kurir instant tanpa label, resi sudah ada', [
                    'order_id' => $orderId,
                    'package_id' => $packageId,
                ]);

                return;
            }

            if ($doc === null) {
                $doc = $this->pollShippingDocument($shopCipher, $packageId, orderId: $orderId);
            }

            $this->persistTrackingFromShippingDocumentJson($orderId, $doc['json'] ?? null);
        }
    }

    /**
     * @param  array<string, mixed>  $orderDetail
     */
    private function persistResolvedTrackingForOrderDetail(string $orderId, array $orderDetail): void
    {
        $tracking = $this->orderTrackingPersist->trackingFromTikTokOrderDetail($orderDetail, $orderId);
        if ($tracking === '') {
            return;
        }

        $this->orderTrackingPersist->persistTikTokOrderTracking($orderId, $tracking);
    }

    /**
     * @param  array<string, mixed>|null  $shippingDocJson
     */
    private function persistTrackingFromShippingDocumentJson(string $orderId, ?array $shippingDocJson): void
    {
        $tracking = $this->orderTrackingPersist->trackingFromTikTokPackageShippingDocument($shippingDocJson);
        if ($tracking === '') {
            return;
        }

        $this->orderTrackingPersist->persistTikTokOrderTracking($orderId, $tracking);
    }

    private function downloadShippingDocumentPdfForOrder(string $shopCipher, string $orderId, bool $assumePrepared = false): string
    {
        $orderDetail = $this->openApi->isMock() ? ['code' => 0, 'data' => ['orders' => [['id' => $orderId]]]] : null;
        if (! $this->openApi->isMock()) {
            $orderDetail = $this->fetchOrderDetailResponse($shopCipher, $orderId);
        }

        if ($this->openApi->isMock()) {
            return $this->finalizeTikTokAwbPdf('%PDF-1.4 mock-tiktok-awb-'.$orderId, $orderId, $orderDetail, false);
        }

        $packageIds = $this->extractPackageIdsFromOrder($orderDetail, $orderId);

        $binaries = [];
        $everyLabelHasPackingSlip = true;
        $ariaDrawnPages = 0;
        foreach ($packageIds as $packageId) {
            $doc = $this->fetchShippingDocument($shopCipher, $packageId);
            if ($doc === null) {
                if ($assumePrepared) {
                    if ($this->orderShipsWithoutPrintableLabel($orderId, $orderDetail)) {
                        // Instant / same-day courier: TikTok never publishes a label, so Aria's own page is all there is.
                        $binaries[] = $this->buildIntegratedLabelOnlyPdf($shopCipher, $orderId, $orderDetail);
                        $ariaDrawnPages++;

                        continue;
                    }

                    $doc = $this->pollShippingDocument($shopCipher, $packageId, assumePreparedDownload: true, orderId: $orderId);
                } else {
                    $doc = $this->shipThenPollShippingDocument($shopCipher, $packageId, $orderDetail, $orderId);
                }
            }

            if (! $this->shippingDocumentIncludesPackingSlip($doc['json'] ?? null)) {
                $everyLabelHasPackingSlip = false;
            }
            $binaries[] = $this->downloadBinaryFromUrl((string) ($doc['url'] ?? ''), $orderId, $packageId);
        }

        $body = $binaries[0] ?? '';
        if (count($binaries) > 1) {
            $body = $this->concatenatePdfBinaries($binaries);
        }

        if ($body === '') {
            throw new \RuntimeException("TikTok AWB kosong untuk order {$orderId}.");
        }

        if ($ariaDrawnPages === count($binaries)) {
            return $body;
        }

        $normalized = $this->awbPdfPortraitNormalizer->normalize($body, true);

        return $this->finalizeTikTokAwbPdf(
            $normalized,
            $orderId,
            $orderDetail,
            $everyLabelHasPackingSlip && $ariaDrawnPages === 0,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchOrderDetailResponse(string $shopCipher, string $orderId): array
    {
        $detail = $this->openApi->getOrderDetail($orderId, $shopCipher);
        if ($detail === null) {
            throw new \RuntimeException("TikTok Get Order Detail gagal untuk order {$orderId}.");
        }

        return $detail;
    }

    /**
     * Returns TikTok's own label, with a DAFTAR BARANG page appended when the label does not list the items.
     *
     * The label itself is never rebuilt or replaced: only TikTok's document carries the courier barcode.
     *
     * @param  array<string, mixed>|null  $orderDetail
     * @param  bool  $labelIncludesPackingSlip  TikTok answered with its combined label + packing slip document.
     */
    private function finalizeTikTokAwbPdf(
        string $labelPdf,
        string $orderId,
        ?array $orderDetail,
        bool $labelIncludesPackingSlip,
    ): string {
        $alwaysAppend = $this->appendLegacyPickListPageEnabled();
        if ($labelIncludesPackingSlip && ! $alwaysAppend) {
            return $labelPdf;
        }

        $pickLines = $this->pickListLineResolver->pickLinesForTikTokOrder($orderId, $orderDetail);
        $tableLines = $this->integratedTableLines($pickLines);

        if ($tableLines !== [] && $this->awbPdfInspector->labelListsOrderItems($labelPdf, $tableLines)) {
            return $labelPdf;
        }

        if ($tableLines === [] && ! $alwaysAppend) {
            return $labelPdf;
        }

        $orderRefLabel = $this->pickListLineResolver->displayInvoiceRef($orderId);
        try {
            return $this->pickListPdfAppender->appendPickListPage($labelPdf, $orderRefLabel, $pickLines);
        } catch (\Throwable $e) {
            Log::warning('TikTok AWB pick list append failed — returning label only', [
                'order_id' => $orderId,
                'message' => $e->getMessage(),
            ]);
        }

        return $labelPdf;
    }

    /**
     * @param  list<array<string, mixed>>  $pickLines
     * @return list<array{product_name: string, variant_sku: string, seller_sku: string, qty: float}>
     */
    private function integratedTableLines(array $pickLines): array
    {
        return array_map(static fn (array $row) => [
            'product_name' => (string) ($row['product_name'] ?? $row['name'] ?? ''),
            'variant_sku' => (string) ($row['variant_sku'] ?? ''),
            'seller_sku' => (string) ($row['seller_sku'] ?? $row['sku'] ?? ''),
            'qty' => (float) ($row['qty'] ?? 0),
        ], $pickLines);
    }

    /**
     * @param  array<string, mixed>|null  $shippingDocJson
     */
    private function shippingDocumentIncludesPackingSlip(?array $shippingDocJson): bool
    {
        $type = strtoupper(trim((string) ($shippingDocJson[TikTokShopOpenApiService::SHIPPING_DOCUMENT_TYPE_KEY] ?? '')));

        return $type === TikTokShopOpenApiService::SHIPPING_DOCUMENT_TYPE_LABEL_AND_PACKING_SLIP;
    }

    private function appendLegacyPickListPageEnabled(): bool
    {
        return filter_var(config('tiktok_shop.awb_append_pick_list', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @return list<string>
     */
    private function resolvePackageIdsForOrder(string $shopCipher, string $orderId): array
    {
        return $this->extractPackageIdsFromOrder(
            $this->fetchOrderDetailResponse($shopCipher, $orderId),
            $orderId,
        );
    }

    /**
     * @return list<string>
     */
    private function extractPackageIdsFromOrder(array $response, string $orderId): array
    {
        $order = $this->openApi->extractFirstOrder($response);
        if ($order === null) {
            throw new \RuntimeException("TikTok order {$orderId} tidak ditemukan di respons API.");
        }

        $ids = [];
        $packages = $order['packages'] ?? $order['package_list'] ?? [];
        if (is_array($packages)) {
            foreach ($packages as $package) {
                if (! is_array($package)) {
                    continue;
                }
                $id = trim((string) ($package['id'] ?? $package['package_id'] ?? ''));
                if ($id !== '') {
                    $ids[] = $id;
                }
            }
        }

        if ($ids === [] && isset($order['line_items']) && is_array($order['line_items'])) {
            foreach ($order['line_items'] as $line) {
                if (! is_array($line)) {
                    continue;
                }
                $id = trim((string) ($line['package_id'] ?? ''));
                if ($id !== '' && ! in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }
        }

        if ($ids === []) {
            throw new \RuntimeException(
                "TikTok order {$orderId} tidak punya package_id — pastikan status AWAITING_SHIPMENT dan order detail API mengembalikan packages.",
            );
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  array<string, mixed>  $orderDetail
     * @return array{url: string, json: array<string, mixed>}
     */
    private function shipThenPollShippingDocument(
        string $shopCipher,
        string $packageId,
        array $orderDetail,
        string $orderId,
    ): array {
        $shipError = null;
        try {
            $this->shipPackageWithRetry($shopCipher, $packageId, $orderDetail);
        } catch (\RuntimeException $e) {
            $shipError = $e;
        }

        try {
            return $this->pollShippingDocument($shopCipher, $packageId, orderId: $orderId);
        } catch (\RuntimeException $pollError) {
            if ($shipError !== null) {
                throw $shipError;
            }

            throw $pollError;
        }
    }

    /**
     * @param  array<string, mixed>|null  $orderDetail
     */
    private function shipPackageWithRetry(string $shopCipher, string $packageId, ?array $orderDetail = null): void
    {
        try {
            $this->openApi->shipPackage($shopCipher, $packageId);
        } catch (\RuntimeException $e) {
            if ($this->exceptionIsIgnorableShipFailure($e, $orderDetail)) {
                Log::info('TikTok ship package benign failure', [
                    'package_id' => $packageId,
                    'message' => $e->getMessage(),
                ]);

                return;
            }

            throw $e;
        }
    }

    /**
     * @return array{url: string, json: array<string, mixed>}|null
     */
    private function pollShippingDocument(
        string $shopCipher,
        string $packageId,
        bool $assumePreparedDownload = false,
        ?string $orderId = null,
    ): ?array {
        $deadline = microtime(true) + $this->documentPollMaxSeconds($assumePreparedDownload);

        do {
            $doc = $this->fetchShippingDocument($shopCipher, $packageId);
            if ($doc !== null) {
                return $doc;
            }

            if (microtime(true) >= $deadline) {
                break;
            }

            Sleep::sleep(1);
        } while (true);

        $pollSeconds = $this->documentPollMaxSeconds($assumePreparedDownload);
        $suffix = $assumePreparedDownload
            ? ' Gunakan Minta AWB lalu unduh lagi.'
            : '';

        if ($orderId !== null && $orderId !== '') {
            throw new \RuntimeException(
                "Label TikTok untuk order {$orderId} belum siap setelah {$pollSeconds} detik (package {$packageId})"
                .' — klik Minta AWB lagi untuk order ini. Jika tetap belum ada, cetak dari TikTok Seller Center.',
            );
        }

        throw new \RuntimeException(
            "Timeout menunggu label TikTok untuk package {$packageId} ({$pollSeconds} detik).{$suffix}",
        );
    }

    /**
     * @return array{url: string, json: array<string, mixed>}|null
     */
    private function fetchShippingDocument(string $shopCipher, string $packageId): ?array
    {
        $json = $this->openApi->getPackageShippingDocument($shopCipher, $packageId);
        if ($json === null) {
            return null;
        }

        $url = trim((string) ($json['data']['doc_url'] ?? ''));
        if ($url === '') {
            return null;
        }

        return ['url' => $url, 'json' => $json];
    }

    private function downloadBinaryFromUrl(string $docUrl, string $orderId, string $packageId): string
    {
        try {
            $response = Http::timeout(30)->get($docUrl);
        } catch (\Throwable $e) {
            throw new \RuntimeException(
                "Gagal mengunduh label TikTok order {$orderId} package {$packageId}: ".$e->getMessage(),
            );
        }

        if (! $response->successful()) {
            throw new \RuntimeException(
                "Unduhan label TikTok HTTP {$response->status()} (order {$orderId}, package {$packageId}).",
            );
        }

        $body = $response->body();
        if ($body === '') {
            throw new \RuntimeException("Label TikTok kosong (order {$orderId}, package {$packageId}).");
        }

        $contentType = strtolower((string) $response->header('Content-Type'));
        if (str_contains($contentType, 'json')) {
            throw new \RuntimeException('URL label TikTok mengembalikan JSON, bukan PDF.');
        }

        return $body;
    }

    /**
     * @param  array<string, mixed>|null  $orderDetail
     */
    private function exceptionIsIgnorableShipFailure(\RuntimeException $exception, ?array $orderDetail = null): bool
    {
        if ($orderDetail !== null && $this->orderDetailIndicatesShipmentArranged($orderDetail)) {
            return true;
        }

        $haystack = strtolower($exception->getMessage());

        return str_contains($haystack, 'already')
            || str_contains($haystack, 'shipped')
            || str_contains($haystack, 'awaiting_collection')
            || str_contains($haystack, 'duplicate')
            || str_contains($haystack, 'arrange shipment failed')
            || str_contains($haystack, 'arrangement failed');
    }

    /**
     * Minta AWB must call Ship Package while Partner API still reports AWAITING_SHIPMENT,
     * even when GET shipping_documents already returns doc_url (instant / Tokopedia preview labels).
     *
     * @param  array<string, mixed>  $orderDetail
     */
    private function orderDetailNeedsShipPackage(array $orderDetail): bool
    {
        $order = $this->openApi->extractFirstOrder($orderDetail);
        if ($order === null) {
            return false;
        }

        $status = strtoupper(trim((string) ($order['order_status'] ?? $order['status'] ?? '')));

        return $status === 'AWAITING_SHIPMENT';
    }

    /**
     * @param  array<string, mixed>  $orderDetail
     */
    private function orderDetailIndicatesShipmentArranged(array $orderDetail): bool
    {
        $order = $this->openApi->extractFirstOrder($orderDetail);
        if ($order === null) {
            return false;
        }

        $status = strtoupper(trim((string) ($order['order_status'] ?? $order['status'] ?? '')));
        $postShipmentStatuses = [
            'AWAITING_COLLECTION',
            'IN_TRANSIT',
            'DELIVERED',
            'COMPLETED',
            'SHIPPED',
        ];
        if ($status !== '' && in_array($status, $postShipmentStatuses, true)) {
            return $this->orderDetailHasTrackingNumber($order);
        }

        return false;
    }

    /**
     * True when TikTok will never publish a printable label for this order: an instant / same-day courier
     * (GoSend, GrabExpress, ...) whose booking code is already known. Only then may Aria draw its own page.
     *
     * Every other courier does issue a label, sometimes a few seconds after Ship Package, so Aria waits
     * for it and reports the order when it is still missing. It must never fall back to its own page there.
     *
     * @param  array<string, mixed>  $orderDetail
     */
    private function orderShipsWithoutPrintableLabel(string $orderId, array $orderDetail): bool
    {
        return $this->orderDetailSatisfiesTrackingOnlyAwb($orderDetail)
            && $this->orderUsesInstantCourier($orderId, $orderDetail);
    }

    /**
     * @param  array<string, mixed>  $orderDetail
     */
    private function orderUsesInstantCourier(string $orderId, array $orderDetail): bool
    {
        $order = $this->openApi->extractFirstOrder($orderDetail) ?? [];
        $rows = [$order];
        foreach ([$order['packages'] ?? null, $order['package_list'] ?? null] as $packages) {
            foreach (is_array($packages) ? $packages : [] as $package) {
                if (is_array($package)) {
                    $rows[] = $package;
                }
            }
        }

        $labels = [$this->shippingAgentResolver->extractDisplayFromTikTokDetail($orderDetail)];
        foreach ($rows as $row) {
            foreach (self::COURIER_LABEL_KEYS as $key) {
                $labels[] = $row[$key] ?? null;
            }
        }
        if (Schema::hasTable('marketplace_channel_orders')) {
            $labels[] = MarketplaceChannelOrder::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                ->where('order_ref', $orderId)
                ->value('shipping_agent');
        }

        foreach ($labels as $label) {
            if (! is_string($label) || trim($label) === '') {
                continue;
            }
            if ($this->shippingAgentResolver->isInstantOrSameDay($label)) {
                return true;
            }
            $lower = strtolower($label);
            foreach (self::INSTANT_COURIER_TOKENS as $token) {
                if (str_contains($lower, $token)) {
                    return true;
                }
            }
        }

        foreach ($rows as $row) {
            foreach (['tracking_number', 'tracking_no', 'tracking_id'] as $key) {
                $tracking = strtoupper(trim((string) ($row[$key] ?? '')));
                foreach (self::INSTANT_BOOKING_CODE_PREFIXES as $prefix) {
                    if ($tracking !== '' && str_starts_with($tracking, $prefix)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * The order already has its resi / booking code and is in a status where the parcel can be handed over.
     *
     * @param  array<string, mixed>  $orderDetail
     */
    private function orderDetailSatisfiesTrackingOnlyAwb(array $orderDetail): bool
    {
        $order = $this->openApi->extractFirstOrder($orderDetail);
        if ($order === null || ! $this->orderDetailHasTrackingNumber($order)) {
            return false;
        }

        $status = strtoupper(trim((string) ($order['order_status'] ?? $order['status'] ?? '')));
        $trackingReadyStatuses = [
            'AWAITING_SHIPMENT',
            'AWAITING_COLLECTION',
            'PARTIALLY_SHIPPING',
            'IN_TRANSIT',
            'DELIVERED',
            'SHIPPED',
        ];

        return $status !== '' && in_array($status, $trackingReadyStatuses, true);
    }

    /**
     * @param  array<string, mixed>  $orderDetail
     */
    private function buildIntegratedLabelOnlyPdf(string $shopCipher, string $orderId, array $orderDetail): string
    {
        $tableLines = $this->integratedTableLines(
            $this->pickListLineResolver->pickLinesForTikTokOrder($orderId, $orderDetail),
        );

        if ($tableLines === []) {
            throw new \RuntimeException(
                "TikTok order {$orderId} punya resi tetapi tidak ada baris untuk label integrasi.",
            );
        }

        $context = $this->awbLabelContextResolver->resolve(
            $shopCipher,
            $orderId,
            $orderDetail,
            null,
        );

        return $this->integratedAwbPdfBuilder->build($context, $tableLines);
    }

    private function orderDetailHasTrackingNumber(array $order): bool
    {
        foreach (['tracking_number', 'tracking_no', 'tracking_id'] as $key) {
            if (trim((string) ($order[$key] ?? '')) !== '') {
                return true;
            }
        }

        $packages = $order['packages'] ?? $order['package_list'] ?? [];
        if (is_array($packages)) {
            foreach ($packages as $package) {
                if (! is_array($package)) {
                    continue;
                }
                foreach (['tracking_number', 'tracking_no', 'tracking_id'] as $key) {
                    if (trim((string) ($package[$key] ?? '')) !== '') {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function documentPollMaxSeconds(bool $preparedDownload = false): int
    {
        if ($preparedDownload) {
            $configured = (int) config('tiktok_shop.awb_download_poll_seconds', 20);

            return max(1, min(60, $configured));
        }

        $prepare = (int) config('tiktok_shop.awb_prepare_poll_seconds', 12);
        if ($prepare > 0) {
            return max(1, min(30, $prepare));
        }

        $legacy = (int) config('tiktok_shop.awb_document_poll_seconds', 0);
        if ($legacy > 0) {
            return max(1, min(300, $legacy));
        }

        return min(self::POLL_MAX_SECONDS, 30);
    }

    private function assertWallClockBudget(?float $wallClockDeadline): void
    {
        if ($wallClockDeadline === null || microtime(true) < $wallClockDeadline) {
            return;
        }

        throw new \RuntimeException(
            'Minta AWB dibatalkan — batas waktu permintaan web tercapai. Pilih lebih sedikit order atau ulangi untuk sisa batch.',
        );
    }

    private function assertShopAuthorized(string $shopCipher): void
    {
        if (! $this->openApi->isMock() && ! $this->openApi->liveCredentialsReady($shopCipher)) {
            throw new \RuntimeException('TikTok Shop belum diotorisasi (OAuth / shop_cipher).');
        }
    }

    /**
     * @param  list<string>  $orderIds
     * @return list<string>
     */
    private function normalizeOrderIdList(array $orderIds): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn ($id) => trim((string) $id),
            $orderIds,
        ), static fn ($id) => $id !== '')));
    }

    /**
     * @param  list<string>  $binaries
     */
    private function concatenatePdfBinaries(array $binaries): string
    {
        if ($binaries === []) {
            return '';
        }

        if (count($binaries) === 1) {
            return $binaries[0];
        }

        try {
            $out = new \App\Services\Shopee\Support\ShopeeAwbPortraitPdf;
            $out->SetAutoPageBreak(false);

            foreach ($binaries as $binary) {
                if (! str_starts_with($binary, '%PDF')) {
                    continue;
                }
                $pageCount = $out->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($binary));
                for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
                    $tpl = $out->importPage($pageNo);
                    $size = $out->getTemplateSize($tpl);
                    $out->AddPage($size['orientation'] ?? 'P', [$size['width'], $size['height']]);
                    $out->useImportedPage($tpl, 0, 0, (float) $size['width'], (float) $size['height']);
                }
            }

            $output = $out->Output('S');
            if (! is_string($output) || ! str_starts_with($output, '%PDF')) {
                throw new \RuntimeException('Gagal menggabungkan label TikTok — output PDF tidak valid.');
            }

            return $output;
        } catch (\RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new \RuntimeException(
                'Gagal menggabungkan label TikTok menjadi satu PDF.',
                0,
                $e,
            );
        }
    }
}
