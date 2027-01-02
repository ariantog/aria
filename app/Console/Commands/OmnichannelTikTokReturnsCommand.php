<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWebhookEvent;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelReturnQueueReconciler;
use App\Services\Marketplace\TikTokOrderReturnNotices;
use App\Services\Marketplace\TikTokPostShipReturnDetector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class OmnichannelTikTokReturnsCommand extends Command
{
    protected $signature = 'omnichannel:tiktok-returns
                            {--order=* : Only these order numbers}
                            {--execute : Store the returns so the orders appear on the Returns page (without this the command only lists)}';

    protected $description = 'List the TikTok Shop / Tokopedia returns found in stored return notices (webhook type 12, last 90 days) and what Aria shows for each; --execute stores them. No SELL, RETURN or stock is changed.';

    public function handle(
        TikTokOrderReturnNotices $notices,
        OmnichannelReturnQueueReconciler $reconciler,
        TikTokPostShipReturnDetector $detector,
    ): int {
        if (! Schema::hasTable('marketplace_webhook_events')) {
            $this->error('Tabel marketplace_webhook_events belum ada.');

            return self::FAILURE;
        }

        $execute = (bool) $this->option('execute');
        if ($execute && ! $notices->tableReady()) {
            $this->error('Tabel marketplace_order_returns belum ada — jalankan migration 2027_01_02_100000_install_marketplace_order_returns_table.php dulu.');

            return self::FAILURE;
        }

        $refs = array_values(array_filter(array_map('trim', (array) $this->option('order'))));

        $orderRefs = MarketplaceWebhookEvent::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('event_type', (string) TikTokOrderReturnNotices::WEBHOOK_TYPE)
            ->whereNotNull('order_ref')
            ->when($refs !== [], fn ($q) => $q->whereIn('order_ref', $refs))
            ->distinct()
            ->orderBy('order_ref')
            ->pluck('order_ref')
            ->map(static fn ($ref): string => trim((string) $ref))
            ->filter(static fn (string $ref): bool => $ref !== '')
            ->values();

        $rows = [];
        $counts = ['listed' => 0, 'handled' => 0, 'skipped' => 0, 'no_goods' => 0, 'other' => 0];

        foreach ($orderRefs as $orderRef) {
            $returns = $notices->foldStoredNotices($orderRef);
            if ($returns === []) {
                continue;
            }

            if ($execute) {
                $notices->syncOrderFromStoredNotices($orderRef);
            }

            $order = MarketplaceChannelOrder::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                ->where('order_ref', $orderRef)
                ->first();

            foreach ($returns as $return) {
                [$bucket, $aria] = $this->ariaState($order, $return, $reconciler, $detector);
                $counts[$bucket]++;

                $rows[] = [
                    $orderRef,
                    TikTokOrderReturnNotices::typeLabel($return['type']) ?? '—',
                    TikTokOrderReturnNotices::statusLabel($return['status']),
                    $return['at']?->format('Y-m-d H:i') ?? '—',
                    $aria,
                ];
            }
        }

        $this->line(sprintf(
            '%s — retur: %d · masuk Menunggu verifikasi: %d · sudah ditangani: %d · di-skip: %d · tanpa barang kembali: %d · lainnya: %d',
            $execute ? 'EXECUTE (retur disimpan)' : 'DRY RUN (belum disimpan)',
            count($rows),
            $counts['listed'],
            $counts['handled'],
            $counts['skipped'],
            $counts['no_goods'],
            $counts['other'],
        ));

        if ($rows !== []) {
            $this->table(['Order', 'Jenis', 'Status di TikTok', 'Update', 'Di Aria'], $rows);
        }

        return self::SUCCESS;
    }

    /**
     * @param  array{status: ?string, type: ?string}  $return
     * @return array{0: string, 1: string} [count bucket, text]
     */
    private function ariaState(
        ?MarketplaceChannelOrder $order,
        array $return,
        OmnichannelReturnQueueReconciler $reconciler,
        TikTokPostShipReturnDetector $detector,
    ): array {
        if ($order === null) {
            return ['other', 'Order tidak ada di Aria'];
        }

        $postedId = (int) ($order->posted_return_transaction_id ?? 0);
        if ($postedId > 0) {
            return ['handled', 'RETURN #'.$postedId.' sudah diposting'];
        }

        $existingId = $reconciler->detectExistingReturnTransactionId($order);
        if ($existingId !== null) {
            return ['handled', 'RETURN #'.$existingId.' sudah ada — klik "Tandai sudah diposting" di Returns'];
        }

        if (! TikTokOrderReturnNotices::bringsGoodsBack($return['type'], $return['status'])) {
            return ['no_goods', TikTokOrderReturnNotices::closedWithoutParcel($return['status'])
                ? 'Tidak masuk daftar: retur dibatalkan / ditolak'
                : 'Tidak masuk daftar: refund tanpa retur barang'];
        }

        if ($order->return_dismissed_at !== null) {
            return ['skipped', 'Di-skip '.$order->return_dismissed_at->format('Y-m-d').' — klik "Batalkan skip" di Returns bila barang datang'];
        }

        if (! $detector->headerStatusAllowsStoredReturnSignal((string) $order->order_status)) {
            return ['other', 'Status order '.($order->order_status ?: '—').' — ikut aturan order batal'];
        }

        $sell = $reconciler->linkedSellExists($order) ? '' : ' (SELL belum ada di Aria)';

        if ($order->return_verified_at !== null) {
            return ['listed', 'Sudah diverifikasi, RETURN belum diposting'.$sell];
        }

        return ['listed', 'Menunggu verifikasi'.$sell];
    }
}
