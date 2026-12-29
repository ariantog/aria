<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Services\Shopee\ShopeeShippingDocumentService;
use App\Services\TikTokShop\TikTokShopShippingDocumentService;
use Illuminate\Support\Facades\Log;

/**
 * Bulk AWB download with courier-aware batching and on-disk stored AWB PDFs.
 */
class OmnichannelBulkAwbPdfDownloader
{
    public function __construct(
        private readonly OmnichannelAwbPdfStorage $awbStorage,
        private readonly MarketplaceChannelOrderAwbCourierPartition $courierPartition,
    ) {}

    /**
     * @param  list<string>  $orderSns
     * @return list<string> PDF binaries to stream (one per courier batch or per-order when couriers differ)
     */
    public function downloadShopeePdfsForShop(
        ShopeeShippingDocumentService $shopeeAwb,
        int $shopId,
        array $orderSns,
        bool $assumeDocumentsPrepared = true,
    ): array {
        return $this->downloadChannelPdfsForShop(
            $this->courierPartition->shopeeChannel(),
            $orderSns,
            function (array $refs) use ($shopeeAwb, $shopId, $assumeDocumentsPrepared): array {
                return $shopeeAwb->downloadPdfBatchesForShop($shopId, $refs, $assumeDocumentsPrepared);
            },
        );
    }

    /**
     * @param  list<string>  $orderIds
     * @return list<string>
     */
    public function downloadTikTokPdfsForShop(
        TikTokShopShippingDocumentService $tiktokAwb,
        string $shopCipher,
        array $orderIds,
        bool $assumeDocumentsPrepared = true,
    ): array {
        return $this->downloadChannelPdfsForShop(
            $this->courierPartition->tiktokChannel(),
            $orderIds,
            function (array $refs) use ($tiktokAwb, $shopCipher, $assumeDocumentsPrepared): array {
                return $tiktokAwb->downloadPdfBatchesForShop($shopCipher, $refs, $assumeDocumentsPrepared);
            },
        );
    }

    /**
     * @param  list<string>  $orderRefs
     * @param  callable(list<string>): list<string>  $downloadBatch
     * @return list<string>
     */
    private function downloadChannelPdfsForShop(string $channel, array $orderRefs, callable $downloadBatch): array
    {
        $orderRefs = array_values(array_unique(array_map(
            static fn ($ref) => trim((string) $ref),
            $orderRefs,
        )));
        $orderRefs = array_values(array_filter($orderRefs, static fn ($ref) => $ref !== ''));
        if ($orderRefs === []) {
            return [];
        }

        $courierBatches = $this->courierPartition->partitionOrderRefs($channel, $orderRefs);
        $multiCourier = count($courierBatches) > 1;

        $output = [];
        foreach ($courierBatches as $courierBatch) {
            if ($multiCourier) {
                foreach ($courierBatch as $orderRef) {
                    $stored = $this->awbStorage->readStoredIfPresent($channel, $orderRef);
                    if ($stored !== null) {
                        $output[] = $stored;

                        continue;
                    }
                    $pdfs = $downloadBatch([$orderRef]);
                    $pdf = $pdfs[0] ?? null;
                    if ($pdf === null || $pdf === '') {
                        throw new \RuntimeException('Gagal mengunduh AWB untuk '.$orderRef.'.');
                    }
                    $this->awbStorage->store($channel, $orderRef, $pdf);
                    $output[] = $pdf;
                }

                continue;
            }

            $missing = [];
            foreach ($courierBatch as $orderRef) {
                if ($this->awbStorage->readStoredIfPresent($channel, $orderRef) === null) {
                    $missing[] = $orderRef;
                }
            }

            if ($missing !== []) {
                $pdfs = $downloadBatch($courierBatch);
                if ($pdfs === []) {
                    throw new \RuntimeException('Gagal mengunduh dokumen pengiriman — tidak ada PDF.');
                }
                $this->storeBatchPdfs($channel, $courierBatch, $pdfs);
                foreach ($pdfs as $pdf) {
                    $output[] = $pdf;
                }

                continue;
            }

            $seenFingerprints = [];
            foreach ($courierBatch as $orderRef) {
                $stored = $this->awbStorage->readStoredIfPresent($channel, $orderRef);
                if ($stored === null) {
                    throw new \RuntimeException('AWB tersimpan tidak ditemukan untuk '.$orderRef.'.');
                }
                $fingerprint = md5($stored);
                if (isset($seenFingerprints[$fingerprint])) {
                    continue;
                }
                $seenFingerprints[$fingerprint] = true;
                $output[] = $stored;
            }
        }

        if ($output === []) {
            throw new \RuntimeException('Gagal mengunduh dokumen pengiriman — tidak ada PDF.');
        }

        return $output;
    }

    /**
     * After Minta AWB: pull PDFs from the marketplace API and persist for later Unduh.
     *
     * @param  list<string>  $orderRefs
     */
    public function prefetchShopeeStorageAfterPrepare(
        ShopeeShippingDocumentService $shopeeAwb,
        int $shopId,
        array $orderRefs,
        ?float $wallClockDeadline = null,
    ): void {
        $this->prefetchChannelStorageAfterPrepare(
            $this->courierPartition->shopeeChannel(),
            $orderRefs,
            $wallClockDeadline,
            function (array $refs) use ($shopeeAwb, $shopId): array {
                return $shopeeAwb->downloadPdfBatchesForShop($shopId, $refs, assumeDocumentsPrepared: true);
            },
        );
    }

    /**
     * @param  list<string>  $orderRefs
     */
    public function prefetchTikTokStorageAfterPrepare(
        TikTokShopShippingDocumentService $tiktokAwb,
        string $shopCipher,
        array $orderRefs,
        ?float $wallClockDeadline = null,
    ): void {
        $this->prefetchChannelStorageAfterPrepare(
            $this->courierPartition->tiktokChannel(),
            $orderRefs,
            $wallClockDeadline,
            function (array $refs) use ($tiktokAwb, $shopCipher): array {
                return $tiktokAwb->downloadPdfBatchesForShop($shopCipher, $refs, assumeDocumentsPrepared: true);
            },
        );
    }

    public function refreshStoredAwbForOrder(
        string $storageChannel,
        string $orderRef,
        ShopeeShippingDocumentService $shopeeAwb,
        TikTokShopShippingDocumentService $tiktokAwb,
    ): void {
        $storageChannel = strtolower(trim($storageChannel));
        $orderRef = trim($orderRef);
        if ($orderRef === '') {
            throw new \InvalidArgumentException('Order ref kosong.');
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            throw new \RuntimeException('Order channel tidak ditemukan.');
        }

        if (blank($order->awb_document_ready_at ?? null)) {
            throw new \RuntimeException('AWB belum siap — gunakan Minta AWB terlebih dahulu.');
        }

        $this->awbStorage->forget($storageChannel, $orderRef);

        if ($storageChannel === $this->courierPartition->shopeeChannel()) {
            $shopId = $shopeeAwb->resolveShopId($order->shop_ref);
            if ($shopId === null) {
                throw new \RuntimeException('Shop Shopee tidak dikenali.');
            }
            $pdfs = $shopeeAwb->downloadPdfBatchesForShop($shopId, [$orderRef], assumeDocumentsPrepared: true);
            $pdf = $pdfs[0] ?? null;
            if ($pdf === null || $pdf === '') {
                throw new \RuntimeException('Gagal memuat ulang AWB dari Shopee.');
            }
            $this->awbStorage->store($storageChannel, $orderRef, $pdf);

            return;
        }

        if ($storageChannel === $this->courierPartition->tiktokChannel()) {
            $cipher = $tiktokAwb->resolveShopCipher($order->shop_ref);
            if ($cipher === null) {
                throw new \RuntimeException('Shop TikTok tidak dikenali.');
            }
            $pdfs = $tiktokAwb->downloadPdfBatchesForShop($cipher, [$orderRef], assumeDocumentsPrepared: true);
            $pdf = $pdfs[0] ?? null;
            if ($pdf === null || $pdf === '') {
                throw new \RuntimeException('Gagal memuat ulang AWB dari TikTok.');
            }
            $this->awbStorage->store($storageChannel, $orderRef, $pdf);

            return;
        }

        throw new \RuntimeException('Channel tidak mendukung muat ulang AWB.');
    }

    /**
     * @param  list<string>  $orderRefs
     * @param  callable(list<string>): list<string>  $downloadBatch
     */
    private function prefetchChannelStorageAfterPrepare(
        string $channel,
        array $orderRefs,
        ?float $wallClockDeadline,
        callable $downloadBatch,
    ): void {
        $orderRefs = array_values(array_unique(array_map(
            static fn ($ref) => trim((string) $ref),
            $orderRefs,
        )));
        $orderRefs = array_values(array_filter($orderRefs, static fn ($ref) => $ref !== ''));
        if ($orderRefs === []) {
            return;
        }

        $courierBatches = $this->courierPartition->partitionOrderRefs($channel, $orderRefs);
        $multiCourier = count($courierBatches) > 1;

        foreach ($courierBatches as $courierBatch) {
            if ($this->pastWallClockDeadline($wallClockDeadline)) {
                return;
            }

            try {
                if ($multiCourier) {
                    foreach ($courierBatch as $orderRef) {
                        if ($this->pastWallClockDeadline($wallClockDeadline)) {
                            return;
                        }
                        $pdfs = $downloadBatch([$orderRef]);
                        $this->storeBatchPdfs($channel, [$orderRef], $pdfs);
                    }

                    continue;
                }

                $pdfs = $downloadBatch($courierBatch);
                $this->storeBatchPdfs($channel, $courierBatch, $pdfs);
            } catch (\Throwable $e) {
                Log::warning('Omnichannel AWB prefetch after prepare failed', [
                    'channel' => $channel,
                    'order_refs' => $courierBatch,
                    'message' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * @param  list<string>  $orderRefs
     * @param  list<string>  $pdfs
     */
    private function storeBatchPdfs(string $channel, array $orderRefs, array $pdfs): void
    {
        if ($pdfs === []) {
            return;
        }

        if (count($pdfs) === 1) {
            foreach ($orderRefs as $orderRef) {
                $this->awbStorage->store($channel, $orderRef, $pdfs[0]);
            }

            return;
        }

        if (count($pdfs) === count($orderRefs)) {
            foreach ($orderRefs as $index => $orderRef) {
                $this->awbStorage->store($channel, $orderRef, $pdfs[$index]);
            }

            return;
        }

        foreach ($orderRefs as $orderRef) {
            $this->awbStorage->store($channel, $orderRef, $pdfs[0]);
        }
    }

    private function pastWallClockDeadline(?float $wallClockDeadline): bool
    {
        return $wallClockDeadline !== null && microtime(true) >= $wallClockDeadline;
    }
}