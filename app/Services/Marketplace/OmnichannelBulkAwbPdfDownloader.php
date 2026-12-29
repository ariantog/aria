<?php

namespace App\Services\Marketplace;

use App\Services\Shopee\ShopeeShippingDocumentService;
use App\Services\TikTokShop\TikTokShopShippingDocumentService;

/**
 * Bulk AWB download with courier-aware batching and optional on-disk cache.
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
                    $cached = $this->awbStorage->readFresh($channel, $orderRef);
                    if ($cached !== null) {
                        $output[] = $cached;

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
                if ($this->awbStorage->readFresh($channel, $orderRef) === null) {
                    $missing[] = $orderRef;
                }
            }

            if ($missing !== []) {
                $pdfs = $downloadBatch($courierBatch);
                if ($pdfs === []) {
                    throw new \RuntimeException('Gagal mengunduh dokumen pengiriman — tidak ada PDF.');
                }
                if (count($pdfs) === 1) {
                    foreach ($courierBatch as $orderRef) {
                        $this->awbStorage->store($channel, $orderRef, $pdfs[0]);
                    }
                } elseif (count($pdfs) === count($courierBatch)) {
                    foreach ($courierBatch as $index => $orderRef) {
                        $this->awbStorage->store($channel, $orderRef, $pdfs[$index]);
                    }
                } else {
                    foreach ($courierBatch as $orderRef) {
                        $this->awbStorage->store($channel, $orderRef, $pdfs[0]);
                    }
                }
                foreach ($pdfs as $pdf) {
                    $output[] = $pdf;
                }

                continue;
            }

            $cached = $this->awbStorage->readFresh($channel, $courierBatch[0]);
            if ($cached !== null) {
                $output[] = $cached;
            }
        }

        if ($output === []) {
            throw new \RuntimeException('Gagal mengunduh dokumen pengiriman — tidak ada PDF.');
        }

        return $output;
    }
}