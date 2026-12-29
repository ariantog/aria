<?php

namespace App\Services\Shopee;

use App\Models\Shopeesync;
use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceChannelOrderWarehousePersist;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\ShopeeShippingParameterSnapshot;
use App\Services\Marketplace\OmnichannelShopeeOrderTrackingPersist;
use App\Services\Marketplace\ShopeeFlexiOrderDetailFields;
use App\Services\Shopee\Support\ShopeeAwbPortraitPdf;
use App\Support\ShopeeAdminOAuthStore;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use setasign\Fpdi\PdfParser\StreamReader;

/**
 * Bulk AWB / shipping label download via Shopee Open API logistics module.
 */
class ShopeeShippingDocumentService
{
    public const MAX_ORDERS_PER_BATCH = 50;

    public const POLL_MAX_SECONDS = 90;

    private const BATCH_ALL_FAILED_ERROR = 'common.batch_api_all_failed';

    private const ERROR_SHOULD_PRINT_FIRST = 'logistics.shipping_document_should_print_first';

    private const ORDER_STATUSES_NEED_ARRANGE = ['PROCESSED', 'READY_TO_SHIP', 'RETRY_SHIP'];

    private const MAX_SHOULD_PRINT_FIRST_RETRIES = 2;

    private const ERROR_TRACKING_NUMBER_INVALID = 'logistics.tracking_number_invalid';

    public function __construct(
        private ShopeeAdminOpenApiService $shopeeApi,
        private ShopeeAwbPdfPortraitNormalizer $awbPdfPortraitNormalizer,
        private ShopeeShippingDocumentTypeResolver $documentTypeResolver,
        private OmnichannelShopeeOrderTrackingPersist $orderTrackingPersist,
        private MarketplaceChannelOrderWarehousePersist $channelOrderWarehousePersist,
        private ShopeeShippingParameterSnapshot $shippingParameterSnapshot,
        private ShopeeShipOrderPayloadBuilder $shipOrderPayloadBuilder,
    ) {}

    public function shippingDocumentType(): string
    {
        return $this->documentTypeResolver->defaultType();
    }

    public function resolveShopId(?string $shopRef): ?int
    {
        $shopRef = trim((string) $shopRef);
        if ($shopRef === '') {
            return null;
        }

        $candidate = (int) $shopRef;
        if ($candidate > 0 && $this->shopeeApi->hasShopAuthorizationFor($candidate)) {
            return $candidate;
        }

        if (Schema::hasTable('shopee_syncs') && $candidate > 0) {
            $exists = Shopeesync::query()->where('shop_id', $candidate)->exists();
            if ($exists && $this->shopeeApi->hasShopAuthorizationFor($candidate)) {
                return $candidate;
            }
        }

        foreach (ShopeeAdminOAuthStore::authorizedShopIds($this->oauthPayload()) as $authorizedId) {
            if ((string) $authorizedId === $shopRef) {
                return $authorizedId;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $orderSns
     * @return list<string> One PDF binary string per API batch (≤50 orders each)
     */
    /**
     * Arrange + create AWB tasks at Shopee and poll until READY (no PDF download).
     *
     * @param  list<string>  $orderSns
     */
    public function prepareShippingDocumentsForShop(int $shopId, array $orderSns, ?float $wallClockDeadline = null): void
    {
        $orderSns = $this->normalizeOrderSnList($orderSns);
        if ($orderSns === []) {
            throw new \InvalidArgumentException('Tidak ada order Shopee yang dipilih.');
        }

        $this->assertShopAuthorized($shopId);

        foreach (array_chunk($orderSns, self::MAX_ORDERS_PER_BATCH) as $chunk) {
            $this->assertWallClockBudget($wallClockDeadline);
            $orderList = $this->buildOrderListForOrderSns($shopId, $chunk);
            $this->persistResolvedTrackingForOrderList($orderList);
            foreach (array_chunk($orderList, self::MAX_ORDERS_PER_BATCH) as $apiChunk) {
                if ($apiChunk === []) {
                    continue;
                }
                $apiChunk = $this->enrichOrderListWithDocumentTypes($shopId, $apiChunk);
                $this->ensureShippingDocumentsReadyWithSplit($shopId, $apiChunk);
            }
        }
    }

    /**
     * Resolve logistics tracking from Shopee for Minta AWB / scan backfill (reuses package resolution).
     *
     * @param  list<string>  $orderSns
     * @return array<string, string> order_sn => tracking_number
     */
    public function collectTrackingForOrderSns(int $shopId, array $orderSns): array
    {
        $orderSns = $this->normalizeOrderSnList($orderSns);
        if ($orderSns === []) {
            return [];
        }

        $this->assertShopAuthorized($shopId);

        $map = [];
        foreach (array_chunk($orderSns, self::MAX_ORDERS_PER_BATCH) as $chunk) {
            $orderList = $this->buildOrderListForOrderSns($shopId, $chunk);
            foreach ($this->orderTrackingPersist->trackingByOrderSnFromOrderList($orderList) as $sn => $tracking) {
                $map[$sn] = $tracking;
            }
        }

        return $map;
    }

    /**
     * Read-only: every package AWB task is READY (get_shipping_document_result). No arrange, create, or poll.
     */
    public function orderShippingDocumentsReady(int $shopId, string $orderSn): bool
    {
        $orderSn = trim($orderSn);
        if ($orderSn === '') {
            return false;
        }

        $this->assertShopAuthorized($shopId);

        $orderList = $this->buildOrderListForOrderSns($shopId, [$orderSn]);
        if ($orderList === []) {
            return false;
        }

        $orderList = $this->enrichOrderListWithDocumentTypes($shopId, $orderList);
        $statuses = $this->fetchShippingDocumentStatuses($shopId, $orderList);

        return $this->allReady($statuses);
    }

    /**
     * @param  list<string>  $orderSns
     * @return list<string> One PDF binary string per API batch (≤50 orders each)
     */
    public function downloadPdfBatchesForShop(int $shopId, array $orderSns, bool $assumeDocumentsPrepared = false): array
    {
        $orderSns = $this->normalizeOrderSnList($orderSns);
        if ($orderSns === []) {
            throw new \InvalidArgumentException('Tidak ada order Shopee yang dipilih.');
        }

        $this->assertShopAuthorized($shopId);

        $pdfs = [];
        foreach (array_chunk($orderSns, self::MAX_ORDERS_PER_BATCH) as $chunk) {
            $orderList = $this->buildOrderListForOrderSns($shopId, $chunk, $assumeDocumentsPrepared);

            if ($orderList === []) {
                continue;
            }

            foreach (array_chunk($orderList, self::MAX_ORDERS_PER_BATCH) as $apiChunk) {
                if ($apiChunk === []) {
                    continue;
                }
                $apiChunk = $this->enrichOrderListWithDocumentTypes($shopId, $apiChunk);
                if ($assumeDocumentsPrepared) {
                    $this->ensureReadyForPreparedDownload($shopId, $apiChunk);
                } else {
                    $this->ensureShippingDocumentsReady($shopId, $apiChunk);
                }
                foreach ($this->downloadShippingDocument($shopId, $apiChunk) as $pdfBinary) {
                    $pdfs[] = $pdfBinary;
                }
            }
        }

        if ($pdfs === []) {
            throw new \RuntimeException('Gagal mengunduh dokumen pengiriman — tidak ada PDF.');
        }

        return $this->mergePdfBatchList($pdfs);
    }

    /**
     * @param  list<string>  $pdfs
     * @return list<string> Single merged PDF when possible; otherwise unchanged list
     */
    public function mergePdfBatchList(array $pdfs): array
    {
        if (count($pdfs) <= 1) {
            return $pdfs;
        }

        try {
            return [$this->concatenatePdfBinaries($pdfs)];
        } catch (\RuntimeException $e) {
            Log::info('Shopee AWB shop download — keeping separate PDFs after merge failure', [
                'pdf_count' => count($pdfs),
                'message' => $e->getMessage(),
            ]);

            return $pdfs;
        }
    }

    /**
     * Unduh AWB path: verify READY (or brief poll only). No arrange, create, or tracking wait.
     *
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     */
    private function ensureReadyForPreparedDownload(int $shopId, array $orderList): void
    {
        $orderList = $this->ensureOrderListHasDocumentTypes($shopId, $orderList);
        $statuses = $this->fetchShippingDocumentStatuses($shopId, $orderList);
        if ($this->allReady($statuses)) {
            return;
        }

        if ($this->anyFailed($statuses)) {
            throw new \RuntimeException(
                'AWB Shopee belum siap untuk diunduh — gunakan Minta AWB lalu Unduh lagi.'
                .$this->formatTrackingResiHint($orderList),
            );
        }

        foreach ($statuses as $status) {
            $normalized = strtoupper(trim($status));
            if ($normalized !== 'READY' && $normalized !== 'PROCESSING') {
                throw new \RuntimeException(
                    'AWB Shopee belum siap untuk diunduh — gunakan Minta AWB lalu Unduh lagi.'
                    .$this->formatTrackingResiHint($orderList),
                );
            }
        }

        $this->pollUntilReady($shopId, $orderList, assumePreparedDownload: true);
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     */
    /**
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     */
    private function ensureShippingDocumentsReadyWithSplit(int $shopId, array $orderList): void
    {
        if ($orderList === []) {
            return;
        }

        try {
            $this->ensureShippingDocumentsReady($shopId, $orderList);
        } catch (\Throwable $e) {
            if (count($orderList) <= 1) {
                throw $e;
            }

            Log::info('Shopee prepare AWB batch failed — splitting', [
                'shop_id' => $shopId,
                'order_count' => count($orderList),
                'message' => $e->getMessage(),
            ]);

            $mid = intdiv(count($orderList), 2);
            $this->ensureShippingDocumentsReadyWithSplit($shopId, array_slice($orderList, 0, $mid));
            $this->ensureShippingDocumentsReadyWithSplit($shopId, array_slice($orderList, $mid));
        }
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     */
    private function ensureShippingDocumentsReady(int $shopId, array $orderList): void
    {
        $orderList = $this->ensureOrderListHasDocumentTypes($shopId, $orderList);
        $statuses = $this->fetchShippingDocumentStatuses($shopId, $orderList);
        if ($this->allReady($statuses)) {
            return;
        }

        $needsCreate = [];
        foreach ($orderList as $row) {
            $key = $this->resultKey($row['order_sn'], $row['package_number'] ?? null);
            $status = strtoupper(trim((string) ($statuses[$key] ?? 'PROCESSING')));
            if ($status === 'READY') {
                continue;
            }
            // Task already queued by Seller Center or a prior create — poll only (do not re-create).
            if ($status === 'PROCESSING') {
                continue;
            }
            $needsCreate[] = $row;
        }

        if ($needsCreate !== []) {
            $this->arrangeShipmentsBeforeCreate($shopId, $needsCreate);
            $needsCreate = $this->refreshVerifiedTrackingOnOrderList($shopId, $needsCreate);
            $this->createShippingDocumentWithArrangeRetry($shopId, $needsCreate);
        }

        $this->pollUntilReady($shopId, $orderList);
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     */
    private function createShippingDocumentWithArrangeRetry(int $shopId, array $orderList): void
    {
        try {
            $this->createShippingDocument($shopId, $orderList);
        } catch (\RuntimeException $e) {
            if (! $this->exceptionSuggestsArrangeShipmentFirst($e)) {
                throw $e;
            }

            $this->arrangeShipmentsBeforeCreate($shopId, $orderList, force: true);
            $orderList = $this->refreshVerifiedTrackingOnOrderList($shopId, $orderList);
            $this->createShippingDocument($shopId, $orderList);
        }
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     */
    private function createShippingDocument(int $shopId, array $orderList): void
    {
        $decoded = $this->postCreateShippingDocument($shopId, $orderList, includeTracking: true);

        $retryRows = $this->orderListRowsWithCreateError($decoded, $orderList, self::ERROR_TRACKING_NUMBER_INVALID);
        if ($retryRows !== []) {
            $retryDecoded = $this->postCreateShippingDocument(
                $shopId,
                $this->stripTrackingFromOrderList($retryRows),
                includeTracking: false,
            );
            $decoded = $this->mergeCreateShippingDocumentResults($decoded, $retryDecoded);
        }

        $stillInvalid = $this->orderListRowsWithCreateError($decoded, $orderList, self::ERROR_TRACKING_NUMBER_INVALID);
        if ($stillInvalid !== []) {
            $withFreshTracking = $this->applyFreshTrackingFromApi($shopId, $stillInvalid);
            if ($this->orderListHasVerifiedTracking($withFreshTracking)) {
                $retryDecoded = $this->postCreateShippingDocument($shopId, $withFreshTracking, includeTracking: true);
                $decoded = $this->mergeCreateShippingDocumentResults($decoded, $retryDecoded);
            }
        }

        $stillInvalid = $this->orderListRowsWithCreateError($decoded, $orderList, self::ERROR_TRACKING_NUMBER_INVALID);
        if ($stillInvalid !== []) {
            Log::info('Shopee create_shipping_document tracking_number_invalid after omit — polling existing AWB task', [
                'shop_id' => $shopId,
                'order_sns' => array_values(array_unique(array_map(
                    fn (array $row) => trim((string) ($row['order_sn'] ?? '')),
                    $stillInvalid,
                ))),
            ]);
        }

        $this->assertCreatePerOrderFailures($decoded, 'create_shipping_document');
    }

    /**
     * Shopee assigns resi on create; stale tracking from get_order_detail often triggers
     * logistics.tracking_number_invalid on READY_TO_SHIP / unsplit orders — omit unless explicitly asked.
     *
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     * @return array<string, mixed>
     */
    private function postCreateShippingDocument(int $shopId, array $orderList, bool $includeTracking): array
    {
        $payload = [
            'order_list' => array_map(function (array $row) use ($includeTracking) {
                $item = ['order_sn' => $row['order_sn'], 'shipping_document_type' => $this->documentTypeForRow($row)];
                if (filled($row['package_number'] ?? null)) {
                    $item['package_number'] = (string) $row['package_number'];
                }
                if ($includeTracking && filled($row['tracking_number'] ?? null) && ($row['tracking_verified'] ?? false)) {
                    $item['tracking_number'] = (string) $row['tracking_number'];
                }

                return $item;
            }, $orderList),
        ];

        $response = $this->shopeeApi->shopApiPost('/api/v2/logistics/create_shipping_document', $payload, $shopId);

        return $this->decodeLogisticsBatchResponse($response, 'create_shipping_document');
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     * @return list<array{order_sn: string, package_number?: string, tracking_number?: string}>
     */
    private function stripTrackingFromOrderList(array $orderList): array
    {
        return array_map(function (array $row) {
            unset($row['tracking_number'], $row['tracking_verified']);

            return $row;
        }, $orderList);
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     * @return list<array{order_sn: string, package_number?: string, tracking_number?: string}>
     */
    private function orderListRowsWithCreateError(array $decoded, array $orderList, string $failError): array
    {
        $failErrorLower = strtolower($failError);
        $retry = [];

        $results = $decoded['response']['result_list'] ?? [];
        if (! is_array($results)) {
            return [];
        }

        foreach ($results as $row) {
            if (! is_array($row)) {
                continue;
            }
            $perFail = strtolower(trim((string) ($row['fail_error'] ?? '')));
            if ($perFail !== $failErrorLower) {
                continue;
            }
            $sn = trim((string) ($row['order_sn'] ?? ''));
            if ($sn === '') {
                continue;
            }
            $pkg = trim((string) ($row['package_number'] ?? ''));
            foreach ($orderList as $entry) {
                $entrySn = trim((string) ($entry['order_sn'] ?? ''));
                if ($entrySn !== $sn) {
                    continue;
                }
                $entryPkg = trim((string) ($entry['package_number'] ?? ''));
                if ($pkg !== '' && $entryPkg !== $pkg) {
                    continue;
                }
                if ($pkg === '' && $entryPkg !== '') {
                    continue;
                }
                $retry[] = $entry;

                break;
            }
        }

        return $retry;
    }

    /**
     * @param  array<string, mixed>  $primary
     * @param  array<string, mixed>  $retry
     * @return array<string, mixed>
     */
    private function mergeCreateShippingDocumentResults(array $primary, array $retry): array
    {
        $primaryList = $primary['response']['result_list'] ?? [];
        $retryList = $retry['response']['result_list'] ?? [];
        if (! is_array($primaryList) || ! is_array($retryList)) {
            return $primary;
        }

        $retryByKey = [];
        foreach ($retryList as $row) {
            if (! is_array($row)) {
                continue;
            }
            $sn = trim((string) ($row['order_sn'] ?? ''));
            if ($sn === '') {
                continue;
            }
            $pkg = trim((string) ($row['package_number'] ?? ''));
            $retryByKey[$this->resultKey($sn, $pkg !== '' ? $pkg : null)] = $row;
        }

        $merged = [];
        foreach ($primaryList as $row) {
            if (! is_array($row)) {
                continue;
            }
            $sn = trim((string) ($row['order_sn'] ?? ''));
            $pkg = trim((string) ($row['package_number'] ?? ''));
            $key = $this->resultKey($sn, $pkg !== '' ? $pkg : null);
            $merged[] = $retryByKey[$key] ?? $row;
        }

        foreach ($retryList as $row) {
            if (! is_array($row)) {
                continue;
            }
            $sn = trim((string) ($row['order_sn'] ?? ''));
            $pkg = trim((string) ($row['package_number'] ?? ''));
            $key = $this->resultKey($sn, $pkg !== '' ? $pkg : null);
            $found = false;
            foreach ($merged as $existing) {
                if (! is_array($existing)) {
                    continue;
                }
                $existingSn = trim((string) ($existing['order_sn'] ?? ''));
                $existingPkg = trim((string) ($existing['package_number'] ?? ''));
                if ($this->resultKey($existingSn, $existingPkg !== '' ? $existingPkg : null) === $key) {
                    $found = true;

                    break;
                }
            }
            if (! $found) {
                $merged[] = $row;
            }
        }

        $primary['response']['result_list'] = $merged;
        if (trim((string) ($retry['request_id'] ?? '')) !== '') {
            $primary['request_id'] = $retry['request_id'];
        }

        return $primary;
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     * @return array<string, string>
     */
    private function fetchShippingDocumentStatuses(int $shopId, array $orderList): array
    {
        $payload = [
            'order_list' => array_map(function (array $row) {
                $item = ['order_sn' => $row['order_sn'], 'shipping_document_type' => $this->documentTypeForRow($row)];
                if (filled($row['package_number'] ?? null)) {
                    $item['package_number'] = (string) $row['package_number'];
                }

                return $item;
            }, $orderList),
        ];

        $response = $this->shopeeApi->shopApiPost('/api/v2/logistics/get_shipping_document_result', $payload, $shopId);
        $decoded = $this->decodeLogisticsBatchResponse(
            $response,
            'get_shipping_document_result',
            allowMissingDocumentTask: true,
        );

        return $this->resultStatuses($decoded, $orderList);
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     */
    private function pollUntilReady(int $shopId, array $orderList, bool $assumePreparedDownload = false): void
    {
        $deadline = microtime(true) + $this->documentPollMaxSeconds($assumePreparedDownload);
        $shouldPrintFirstRetries = 0;

        do {
            $payload = [
                'order_list' => array_map(function (array $row) {
                    $item = ['order_sn' => $row['order_sn'], 'shipping_document_type' => $this->documentTypeForRow($row)];
                    if (filled($row['package_number'] ?? null)) {
                        $item['package_number'] = (string) $row['package_number'];
                    }

                    return $item;
                }, $orderList),
            ];

            $response = $this->shopeeApi->shopApiPost('/api/v2/logistics/get_shipping_document_result', $payload, $shopId);

            if (! $response->successful()) {
                throw new \RuntimeException('Shopee get_shipping_document_result HTTP '.$response->status().'.');
            }

            $raw = $response->json();
            if ($this->rawResponseIndicatesShouldPrintFirst($raw)) {
                if ($assumePreparedDownload) {
                    throw new \RuntimeException(
                        'AWB Shopee belum siap untuk diunduh (should_print_first) — gunakan Minta AWB lalu Unduh lagi.'
                        .$this->formatTrackingResiHint($orderList),
                    );
                }
                if ($shouldPrintFirstRetries < self::MAX_SHOULD_PRINT_FIRST_RETRIES) {
                    $shouldPrintFirstRetries++;
                    $this->recoverMissingShippingDocumentTask($shopId, $orderList);

                    continue;
                }
            }

            $decoded = $this->decodeLogisticsBatchResponse(
                $response,
                'get_shipping_document_result',
                allowMissingDocumentTask: true,
            );

            $statuses = $this->resultStatuses($decoded, $orderList);
            if ($this->allReady($statuses)) {
                return;
            }

            if ($this->resultListHasShouldPrintFirst($decoded)) {
                if ($assumePreparedDownload) {
                    throw new \RuntimeException(
                        'AWB Shopee belum siap untuk diunduh (should_print_first) — gunakan Minta AWB lalu Unduh lagi.'
                        .$this->formatTrackingResiHint($orderList),
                    );
                }
                if ($shouldPrintFirstRetries < self::MAX_SHOULD_PRINT_FIRST_RETRIES) {
                    $shouldPrintFirstRetries++;
                    $this->recoverMissingShippingDocumentTask($shopId, $orderList);

                    continue;
                }
            }

            if ($this->anyFailed($statuses)) {
                $detail = $this->formatFailedDocumentOrders($decoded, $orderList);
                $trackingHint = $this->formatTrackingResiHint($orderList);

                throw new \RuntimeException('Shopee gagal membuat AWB untuk: '.$detail.$trackingHint);
            }

            Sleep::sleep(1);
        } while (microtime(true) < $deadline);

        $pollSeconds = $this->documentPollMaxSeconds($assumePreparedDownload);
        $suffix = $assumePreparedDownload
            ? ' Pastikan Minta AWB selesai lalu unduh lagi.'
            : $this->formatTrackingTimeoutRetryHint($orderList);

        throw new \RuntimeException(
            'Timeout menunggu AWB Shopee ('.$pollSeconds.' detik).'
            .$this->formatTrackingResiHint($orderList)
            .$suffix,
        );
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     */
    private function recoverMissingShippingDocumentTask(int $shopId, array $orderList): void
    {
        $this->arrangeShipmentsBeforeCreate($shopId, $orderList, force: true);
        $orderList = $this->refreshVerifiedTrackingOnOrderList($shopId, $orderList);
        $this->createShippingDocument($shopId, $orderList);
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     * @return list<string> One merged PDF, or one per order when merge fails after courier split
     */
    private function downloadShippingDocument(int $shopId, array $orderList): array
    {
        $orderList = $this->ensureOrderListHasDocumentTypes($shopId, $orderList);
        $byType = [];
        foreach ($orderList as $row) {
            $type = $this->documentTypeForRow($row);
            $byType[$type][] = $row;
        }

        $binaries = [];
        foreach ($byType as $docType => $rowsForType) {
            foreach ($this->downloadShippingDocumentForType($shopId, $rowsForType, $docType) as $binary) {
                $binaries[] = $binary;
            }
        }

        if ($binaries === []) {
            throw new \RuntimeException('Gagal mengunduh dokumen pengiriman — tidak ada PDF.');
        }

        $minimalTransform = count($byType) === 1
            && $this->documentTypeResolver->isThermalType((string) array_key_first($byType));

        if (count($binaries) === 1) {
            return [$this->awbPdfPortraitNormalizer->normalize($binaries[0], $minimalTransform)];
        }

        try {
            $merged = $this->concatenatePdfBinaries($binaries, $minimalTransform);

            return [$this->awbPdfPortraitNormalizer->normalize($merged, $minimalTransform)];
        } catch (\RuntimeException $e) {
            Log::warning('Shopee AWB gabungan gagal — mengembalikan PDF per order', [
                'shop_id' => $shopId,
                'order_count' => count($binaries),
                'message' => $e->getMessage(),
            ]);

            return array_map(
                fn (string $binary) => $this->awbPdfPortraitNormalizer->normalize($binary, $minimalTransform),
                $binaries,
            );
        }
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, shipping_document_type?: string}>  $orderList
     * @return list<string>
     */
    private function downloadShippingDocumentForType(int $shopId, array $orderList, string $docType): array
    {
        try {
            return [$this->attemptDownloadShippingDocumentForType($shopId, $orderList, $docType)];
        } catch (\RuntimeException $e) {
            if (count($orderList) <= 1 || ! $this->exceptionIsIncompatibleDownloadBatch($e)) {
                throw $e;
            }

            Log::info('Shopee download_shipping_document incompatible batch — splitting', [
                'shop_id' => $shopId,
                'order_count' => count($orderList),
                'message' => $e->getMessage(),
            ]);

            return $this->downloadShippingDocumentForTypeRecursive($shopId, $orderList, $docType);
        }
    }

    /**
     * Shopee rejects some mixed-courier / mixed-package batches in one download call.
     *
     * @param  list<array{order_sn: string, package_number?: string, shipping_document_type?: string}>  $orderList
     * @return list<string>
     */
    private function downloadShippingDocumentForTypeRecursive(int $shopId, array $orderList, string $docType): array
    {
        $count = count($orderList);
        if ($count <= 1) {
            return [$this->attemptDownloadShippingDocumentForType($shopId, $orderList, $docType)];
        }

        if ($count === 2) {
            $binaries = [];
            foreach ($orderList as $row) {
                foreach ($this->downloadShippingDocumentForType($shopId, [$row], $docType) as $binary) {
                    $binaries[] = $binary;
                }
            }

            return $binaries;
        }

        $mid = intdiv($count, 2);
        $left = array_slice($orderList, 0, $mid);
        $right = array_slice($orderList, $mid);

        return array_merge(
            $this->downloadShippingDocumentForType($shopId, $left, $docType),
            $this->downloadShippingDocumentForType($shopId, $right, $docType),
        );
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, shipping_document_type?: string}>  $orderList
     */
    private function attemptDownloadShippingDocumentForType(int $shopId, array $orderList, string $docType): string
    {
        $payload = [
            'shipping_document_type' => $docType,
            'order_list' => array_map(function (array $row) {
                $item = ['order_sn' => $row['order_sn']];
                if (filled($row['package_number'] ?? null)) {
                    $item['package_number'] = (string) $row['package_number'];
                }

                return $item;
            }, $orderList),
        ];

        $response = $this->shopeeApi->shopApiPost('/api/v2/logistics/download_shipping_document', $payload, $shopId);
        if (! $response->successful()) {
            throw new \RuntimeException('Shopee download_shipping_document HTTP '.$response->status());
        }

        $body = $response->body();
        if ($body === '') {
            throw new \RuntimeException('Shopee download_shipping_document mengembalikan kosong.');
        }

        if (! str_starts_with($body, '%PDF')) {
            $trim = ltrim($body);
            if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
                $json = json_decode($body, true);
                if (is_array($json) && trim((string) ($json['error'] ?? '')) !== '') {
                    throw new \RuntimeException('Shopee download_shipping_document: '.($json['message'] ?? $json['error']));
                }
            }

            $contentType = strtolower((string) $response->header('Content-Type'));
            if (str_contains($contentType, 'json')) {
                $json = $response->json();
                if (is_array($json) && trim((string) ($json['error'] ?? '')) !== '') {
                    throw new \RuntimeException('Shopee download_shipping_document: '.($json['message'] ?? $json['error']));
                }
            }

            throw new \RuntimeException('Shopee download_shipping_document: respons bukan PDF.');
        }

        return $body;
    }

    private function exceptionIsIncompatibleDownloadBatch(\RuntimeException $exception): bool
    {
        $haystack = strtolower($exception->getMessage());

        return str_contains($haystack, 'can not download together')
            || str_contains($haystack, 'cannot download together')
            || str_contains($haystack, 'can\'t download together')
            || str_contains($haystack, 'packages can not download');
    }

    /**
     * @return list<array{order_sn: string, package_number?: string, tracking_number?: string}>
     */
    private function resolveOrderPackageEntries(int $shopId, string $orderSn): array
    {
        $detail = $this->shopeeApi->getOrderDetail(
            $orderSn,
            $shopId,
            ShopeeFlexiOrderDetailFields::OPTIONAL,
        );

        $orderRow = $this->firstOrderRow($detail);
        if ($orderRow === null) {
            return [['order_sn' => $orderSn]];
        }

        $this->persistShopeeLogisticsFromOrderRow($orderSn, $orderRow);

        $orderStatus = strtoupper(trim((string) ($orderRow['order_status'] ?? '')));
        $headerTracking = trim((string) ($orderRow['tracking_number'] ?? ''));
        if ($headerTracking === '' && $this->orderStatusMayHaveTracking($orderStatus)) {
            $headerTracking = $this->fetchTrackingNumber($shopId, $orderSn, null);
        }
        $packages = $orderRow['package_list'] ?? [];
        if (! is_array($packages) || $packages === []) {
            $entry = ['order_sn' => $orderSn];
            if ($headerTracking !== '') {
                $entry['tracking_number'] = $headerTracking;
            }

            return [$entry];
        }

        $splitShipment = $this->orderIsSplitShipment($packages);

        $entries = [];
        foreach ($packages as $package) {
            if (! is_array($package)) {
                continue;
            }
            $packageNumber = trim((string) ($package['package_number'] ?? ''));
            $entry = ['order_sn' => $orderSn];
            if ($splitShipment && $packageNumber !== '') {
                $entry['package_number'] = $packageNumber;
            }
            $tracking = trim((string) ($package['tracking_number'] ?? ''));
            if ($tracking === '' && $headerTracking !== '') {
                $tracking = $headerTracking;
            }
            if ($tracking === '' && $this->orderStatusMayHaveTracking($orderStatus)) {
                if ($splitShipment && $packageNumber !== '') {
                    $tracking = $this->fetchTrackingNumber($shopId, $orderSn, $packageNumber);
                } elseif (! $splitShipment) {
                    $tracking = $this->fetchTrackingNumber($shopId, $orderSn, null);
                }
            }
            if ($tracking !== '') {
                $entry['tracking_number'] = $tracking;
            }
            $entries[] = $entry;
        }

        return $entries !== [] ? $entries : [['order_sn' => $orderSn]];
    }

    /**
     * Shopee unsplit orders must not send package_number on ship_order / get_shipping_parameter.
     *
     * @param  list<mixed>  $packages
     */
    private function orderIsSplitShipment(array $packages): bool
    {
        $count = 0;
        foreach ($packages as $package) {
            if (! is_array($package)) {
                continue;
            }
            $count++;
            if ($count > 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>|null  $detail
     * @return array<string, mixed>|null
     */
    private function firstOrderRow(?array $detail): ?array
    {
        if ($detail === null) {
            return null;
        }

        $list = $detail['response']['order_list'] ?? $detail['order_list'] ?? null;
        if (! is_array($list) || $list === []) {
            return null;
        }

        $first = $list[0];

        return is_array($first) ? $first : null;
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @param  list<array{order_sn: string, package_number?: string}>  $orderList
     * @return array<string, string> key order_sn|package → status
     */
    private function resultStatuses(array $decoded, array $orderList): array
    {
        $expected = [];
        foreach ($orderList as $row) {
            $key = $this->resultKey($row['order_sn'], $row['package_number'] ?? null);
            // Default when Shopee returns no row (e.g. should_print_first) — not an in-flight task.
            $expected[$key] = 'UNKNOWN';
        }

        $results = $decoded['response']['result_list'] ?? [];
        if (! is_array($results)) {
            return $expected;
        }

        foreach ($results as $row) {
            if (! is_array($row)) {
                continue;
            }
            $sn = trim((string) ($row['order_sn'] ?? ''));
            if ($sn === '') {
                continue;
            }
            $pkg = trim((string) ($row['package_number'] ?? ''));
            $key = $this->resultKey($sn, $pkg !== '' ? $pkg : null);
            $expected[$key] = strtoupper(trim((string) ($row['status'] ?? 'PROCESSING')));
        }

        return $expected;
    }

    private function resultKey(string $orderSn, ?string $packageNumber): string
    {
        $pkg = trim((string) $packageNumber);

        return $pkg !== '' ? "{$orderSn}|{$pkg}" : $orderSn;
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @param  list<array{order_sn: string, package_number?: string}>  $orderList
     */
    private function formatFailedDocumentOrders(array $decoded, array $orderList): string
    {
        $lines = [];
        $results = $decoded['response']['result_list'] ?? [];
        if (is_array($results)) {
            foreach ($results as $row) {
                if (! is_array($row)) {
                    continue;
                }
                if (strtoupper(trim((string) ($row['status'] ?? ''))) !== 'FAILED') {
                    continue;
                }
                $sn = trim((string) ($row['order_sn'] ?? ''));
                $fail = trim((string) ($row['fail_error'] ?? ''));
                $msg = trim((string) ($row['fail_message'] ?? ''));
                $line = $sn !== '' ? $sn : '?';
                if ($fail !== '') {
                    $line .= " ({$fail}";
                    $line .= $msg !== '' ? ": {$msg})" : ')';
                } elseif ($msg !== '') {
                    $line .= " ({$msg})";
                }
                $lines[] = $line;
            }
        }

        if ($lines === []) {
            return implode(', ', array_keys(array_filter(
                $this->resultStatuses($decoded, $orderList),
                fn ($s) => strtoupper($s) === 'FAILED',
            )));
        }

        return implode('; ', $lines);
    }

    /**
     * @param  array<string, string>  $statuses
     */
    private function allReady(array $statuses): bool
    {
        foreach ($statuses as $status) {
            if (strtoupper($status) !== 'READY') {
                return false;
            }
        }

        return $statuses !== [];
    }

    /**
     * @param  array<string, string>  $statuses
     */
    private function anyFailed(array $statuses): bool
    {
        foreach ($statuses as $status) {
            if (strtoupper($status) === 'FAILED') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $decoded
     */
    private function assertCreatePerOrderFailures(array $decoded, string $context): void
    {
        $results = $decoded['response']['result_list'] ?? [];
        if (! is_array($results)) {
            return;
        }

        $fatals = [];
        foreach ($results as $row) {
            if (! is_array($row)) {
                continue;
            }
            $fail = trim((string) ($row['fail_error'] ?? ''));
            if ($fail === '' || $this->ignorableCreateFailure($fail, $row)) {
                continue;
            }
            $sn = $row['order_sn'] ?? '?';
            $msg = trim((string) ($row['fail_message'] ?? $fail));
            $fatals[] = "{$sn}: {$fail}".($msg !== '' && $msg !== $fail ? " — {$msg}" : '');
        }

        if ($fatals !== []) {
            $requestId = trim((string) ($decoded['request_id'] ?? ''));
            $suffix = $requestId !== '' ? " (request_id: {$requestId})" : '';

            throw new \RuntimeException("{$context} — ".implode('; ', $fatals).$suffix);
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function ignorableCreateFailure(string $failError, array $row): bool
    {
        $failErrorLower = strtolower($failError);
        $messageLower = strtolower(trim((string) ($row['fail_message'] ?? '')));

        if (str_contains($failErrorLower, 'duplicat') || str_contains($messageLower, 'duplicat')) {
            return true;
        }

        if ($failErrorLower === self::ERROR_TRACKING_NUMBER_INVALID) {
            return true;
        }

        return in_array($failErrorLower, [
            'logistics.package_can_not_print',
        ], true);
    }

    private function orderStatusMayHaveTracking(string $orderStatus): bool
    {
        return in_array($orderStatus, ['READY_TO_SHIP', 'PROCESSED', 'RETRY_SHIP', 'SHIPPED'], true);
    }

    private function fetchTrackingNumber(int $shopId, string $orderSn, ?string $packageNumber): string
    {
        $query = ['order_sn' => $orderSn];
        $packageNumber = trim((string) $packageNumber);
        if ($packageNumber !== '') {
            $query['package_number'] = $packageNumber;
        }

        $response = $this->shopeeApi->shopApiGet('/api/v2/logistics/get_tracking_number', $query, $shopId);
        $decoded = $this->shopeeApi->decodeShopResponse($response, 'get_tracking_number');
        if ($decoded === null) {
            return '';
        }

        $tracking = trim((string) ($decoded['response']['tracking_number'] ?? ''));

        return $tracking;
    }

    /**
     * Poll get_tracking_number after arrange — Shopee may delay 3PL resi up to ~5 minutes.
     */
    public function waitForTrackingNumber(int $shopId, string $orderSn, ?string $packageNumber = null): string
    {
        $orderSn = trim($orderSn);
        if ($shopId <= 0 || $orderSn === '') {
            return '';
        }

        $packageNumber = trim((string) $packageNumber);
        if ($packageNumber === '') {
            $packageNumber = null;
        }

        $deadline = microtime(true) + $this->trackingWaitMaxSeconds();

        do {
            $tracking = $this->fetchTrackingNumber($shopId, $orderSn, $packageNumber);
            if ($tracking !== '') {
                return $tracking;
            }

            if (microtime(true) >= $deadline) {
                break;
            }

            Sleep::sleep(2);
        } while (microtime(true) < $deadline);

        return '';
    }

    private function trackingWaitMaxSeconds(): int
    {
        $configured = (int) config('services.shopee_admin.awb_tracking_wait_seconds', 120);

        return max(1, min(300, $configured));
    }

    private function documentPollMaxSeconds(bool $preparedDownload = false): int
    {
        if ($preparedDownload) {
            $configured = (int) config('services.shopee_admin.awb_download_poll_seconds', 20);

            return max(1, min(60, $configured));
        }

        $prepare = (int) config('services.shopee_admin.awb_prepare_poll_seconds', 12);
        if ($prepare > 0) {
            return max(1, min(30, $prepare));
        }

        $legacy = (int) config('services.shopee_admin.awb_document_poll_seconds', 0);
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

    /**
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     * @return list<array{order_sn: string, package_number?: string, tracking_number?: string, tracking_verified?: bool}>
     */
    private function refreshVerifiedTrackingOnOrderList(int $shopId, array $orderList): array
    {
        return array_map(function (array $row) use ($shopId) {
            unset($row['tracking_number'], $row['tracking_verified']);
            $pkg = filled($row['package_number'] ?? null) ? trim((string) $row['package_number']) : null;
            if ($pkg === '') {
                $pkg = null;
            }
            $tracking = $this->waitForTrackingNumber($shopId, (string) $row['order_sn'], $pkg);
            if ($tracking !== '') {
                $row['tracking_number'] = $tracking;
                $row['tracking_verified'] = true;
            }

            return $row;
        }, $orderList);
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     * @return list<array{order_sn: string, package_number?: string, tracking_number?: string, tracking_verified?: bool}>
     */
    private function applyFreshTrackingFromApi(int $shopId, array $orderList): array
    {
        return array_map(function (array $row) use ($shopId) {
            unset($row['tracking_number'], $row['tracking_verified']);
            $pkg = filled($row['package_number'] ?? null) ? trim((string) $row['package_number']) : null;
            if ($pkg === '') {
                $pkg = null;
            }
            $tracking = $this->waitForTrackingNumber($shopId, (string) $row['order_sn'], $pkg);
            if ($tracking !== '') {
                $row['tracking_number'] = $tracking;
                $row['tracking_verified'] = true;
            }

            return $row;
        }, $orderList);
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string, tracking_verified?: bool}>  $orderList
     */
    private function orderListHasVerifiedTracking(array $orderList): bool
    {
        foreach ($orderList as $row) {
            if (($row['tracking_verified'] ?? false) && filled($row['tracking_number'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     */
    private function arrangeShipmentsBeforeCreate(int $shopId, array $orderList, bool $force = false): void
    {
        $seen = [];
        foreach ($orderList as $row) {
            $orderSn = trim((string) ($row['order_sn'] ?? ''));
            if ($orderSn === '' || isset($seen[$orderSn])) {
                continue;
            }
            $seen[$orderSn] = true;

            $packageNumber = filled($row['package_number'] ?? null)
                ? trim((string) $row['package_number'])
                : null;
            if ($packageNumber === '') {
                $packageNumber = null;
            }

            if (! $force && ! $this->orderSnNeedsArrangeShipment($shopId, $orderSn)) {
                continue;
            }

            $this->arrangeShipmentForOrder($shopId, $orderSn, $packageNumber);
        }
    }

    private function orderSnNeedsArrangeShipment(int $shopId, string $orderSn): bool
    {
        $detail = $this->shopeeApi->getOrderDetail(
            $orderSn,
            $shopId,
            ShopeeFlexiOrderDetailFields::OPTIONAL,
        );
        $orderRow = $this->firstOrderRow($detail);
        if ($orderRow === null) {
            return true;
        }

        $status = strtoupper(trim((string) ($orderRow['order_status'] ?? '')));

        return in_array($status, self::ORDER_STATUSES_NEED_ARRANGE, true);
    }

    private function arrangeShipmentForOrder(int $shopId, string $orderSn, ?string $packageNumber): void
    {
        $query = ['order_sn' => $orderSn];
        if ($packageNumber !== null) {
            $query['package_number'] = $packageNumber;
        }

        $parameterResponse = $this->shopeeApi->shopApiGet('/api/v2/logistics/get_shipping_parameter', $query, $shopId);
        $parameters = $this->shopeeApi->decodeShopResponse($parameterResponse, 'get_shipping_parameter');
        if ($parameters === null) {
            Log::warning('Shopee arrange shipment skipped — get_shipping_parameter failed', [
                'shop_id' => $shopId,
                'order_sn' => $orderSn,
            ]);

            return;
        }

        $shipBody = $this->buildShipOrderBody($shopId, $orderSn, $packageNumber, $parameters);
        if ($shipBody === null) {
            Log::info('Shopee arrange shipment skipped — no ship_order payload', [
                'shop_id' => $shopId,
                'order_sn' => $orderSn,
            ]);

            return;
        }

        $this->shippingParameterSnapshot->persistForShopeeOrder(
            $orderSn,
            $packageNumber,
            $query,
            $parameters,
            $shipBody,
            'arrange',
        );

        $shipResponse = $this->shopeeApi->shopApiPost('/api/v2/logistics/ship_order', $shipBody, $shopId);
        try {
            $this->decodeLogisticsBatchResponse($shipResponse, 'ship_order');
        } catch (\RuntimeException $e) {
            if ($this->exceptionIsIgnorableShipOrderFailure($e)) {
                Log::info('Shopee ship_order benign failure', [
                    'shop_id' => $shopId,
                    'order_sn' => $orderSn,
                    'message' => $e->getMessage(),
                ]);

                return;
            }

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>|null
     */
    private function buildShipOrderBody(int $shopId, string $orderSn, ?string $packageNumber, array $parameters): ?array
    {
        $hints = $this->pickupHintsForOrderSn($shopId, $orderSn);

        return $this->shipOrderPayloadBuilder->fromShippingParameter(
            $orderSn,
            $packageNumber,
            $parameters,
            $shopId,
            $hints,
        );
    }

    private function pickupHintsForOrderSn(int $shopId, string $orderSn): ?ShopeeShipOrderPickupHints
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return null;
        }

        $orderSn = trim($orderSn);
        if ($orderSn === '') {
            return null;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderSn)
            ->orderByDesc('last_event_at')
            ->first();

        if ($order === null) {
            return null;
        }

        return ShopeeShipOrderPickupHints::fromChannelOrder($order, $shopId);
    }

    private function exceptionSuggestsArrangeShipmentFirst(\RuntimeException $exception): bool
    {
        $haystack = strtolower($exception->getMessage());

        return str_contains($haystack, 'ship the order first')
            || str_contains($haystack, 'ship_order')
            || str_contains($haystack, 'package_should_ship')
            || str_contains($haystack, 'logistics.package_not_ready')
            || str_contains($haystack, self::ERROR_SHOULD_PRINT_FIRST)
            || str_contains($haystack, 'should print first');
    }

    private function exceptionIsIgnorableShipOrderFailure(\RuntimeException $exception): bool
    {
        $haystack = strtolower($exception->getMessage());

        return str_contains($haystack, 'already')
            || str_contains($haystack, 'shipped')
            || str_contains($haystack, 'ready_to_ship');
    }

    /**
     * Batch logistics responses may set top-level error to common.batch_api_all_failed while still
     * returning per-order result_list — decodeShopResponse treats that as a hard failure.
     *
     * @return array<string, mixed>
     */
    private function decodeLogisticsBatchResponse(
        Response $response,
        string $context,
        bool $allowMissingDocumentTask = false,
    ): array {
        if (! $response->successful()) {
            $body = $response->body();
            Log::warning('Shopee logistics API HTTP error', [
                'context' => $context,
                'status' => $response->status(),
                'body' => mb_substr($body, 0, 2000),
            ]);

            throw new \RuntimeException("Shopee {$context} HTTP {$response->status()}.");
        }

        $data = $response->json();
        if (! is_array($data)) {
            throw new \RuntimeException("Shopee {$context} mengembalikan JSON tidak valid.");
        }

        if (isset($data[0]) && is_array($data[0]) && array_key_exists('error', $data[0])) {
            $data = $data[0];
        }

        $error = trim((string) ($data['error'] ?? ''));
        $hasResultList = is_array($data['response']['result_list'] ?? null);

        if ($allowMissingDocumentTask && $error === self::ERROR_SHOULD_PRINT_FIRST) {
            return [
                'error' => '',
                'response' => ['result_list' => is_array($data['response']['result_list'] ?? null)
                    ? $data['response']['result_list']
                    : []],
                'request_id' => $data['request_id'] ?? null,
            ];
        }

        if ($error === '' || ($error === self::BATCH_ALL_FAILED_ERROR && $hasResultList)) {
            return $data;
        }

        $message = trim((string) ($data['message'] ?? ''));
        $detail = $this->formatLogisticsErrorForUser($error, $message);
        $requestId = trim((string) ($data['request_id'] ?? ''));
        if ($requestId !== '') {
            $detail .= " (request_id: {$requestId})";
        }

        Log::warning('Shopee logistics API error', [
            'context' => $context,
            'error' => $error,
            'message' => $message,
            'request_id' => $requestId,
        ]);

        throw new \RuntimeException("Shopee {$context}: {$detail}");
    }

    private function rawResponseIndicatesShouldPrintFirst(mixed $data): bool
    {
        if (! is_array($data)) {
            return false;
        }

        if (isset($data[0]) && is_array($data[0]) && array_key_exists('error', $data[0])) {
            $data = $data[0];
        }

        $error = strtolower(trim((string) ($data['error'] ?? '')));
        $message = strtolower(trim((string) ($data['message'] ?? '')));

        if ($error === strtolower(self::ERROR_SHOULD_PRINT_FIRST)
            || str_contains($message, 'create shipping document first')
            || str_contains($message, 'should print first')) {
            return true;
        }

        return $this->resultListHasShouldPrintFirst($data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resultListHasShouldPrintFirst(array $data): bool
    {
        $results = $data['response']['result_list'] ?? [];
        if (! is_array($results)) {
            return false;
        }

        foreach ($results as $row) {
            if (! is_array($row)) {
                continue;
            }
            $fail = strtolower(trim((string) ($row['fail_error'] ?? '')));
            $message = strtolower(trim((string) ($row['fail_message'] ?? '')));
            if ($fail === strtolower(self::ERROR_SHOULD_PRINT_FIRST)
                || str_contains($message, 'create shipping document first')
                || str_contains($message, 'should print first')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     */
    private function formatTrackingResiHint(array $orderList): string
    {
        $lines = [];
        foreach ($orderList as $row) {
            $sn = trim((string) ($row['order_sn'] ?? ''));
            if ($sn === '') {
                continue;
            }
            $tracking = trim((string) ($row['tracking_number'] ?? ''));
            $lines[] = $tracking !== ''
                ? "{$sn}: resi {$tracking} (dari get_order_detail/get_tracking_number)"
                : "{$sn}: resi tidak ditemukan di Aria";
        }

        if ($lines === []) {
            return '';
        }

        return ' — '.implode('; ', $lines);
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     */
    private function formatTrackingTimeoutRetryHint(array $orderList): string
    {
        foreach ($orderList as $row) {
            if (trim((string) ($row['tracking_number'] ?? '')) !== '') {
                return ' Dokumen mungkin masih diproses Shopee — tunggu 1–2 menit lalu cetak AWB lagi (resi sudah ada).';
            }
        }

        return '';
    }

    private function formatLogisticsErrorForUser(string $error, string $message): string
    {
        $errorLower = strtolower($error);
        $messageLower = strtolower($message);

        if ($error === self::ERROR_SHOULD_PRINT_FIRST
            || str_contains($messageLower, 'create shipping document first')
            || str_contains($messageLower, 'should print first')) {
            return self::ERROR_SHOULD_PRINT_FIRST.' — Belum ada task AWB di Shopee setelah percobaan arrange + create. Pastikan order READY_TO_SHIP/PROCESSED dan punya resi di Seller Center.';
        }

        if (str_contains($errorLower, 'package_should_ship')
            || str_contains($messageLower, 'ship the order first')) {
            return $error.' — Order belum di-arrange (ship_order). Aria mencoba arrange otomatis; jika gagal, atur pengiriman di Shopee Seller Center lalu cetak AWB lagi.';
        }

        return $message !== '' ? "{$error} — {$message}" : $error;
    }

    /**
     * @return array<string, mixed>
     */
    private function oauthPayload(): array
    {
        $value = \App\Models\Setting::getValue(ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG, []);

        return is_array($value) ? $value : [];
    }

    /**
     * @param  list<string>  $orderSns
     * @return list<string>
     */
    private function normalizeOrderSnList(array $orderSns): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($sn) => trim((string) $sn),
            $orderSns,
        ), fn ($sn) => $sn !== '')));
    }

    private function assertShopAuthorized(int $shopId): void
    {
        if ($shopId <= 0) {
            throw new \InvalidArgumentException('shop_id tidak valid.');
        }

        if (! $this->shopeeApi->hasShopAuthorizationFor($shopId)) {
            throw new \RuntimeException("Shop {$shopId} belum diotorisasi (Shopee Admin OAuth).");
        }
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     */
    private function persistResolvedTrackingForOrderList(array $orderList): void
    {
        $map = $this->orderTrackingPersist->trackingByOrderSnFromOrderList($orderList);
        $this->orderTrackingPersist->persistForShopChannel(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, $map);
    }

    /**
     * @param  array<string, mixed>  $orderRow
     */
    private function persistShopeeLogisticsFromOrderRow(string $orderSn, array $orderRow): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        $orderSn = trim($orderSn);
        if ($orderSn === '') {
            return;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderSn)
            ->orderByDesc('last_event_at')
            ->first();

        if ($order === null) {
            return;
        }

        $this->channelOrderWarehousePersist->persistShopeeAwbLogisticsMetadataFromOrderRow($order, $orderRow);
    }

    /**
     * @param  list<string>  $orderSns
     * @return list<array{order_sn: string, package_number?: string, tracking_number?: string}>
     */
    private function buildOrderListForOrderSns(int $shopId, array $orderSns, bool $lightweight = false): array
    {
        if ($lightweight) {
            return array_map(
                static fn (string $orderSn) => ['order_sn' => $orderSn],
                $orderSns,
            );
        }

        $orderList = [];
        foreach ($orderSns as $orderSn) {
            foreach ($this->resolveOrderPackageEntries($shopId, $orderSn) as $entry) {
                $orderList[] = $entry;
            }
        }

        return $orderList;
    }

    /**
     * @param  array{order_sn: string, package_number?: string, shipping_document_type?: string, tracking_number?: string}  $row
     */
    private function documentTypeForRow(array $row): string
    {
        $type = trim((string) ($row['shipping_document_type'] ?? ''));

        return $type !== '' ? $type : $this->documentTypeResolver->defaultType();
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, shipping_document_type?: string, tracking_number?: string}>  $orderList
     * @return list<array{order_sn: string, package_number?: string, shipping_document_type?: string, tracking_number?: string}>
     */
    private function ensureOrderListHasDocumentTypes(int $shopId, array $orderList): array
    {
        foreach ($orderList as $row) {
            if (trim((string) ($row['shipping_document_type'] ?? '')) === '') {
                return $this->enrichOrderListWithDocumentTypes($shopId, $orderList);
            }
        }

        return $orderList;
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string, shipping_document_type?: string}>  $orderList
     * @return list<array{order_sn: string, package_number?: string, tracking_number?: string, shipping_document_type?: string}>
     */
    private function enrichOrderListWithDocumentTypes(int $shopId, array $orderList): array
    {
        $typesByKey = $this->fetchResolvedDocumentTypes($shopId, $orderList);

        return array_map(function (array $row) use ($typesByKey) {
            $key = $this->resultKey($row['order_sn'], $row['package_number'] ?? null);
            $row['shipping_document_type'] = $typesByKey[$key] ?? $this->documentTypeResolver->defaultType();

            return $row;
        }, $orderList);
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string}>  $orderList
     * @return array<string, string>
     */
    private function fetchResolvedDocumentTypes(int $shopId, array $orderList): array
    {
        if ($orderList === []) {
            return [];
        }

        $payload = [
            'order_list' => array_map(function (array $row) {
                $item = ['order_sn' => $row['order_sn']];
                if (filled($row['package_number'] ?? null)) {
                    $item['package_number'] = (string) $row['package_number'];
                }

                return $item;
            }, $orderList),
        ];

        try {
            $response = $this->shopeeApi->shopApiPost(
                '/api/v2/logistics/get_shipping_document_parameter',
                $payload,
                $shopId,
            );
            $decoded = $this->decodeLogisticsBatchResponse($response, 'get_shipping_document_parameter');
        } catch (\Throwable $e) {
            Log::warning('Shopee get_shipping_document_parameter failed — using config default', [
                'shop_id' => $shopId,
                'message' => $e->getMessage(),
            ]);

            return [];
        }

        $map = [];
        $results = $decoded['response']['result_list'] ?? [];
        if (! is_array($results)) {
            return [];
        }

        foreach ($results as $row) {
            if (! is_array($row)) {
                continue;
            }
            $sn = trim((string) ($row['order_sn'] ?? ''));
            if ($sn === '') {
                continue;
            }
            $pkg = trim((string) ($row['package_number'] ?? ''));
            $key = $this->resultKey($sn, $pkg !== '' ? $pkg : null);
            $map[$key] = $this->documentTypeResolver->pickFromParameterRow($row);
        }

        return $map;
    }

    /**
     * @param  list<string>  $binaries
     */
    private function concatenatePdfBinaries(array $binaries, bool $minimalTransform = false): string
    {
        if ($binaries === []) {
            throw new \RuntimeException('Gagal menggabungkan AWB — tidak ada file PDF.');
        }

        if (count($binaries) === 1) {
            return $binaries[0];
        }

        $prepared = [];
        foreach ($binaries as $index => $binary) {
            if (! str_starts_with($binary, '%PDF')) {
                throw new \RuntimeException(
                    'Gagal menggabungkan AWB — file PDF ke-'.($index + 1).' tidak valid.',
                );
            }
            $prepared[] = $this->awbPdfPortraitNormalizer->normalize($binary, $minimalTransform);
        }

        try {
            $out = new ShopeeAwbPortraitPdf('P', 'mm');
            $out->SetAutoPageBreak(false);
            $pagesWritten = 0;

            foreach ($prepared as $binary) {
                $pageCount = $out->setSourceFile(StreamReader::createByString($binary));
                for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
                    $tpl = $out->importPage($pageNo);
                    $size = $out->getTemplateSize($tpl);
                    $orientation = $size['orientation'] ?? 'P';
                    $width = (float) $size['width'];
                    $height = (float) $size['height'];
                    $out->AddPage($orientation, [$width, $height]);
                    $out->useImportedPage($tpl, 0, 0, $width, $height);
                    $pagesWritten++;
                }
            }

            if ($pagesWritten < 1) {
                throw new \RuntimeException('Gagal menggabungkan AWB — tidak ada halaman yang dapat dibaca.');
            }

            return $out->Output('S');
        } catch (\RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::warning('Shopee AWB PDF merge failed', [
                'message' => $e->getMessage(),
            ]);

            throw new \RuntimeException(
                'Gagal menggabungkan beberapa label AWB menjadi satu PDF. Coba unduh lagi atau pilih order lebih sedikit.',
                0,
                $e,
            );
        }
    }
}
