<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceOrderStatusCheck;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks the marketplace about every unfinished order, of any age and in any tab or none (ari, 2027-01-02: "is
 * it possible to repopulate the status?"). Safe to repeat: it only saves what the marketplace says.
 */
class OmnichannelRefreshOpenOrdersCommand extends Command
{
    protected $signature = 'omnichannel:refresh-open-orders
                            {--execute : Simpan perubahan (tanpa ini hanya daftar, tidak ada yang diubah)}
                            {--channel= : shopee, tiktok (termasuk Tokopedia) atau tokopedia}
                            {--order=* : Hanya nomor order ini}
                            {--limit=0 : Maksimal jumlah order (0 = semua)}';

    protected $description = 'Baca ulang status semua order yang belum selesai dari Shopee / TikTok / Tokopedia. Tanpa --execute hanya daftar.';

    public function handle(MarketplaceOrderStatusCheck $statusCheck): int
    {
        $execute = (bool) $this->option('execute');

        $ids = $this->orderIds($statusCheck);
        if ($ids === null) {
            return self::FAILURE;
        }
        if ($ids === []) {
            $this->info('Tidak ada order yang belum selesai untuk pilihan ini.');

            return self::SUCCESS;
        }

        $this->line(count($ids).' order belum selesai dicek ke marketplace, satu per satu.');

        $changed = [];
        $noAnswer = [];
        $unchanged = 0;
        $failed = 0;
        foreach ($ids as $position => $id) {
            if ($position > 0 && $position % 50 === 0) {
                $this->line("… {$position} / ".count($ids));
            }

            $order = MarketplaceChannelOrder::query()->find($id);
            if ($order === null || ! MarketplaceOrderStatusCheck::isOpen($order)) {
                continue;
            }

            try {
                $answer = $execute ? $statusCheck->check($order) : $statusCheck->preview($order);
                $row = $this->row($order, $answer['before']);
                match ($answer['result']) {
                    MarketplaceOrderStatusCheck::RESULT_UNCHANGED => $unchanged++,
                    MarketplaceOrderStatusCheck::RESULT_NO_ANSWER => $noAnswer[] = $row,
                    default => $changed[] = [...$row, $answer['after'], $answer['units'] > 0 ? (string) $answer['units'] : '-'],
                };
            } catch (Throwable $e) {
                $failed++;
                Log::warning('Refresh open orders: order failed', [
                    'channel' => $order->channel, 'order_ref' => $order->order_ref, 'message' => $e->getMessage(),
                ]);
                $this->error("{$order->order_ref}: {$e->getMessage()}");
            }
        }

        $columns = ['Channel', 'Order', 'Tgl order', 'Status di Aria'];
        $this->section($execute ? 'Status disamakan' : 'Status akan disamakan', [...$columns, 'Kata marketplace', 'Unit kembali ke stok'], $changed);
        $this->section('Marketplace tidak menjawab, status dibiarkan', $columns, $noAnswer);

        $this->newLine();
        $this->info(sprintf(
            'Dicek: %d, status berubah: %d, tidak berubah: %d, tidak dijawab: %d, gagal: %d',
            count($ids), count($changed), $unchanged, count($noAnswer), $failed,
        ));
        if (! $execute) {
            $this->warn('Belum ada yang diubah. Kalau daftarnya benar, jalankan perintah yang sama dengan --execute.');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<int>|null null when an option is wrong */
    private function orderIds(MarketplaceOrderStatusCheck $statusCheck): ?array
    {
        $channel = strtolower(trim((string) $this->option('channel')));
        if (! in_array($channel, ['', MarketplaceWebhookRecorder::CHANNEL_SHOPEE, MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'tokopedia'], true)) {
            $this->error('--channel harus shopee, tiktok atau tokopedia.');

            return null;
        }

        $refs = array_values(array_filter(array_map('trim', (array) $this->option('order'))));
        $limit = max(0, (int) $this->option('limit'));

        return $statusCheck->openOrdersQuery()
            ->when($channel === 'tokopedia', fn (Builder $q) => $q->where('commerce_platform', 'TOKOPEDIA'))
            ->when(! in_array($channel, ['', 'tokopedia'], true), fn (Builder $q) => $q->where('channel', $channel))
            ->when($refs !== [], fn (Builder $q) => $q->whereIn('order_ref', $refs))
            ->when($limit > 0, fn (Builder $q) => $q->limit($limit))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /** @return list<string> */
    private function row(MarketplaceChannelOrder $order, string $statusInAria): array
    {
        return [
            strtoupper((string) $order->commerce_platform) === 'TOKOPEDIA' ? 'tokopedia' : (string) $order->channel,
            (string) $order->order_ref,
            ($order->marketplace_ordered_at ?? $order->first_received_at)?->format('d/m/Y') ?? '-',
            $statusInAria === '' ? '(kosong)' : $statusInAria,
        ];
    }

    /**
     * @param  list<string>  $columns
     * @param  list<list<string>>  $rows
     */
    private function section(string $title, array $columns, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $this->newLine();
        $this->line($title.' ('.count($rows).'):');
        $this->table($columns, $rows);
    }
}
