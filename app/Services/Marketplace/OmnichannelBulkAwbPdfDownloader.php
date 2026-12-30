<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Services\Shopee\ShopeeShippingDocumentService;
use App\Services\Shopee\Support\ShopeeAwbPortraitPdf;
use App\Services\TikTokShop\TikTokShopShippingDocumentService;
use Illuminate\Support\Facades\Log;
use setasign\Fpdi\PdfParser\StreamReader;

/**
 * Offline AWB storage (Minta prefetch) and Unduh merge — Unduh does not call marketplace batch download APIs.
 */
class OmnichannelBulkAwbPdfDownloader
{
    public function __construct(
        private readonly OmnichannelAwbPdfStorage $awbStorage,
        private readonly MarketplaceChannelOrderAwbCourierPartition $courierPartition,
        private readonly ShopeeShippingDocumentService $awbPdfMerger,
    ) {}

    /**
     * Unduh AWB: load stored PDFs for the selected rows (selection order) and merge into one file.
     *
     * @param  list<array{channel: string, order_ref: string}>  $orderedRows
     */
    public function mergedStoredPdfsForUnduh(array $orderedRows): string
    {
        $pdfs = [];
        foreach ($orderedRows as $row) {
            $channel = strtolower(trim((string) ($row['channel'] ?? '')));
            $orderRef = trim((string) ($row['order_ref'] ?? ''));
            if ($channel === '' || $orderRef === '') {
                continue;
            }

            $stored = $this->awbStorage->readStoredIfPresent($channel, $orderRef);
            if ($stored === null || $stored === '') {
                throw new \RuntimeException(
                    'AWB belum tersimpan untuk '.$orderRef.' — gunakan Minta AWB terlebih dahulu.',
                );
            }
            $pdfs[] = $stored;
        }

        if ($pdfs === []) {
            throw new \RuntimeException('Tidak ada AWB tersimpan untuk diunduh.');
        }

        if (count($pdfs) === 1) {
            return $pdfs[0];
        }

        $merged = $this->mergePdfListForUnduh($pdfs);

        return $merged[0];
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
                        $this->storeBatchPdfs($channel, [$orderRef], $pdfs, $downloadBatch);
                    }

                    continue;
                }

                $pdfs = $downloadBatch($courierBatch);
                $this->storeBatchPdfs($channel, $courierBatch, $pdfs, $downloadBatch);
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
     * @param  callable(list<string>): list<string>  $downloadBatch
     */
    private function storeBatchPdfs(string $channel, array $orderRefs, array $pdfs, callable $downloadBatch): void
    {
        if ($pdfs === []) {
            return;
        }

        if (count($pdfs) === count($orderRefs)) {
            foreach ($orderRefs as $index => $orderRef) {
                $this->awbStorage->store($channel, $orderRef, $pdfs[$index]);
            }

            return;
        }

        if (count($pdfs) === 1 && count($orderRefs) > 1) {
            $pages = $this->pdfPageCount($pdfs[0]);
            if ($pages >= count($orderRefs)) {
                foreach ($orderRefs as $orderRef) {
                    $this->awbStorage->store($channel, $orderRef, $pdfs[0]);
                }

                return;
            }
        }

        $this->storePdfsPerOrderRef($channel, $orderRefs, $downloadBatch);
    }

    /**
     * @param  list<string>  $orderRefs
     * @param  callable(list<string>): list<string>  $downloadBatch
     */
    private function storePdfsPerOrderRef(string $channel, array $orderRefs, callable $downloadBatch): void
    {
        foreach ($orderRefs as $orderRef) {
            $pdfs = $downloadBatch([$orderRef]);
            $pdf = $pdfs[0] ?? null;
            if ($pdf === null || $pdf === '') {
                throw new \RuntimeException('Gagal mengunduh AWB untuk '.$orderRef.'.');
            }
            $this->awbStorage->store($channel, $orderRef, $pdf);
        }
    }

    /**
     * @param  list<string>  $pdfs
     * @return list<string>
     */
    private function mergePdfListForUnduh(array $pdfs): array
    {
        $pdfs = array_values(array_filter($pdfs, static fn (string $pdf) => $pdf !== ''));
        if (count($pdfs) <= 1) {
            return $pdfs;
        }

        $merged = $this->awbPdfMerger->mergePdfBatchList($pdfs);
        if (count($merged) === 1) {
            return $merged;
        }

        throw new \RuntimeException(
            'Gagal menggabungkan beberapa label AWB menjadi satu PDF. Coba unduh lagi atau pilih order lebih sedikit.',
        );
    }

    private function pdfPageCount(string $pdfBinary): int
    {
        try {
            $reader = new ShopeeAwbPortraitPdf;
            $pages = $reader->setSourceFile(StreamReader::createByString($pdfBinary));

            return max(0, (int) $pages);
        } catch (\Throwable) {
            return 0;
        }
    }

    private function pastWallClockDeadline(?float $wallClockDeadline): bool
    {
        return $wallClockDeadline !== null && microtime(true) >= $wallClockDeadline;
    }
}