<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelTikTokAwbStaleHeal;
use App\Services\Marketplace\MarketplaceChannelOrderDetailEnricher;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

class OmnichannelHealTikTokAwbStaleCommand extends Command
{
    protected $signature = 'omnichannel:heal-tiktok-awb-stale
                            {--order-ref= : Satu order_ref TikTok}
                            {--limit=100 : Maks baris backlog saat tanpa --order-ref}
                            {--enrich : Panggil get_order_detail per baris (API; backlog besar)}
                            {--no-enrich : Lewati enrich (hanya dengan --order-ref)}';

    protected $description = 'Sembuhkan Menunggu label + resi TikTok; --order-ref juga sinkronkan order_status via get_order_detail (default enrich)';

    public function handle(
        OmnichannelTikTokAwbStaleHeal $heal,
        MarketplaceChannelOrderDetailEnricher $detailEnricher,
    ): int {
        if (! Schema::hasTable('marketplace_channel_orders')
            || ! Schema::hasColumn('marketplace_channel_orders', 'awb_document_ready_at')) {
            $this->warn('Kolom AWB belum ada — jalankan migrasi marketplace_channel_orders.');

            return self::FAILURE;
        }

        $orderRef = trim((string) $this->option('order-ref'));
        $limit = max(1, (int) $this->option('limit'));
        $useEnrich = $this->resolveUseEnrich($orderRef);

        $healed = 0;
        $scanned = 0;

        if ($orderRef !== '') {
            $order = MarketplaceChannelOrder::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                ->where('order_ref', $orderRef)
                ->first();

            if ($order === null) {
                $this->warn("Order TikTok tidak ditemukan: {$orderRef}");

                return self::FAILURE;
            }

            $scanned = 1;
            $statusBefore = $this->normalizedStatus($order);
            $result = $this->processOrder($order, $heal, $detailEnricher, $useEnrich);
            $order->refresh();
            if ($result['status_synced'] || $this->normalizedStatus($order) !== $statusBefore) {
                $healed = 1;
                $this->line($result['awb_healed']
                    ? "Healed AWB {$order->order_ref}"
                    : "Status disinkronkan {$order->order_ref}");
            } elseif ($result['awb_healed']) {
                $healed = 1;
                $this->line("Healed AWB {$order->order_ref}");
            }

            $this->info("Selesai — dipindai: {$scanned}, disembuhkan: {$healed}");

            return self::SUCCESS;
        }

        $query = $this->backlogQuery($limit);

        $query->chunkById(50, function ($orders) use ($heal, $detailEnricher, $useEnrich, &$healed, &$scanned): void {
            foreach ($orders as $order) {
                $scanned++;
                $result = $this->processOrder($order, $heal, $detailEnricher, $useEnrich);
                if ($result['awb_healed'] || $result['status_synced']) {
                    $healed++;
                    $this->line($result['awb_healed']
                        ? "Healed AWB {$order->order_ref}"
                        : "Status disinkronkan {$order->order_ref}");
                }
            }
        });

        $this->info("Selesai — dipindai: {$scanned}, disembuhkan: {$healed}");

        return self::SUCCESS;
    }

    private function resolveUseEnrich(string $orderRef): bool
    {
        if ($orderRef !== '') {
            return ! $this->option('no-enrich');
        }

        return (bool) $this->option('enrich');
    }

    /**
     * @return Builder<MarketplaceChannelOrder>
     */
    private function backlogQuery(int $limit): Builder
    {
        $statuses = OmnichannelTikTokAwbStaleHeal::HEAL_ORDER_STATUSES;
        $placeholders = implode(',', array_fill(0, count($statuses), '?'));

        return MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->whereNull('awb_document_ready_at')
            ->where(function (Builder $query): void {
                $query->whereNotNull('tracking_number')
                    ->where('tracking_number', '!=', '')
                    ->orWhereNotNull('awb_document_requested_at');
            })
            ->whereRaw(
                'UPPER(TRIM(COALESCE(order_status, \'\'))) IN ('.$placeholders.')',
                $statuses,
            )
            ->orderByDesc('last_event_at')
            ->limit($limit);
    }

    /**
     * @return array{awb_healed: bool, status_synced: bool}
     */
    private function processOrder(
        MarketplaceChannelOrder $order,
        OmnichannelTikTokAwbStaleHeal $heal,
        MarketplaceChannelOrderDetailEnricher $detailEnricher,
        bool $useEnrich,
    ): array {
        $order = $order->fresh() ?? $order;
        $statusBefore = $this->normalizedStatus($order);
        $awbReadyBefore = filled($order->awb_document_ready_at ?? null);

        if ($useEnrich && $detailEnricher->shouldAttemptEnrichment(MarketplaceWebhookRecorder::CHANNEL_TIKTOK)) {
            $detailEnricher->enrichOrder($order, forceRefresh: true);
            $order->refresh();
        }

        $order = $order->fresh() ?? $order;
        $statusSynced = $this->normalizedStatus($order) !== $statusBefore
            && $this->normalizedStatus($order) !== '';

        if (! filled($order->awb_document_ready_at ?? null)) {
            $heal->healOrder($order->fresh() ?? $order);
            $order->refresh();
        }

        $awbHealed = ! $awbReadyBefore && filled($order->awb_document_ready_at ?? null);

        return [
            'awb_healed' => $awbHealed,
            'status_synced' => $statusSynced,
        ];
    }

    private function normalizedStatus(MarketplaceChannelOrder $order): string
    {
        return strtoupper(trim((string) ($order->order_status ?? '')));
    }
}