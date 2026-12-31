<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\Support\OmnichannelAwbUnduhException;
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
        private readonly OmnichannelAwbPdfMerger $pdfMerger,
    ) {}

    /**
     * Unduh AWB: load stored PDF bytes in selection order and merge (no marketplace download API).
     *
     * @param  list<array{storage_channel: string, order_ref: string}>  $orderedRows
     * @return array{merged: string|null, separate: list<array{order_refs: list<string>, pdf: string}>, library_missing: bool}
     */
    public function mergedStoredPdfsForUnduh(array $orderedRows): array
    {
        $labels = [];
        $missing = [];
        foreach ($orderedRows as $row) {
            $stored = $this->awbStorage->readStoredIfPresent($row['storage_channel'], $row['order_ref']);
            if ($stored === null) {
                $missing[] = $row;

                continue;
            }
            $labels[] = [...$row, 'pdf' => $stored];
        }

        if ($missing !== []) {
            throw new OmnichannelAwbUnduhException(
                'AWB belum tersimpan untuk '.implode(', ', array_column($missing, 'order_ref'))
                .' — gunakan Minta AWB terlebih dahulu.',
                $missing,
            );
        }

        if (count($labels) === 1) {
            return ['merged' => $labels[0]['pdf'], 'separate' => [], 'library_missing' => false];
        }

        return $this->pdfMerger->merge($labels);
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

    /**
     * @param  list<string>  $orderRefs
     * @return list<string> refs without a usable stored label
     */
    public function refsWithoutStoredAwb(string $channel, array $orderRefs): array
    {
        return array_values(array_filter(
            $orderRefs,
            fn (string $orderRef): bool => $this->awbStorage->readStoredIfPresent($channel, $orderRef) === null,
        ));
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
     * Downloads and stores one label per order: a batch PDF must never be stored under several orders.
     *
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

            foreach ($courierBatch as $orderRef) {
                if ($multiCourier && $this->pastWallClockDeadline($wallClockDeadline)) {
                    return;
                }

                try {
                    $pdf = $downloadBatch([$orderRef])[0] ?? '';
                    if ($pdf === '') {
                        throw new \RuntimeException('Gagal mengunduh AWB untuk '.$orderRef.'.');
                    }
                    $this->awbStorage->store($channel, $orderRef, $pdf);
                } catch (\Throwable $e) {
                    Log::warning('Omnichannel AWB prefetch after prepare failed', [
                        'channel' => $channel,
                        'order_ref' => $orderRef,
                        'message' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    private function pastWallClockDeadline(?float $wallClockDeadline): bool
    {
        return $wallClockDeadline !== null && microtime(true) >= $wallClockDeadline;
    }
}
