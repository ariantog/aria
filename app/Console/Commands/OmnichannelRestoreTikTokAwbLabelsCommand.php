<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceShippingAgentResolver;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelAwbPdfStorage;
use App\Services\Marketplace\TikTokIntegratedAwbPdfBuilder;
use App\Services\TikTokShop\TikTokShopShippingDocumentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Finds stored TikTok / Tokopedia AWBs that are Aria's own page (no barcode) and puts TikTok's label back.
 */
class OmnichannelRestoreTikTokAwbLabelsCommand extends Command
{
    protected $signature = 'omnichannel:restore-tiktok-awb-labels
                            {--order-ref= : Satu order_ref TikTok / Tokopedia}
                            {--limit=500 : Maks AWB tersimpan yang diperiksa}
                            {--execute : Unduh ulang label asli TikTok (tanpa ini hanya daftar)}';

    protected $description = 'Cari AWB TikTok/Tokopedia tersimpan yang berupa halaman buatan Aria (tanpa barcode) dan ganti dengan label asli TikTok';

    public function handle(
        OmnichannelAwbPdfStorage $storage,
        TikTokShopShippingDocumentService $tiktokAwb,
        MarketplaceShippingAgentResolver $shippingAgentResolver,
    ): int {
        if (! Schema::hasTable('marketplace_channel_orders')
            || ! Schema::hasColumn('marketplace_channel_orders', 'awb_stored_at')) {
            $this->warn('Kolom AWB tersimpan belum ada — jalankan migrasi marketplace_channel_orders.');

            return self::FAILURE;
        }

        $channel = MarketplaceWebhookRecorder::CHANNEL_TIKTOK;
        $execute = (bool) $this->option('execute');
        $orderRef = trim((string) $this->option('order-ref'));

        $orders = MarketplaceChannelOrder::query()
            ->where('channel', $channel)
            ->whereNotNull('awb_stored_at')
            ->when($orderRef !== '', fn ($query) => $query->where('order_ref', $orderRef))
            ->orderByDesc('awb_stored_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

        $rows = [];
        $counts = ['restored' => 0, 'removed' => 0, 'instant' => 0, 'found' => 0];

        foreach ($orders as $order) {
            $ref = (string) $order->order_ref;
            $stored = $storage->readStoredIfPresent($channel, $ref);
            if ($stored === null || ! TikTokIntegratedAwbPdfBuilder::isAriaDrawnPage($stored)) {
                continue;
            }

            $courier = trim((string) ($order->shipping_agent ?? ''));
            $base = [$ref, $courier !== '' ? $courier : '-', (string) $order->awb_stored_at, $order->awb_printed_at ? 'ya' : 'belum'];

            if ($shippingAgentResolver->isInstantOrSameDay($courier)) {
                $counts['instant']++;
                $rows[] = [...$base, 'kurir instant — halaman Aria memang dipakai'];

                continue;
            }

            $counts['found']++;
            if (! $execute) {
                $rows[] = [...$base, 'tanpa barcode — akan diunduh ulang'];

                continue;
            }

            $rows[] = [...$base, $this->restore($storage, $tiktokAwb, $order, $counts)];
        }

        if ($rows === []) {
            $this->info('Tidak ada AWB TikTok/Tokopedia tersimpan yang berupa halaman buatan Aria ('.$orders->count().' diperiksa).');

            return self::SUCCESS;
        }

        $this->table(['Order', 'Kurir', 'Disimpan', 'Sudah dicetak', 'Hasil'], $rows);

        if (! $execute) {
            $this->info("Dry run — {$counts['found']} AWB tanpa barcode ({$counts['instant']} kurir instant dilewati). Jalankan lagi dengan --execute.");

            return self::SUCCESS;
        }

        $this->info("Selesai — label asli dipulihkan: {$counts['restored']}, halaman tanpa barcode dihapus: {$counts['removed']}, kurir instant dilewati: {$counts['instant']}.");
        if ($counts['removed'] > 0) {
            $this->warn('Untuk order yang halamannya dihapus: buka order lalu klik "Muat ulang AWB", atau cetak dari TikTok Seller Center.');
        }

        return self::SUCCESS;
    }

    /**
     * @param  array{restored: int, removed: int, instant: int, found: int}  $counts
     */
    private function restore(
        OmnichannelAwbPdfStorage $storage,
        TikTokShopShippingDocumentService $tiktokAwb,
        MarketplaceChannelOrder $order,
        array &$counts,
    ): string {
        $channel = MarketplaceWebhookRecorder::CHANNEL_TIKTOK;
        $ref = (string) $order->order_ref;

        try {
            $cipher = $tiktokAwb->resolveShopCipher($order->shop_ref);
            if ($cipher === null) {
                throw new \RuntimeException('Shop TikTok tidak dikenali.');
            }

            $pdf = $tiktokAwb->downloadPdfBatchesForShop($cipher, [$ref], assumeDocumentsPrepared: true)[0] ?? '';
            if ($pdf === '') {
                throw new \RuntimeException('TikTok tidak mengembalikan label.');
            }
        } catch (\Throwable $e) {
            // A page without a barcode must not stay available for Unduh.
            $storage->forget($channel, $ref);
            $counts['removed']++;

            return 'label TikTok belum ada, halaman dihapus: '.mb_substr($e->getMessage(), 0, 120);
        }

        if (TikTokIntegratedAwbPdfBuilder::isAriaDrawnPage($pdf)) {
            $counts['instant']++;

            return 'kurir instant — halaman Aria memang dipakai';
        }

        $storage->store($channel, $ref, $pdf);
        $counts['restored']++;

        return 'label asli TikTok tersimpan';
    }
}
