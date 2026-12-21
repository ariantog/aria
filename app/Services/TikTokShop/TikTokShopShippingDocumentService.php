<?php

namespace App\Services\TikTokShop;

use App\Services\Marketplace\MarketplaceAwbPickListLineResolver;
use App\Services\Marketplace\MarketplaceAwbPickListPdfAppender;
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
 */
class TikTokShopShippingDocumentService
{
    public const MAX_ORDERS_PER_BATCH = 50;

    public const POLL_MAX_SECONDS = 90;

    public function __construct(
        private TikTokShopOpenApiService $openApi,
        private ShopeeAwbPdfPortraitNormalizer $awbPdfPortraitNormalizer,
        private MarketplaceAwbPickListLineResolver $pickListLineResolver,
        private MarketplaceAwbPickListPdfAppender $pickListPdfAppender,
        private TikTokAwbPdfInspector $awbPdfInspector,
        private TikTokIntegratedAwbPdfBuilder $integratedAwbPdfBuilder,
        private TikTokAwbLabelContextResolver $awbLabelContextResolver,
        private OmnichannelMarketplaceOrderTrackingPersist $orderTrackingPersist,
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

            if ($doc === null && $this->orderDetailSatisfiesTrackingOnlyAwb($orderDetail)) {
                Log::info('TikTok Minta AWB: skip label poll — resi sudah ada (instant / pickup)', [
                    'order_id' => $orderId,
                    'package_id' => $packageId,
                ]);

                return;
            }

            if ($doc === null) {
                $doc = $this->pollShippingDocument($shopCipher, $packageId);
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
            return $this->finalizeTikTokAwbPdf(
                '%PDF-1.4 mock-tiktok-awb-'.$orderId,
                $shopCipher,
                $orderId,
                $orderDetail,
                null,
            );
        }

        $packageIds = $this->extractPackageIdsFromOrder($orderDetail, $orderId);

        $binaries = [];
        $shippingDocJson = null;
        foreach ($packageIds as $packageId) {
            $doc = $this->fetchShippingDocument($shopCipher, $packageId);
            if ($doc === null) {
                if ($assumePrepared) {
                    try {
                        $doc = $this->pollShippingDocument($shopCipher, $packageId, assumePreparedDownload: true);
                    } catch (\RuntimeException $pollError) {
                        if ($this->orderDetailSatisfiesTrackingOnlyAwb($orderDetail)) {
                            $binaries[] = $this->finalizeTikTokAwbPdf(
                                $this->buildIntegratedLabelOnlyPdf($shopCipher, $orderId, $orderDetail),
                                $shopCipher,
                                $orderId,
                                $orderDetail,
                                null,
                            );

                            continue;
                        }

                        throw $pollError;
                    }
                } else {
                    $doc = $this->shipThenPollShippingDocument($shopCipher, $packageId, $orderDetail, $orderId);
                }
            }

            $shippingDocJson = $doc['json'] ?? $shippingDocJson;
            $binaries[] = $this->downloadBinaryFromUrl((string) ($doc['url'] ?? ''), $orderId, $packageId);
        }

        $body = $binaries[0] ?? '';
        if (count($binaries) > 1) {
            $body = $this->concatenatePdfBinaries($binaries);
        }

        if ($body === '') {
            throw new \RuntimeException("TikTok AWB kosong untuk order {$orderId}.");
        }

        $normalized = $this->awbPdfPortraitNormalizer->normalize($body, true);

        return $this->finalizeTikTokAwbPdf($normalized, $shopCipher, $orderId, $orderDetail, $shippingDocJson);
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
     * @param  array<string, mixed>|null  $orderDetail
     * @param  array<string, mixed>|null  $shippingDocJson
     */
    private function finalizeTikTokAwbPdf(
        string $labelPdf,
        string $shopCipher,
        string $orderId,
        ?array $orderDetail,
        ?array $shippingDocJson,
    ): string {
        $pickLines = $this->pickListLineResolver->pickLinesForTikTokOrder($orderId, $orderDetail);
        $tableLines = array_map(static fn (array $row) => [
            'product_name' => (string) ($row['product_name'] ?? $row['name'] ?? ''),
            'variant_sku' => (string) ($row['variant_sku'] ?? ''),
            'seller_sku' => (string) ($row['seller_sku'] ?? $row['sku'] ?? ''),
            'qty' => (float) ($row['qty'] ?? 0),
        ], $pickLines);

        if (
            $tableLines !== []
            && $this->awbPdfInspector->looksLikeIntegratedSellerCenterLabel($labelPdf)
            && $this->awbPdfInspector->labelContainsPickLineContent($labelPdf, $tableLines)
        ) {
            return $labelPdf;
        }

        if ($this->fallbackIntegratedLabelEnabled() && $tableLines !== []) {
            try {
                $context = $this->awbLabelContextResolver->resolve(
                    $shopCipher,
                    $orderId,
                    $orderDetail ?? ['code' => 0, 'data' => ['orders' => [['id' => $orderId]]]],
                    $shippingDocJson,
                );

                return $this->integratedAwbPdfBuilder->build($context, $tableLines);
            } catch (\Throwable $e) {
                Log::warning('TikTok integrated AWB fallback build failed', [
                    'order_id' => $orderId,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        if ($this->appendLegacyPickListPageEnabled() || $tableLines !== []) {
            $orderRefLabel = $this->pickListLineResolver->displayInvoiceRef($orderId);
            try {
                return $this->pickListPdfAppender->appendPickListPage($labelPdf, $orderRefLabel, $pickLines);
            } catch (\Throwable $e) {
                Log::warning('TikTok AWB pick list append failed — returning label only', [
                    'order_id' => $orderId,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return $labelPdf;
    }

    private function fallbackIntegratedLabelEnabled(): bool
    {
        return filter_var(config('tiktok_shop.awb_fallback_integrated_label', true), FILTER_VALIDATE_BOOLEAN);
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
            return $this->pollShippingDocument($shopCipher, $packageId);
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
    private function pollShippingDocument(string $shopCipher, string $packageId, bool $assumePreparedDownload = false): ?array
    {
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
     * @param  array<string, mixed>  $order
     */
    /**
     * Instant / pickup couriers often ship with resi but never expose a printable doc_url before collection.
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
        $pickLines = $this->pickListLineResolver->pickLinesForTikTokOrder($orderId, $orderDetail);
        $tableLines = array_map(static fn (array $row) => [
            'product_name' => (string) ($row['product_name'] ?? $row['name'] ?? ''),
            'variant_sku' => (string) ($row['variant_sku'] ?? ''),
            'seller_sku' => (string) ($row['seller_sku'] ?? $row['sku'] ?? ''),
            'qty' => (float) ($row['qty'] ?? 0),
        ], $pickLines);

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