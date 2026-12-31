<?php

namespace App\Console\Commands;

use App\Services\Marketplace\MarketplaceOnOrderQtyMover;
use App\Services\Marketplace\MarketplaceOnOrderReclaimService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Throwable;

class OmnichannelOnOrderQtyReclaimCommand extends Command
{
    protected $signature = 'omnichannel:on-order-qty-reclaim
                            {--order=* : Only these order numbers}
                            {--since= : When reservations started to lower qty (default: the switch / first conversion run on this server)}
                            {--limit=500 : Max orders to correct per run}
                            {--execute : Take the units out of qty again (without this the command only lists)}';

    protected $description = 'List orders that completed or were cancelled after shipping without a SELL and whose units went back into qty; --execute reserves them again until the SELL posts.';

    public function handle(MarketplaceOnOrderReclaimService $service, MarketplaceOnOrderQtyMover $mover): int
    {
        if (! $mover->columnReady()) {
            $this->error('Kolom qty_moved belum ada.');

            return self::FAILURE;
        }

        try {
            $since = filled($this->option('since'))
                ? Carbon::parse((string) $this->option('since'))
                : $service->ruleStartedAt();
        } catch (Throwable) {
            $this->error('--since tidak bisa dibaca. Contoh: --since="2026-12-31 14:14"');

            return self::FAILURE;
        }
        if ($since === null) {
            $this->error('Waktu mulai aturan tidak ditemukan di server ini. Isi sendiri, contoh: --since="2026-12-31 14:14"');

            return self::FAILURE;
        }

        $execute = (bool) $this->option('execute');
        $limit = max(1, (int) $this->option('limit'));
        $refs = array_values(array_filter(array_map('trim', (array) $this->option('order'))));

        $rows = [];
        $counts = ['orders' => 0, 'units' => 0.0, 'short' => 0.0, 'manual' => 0, 'no_proof' => 0, 'later' => 0, 'failed' => 0];

        foreach ($service->plan($since, $refs) as $planned) {
            $order = $planned['order'];
            $wanted = array_sum(array_column($planned['lines'], 'qty'));

            if ($planned['skip'] !== null) {
                $counts[$planned['proof'] === null ? 'no_proof' : 'manual']++;
                // Without proof there is usually nothing wrong: only listed when asked for.
                if ($planned['proof'] === null && $refs === [] && ! $this->output->isVerbose()) {
                    continue;
                }
                $result = 'Tidak diubah: '.$planned['skip'];
            } elseif ($counts['orders'] >= $limit) {
                $counts['later']++;
                $result = 'Menunggu run berikutnya (--limit)';
            } else {
                try {
                    $units = $execute ? $service->reclaim($planned) : (float) array_sum(array_column($planned['lines'], 'would_take'));
                    if ($units === null) {
                        $result = 'Tidak diubah: SELL / reservasi sudah ada';
                    } else {
                        $counts['orders']++;
                        $counts['units'] += $units;
                        $counts['short'] += max(0.0, $wanted - $units);
                        $result = ($execute ? 'Diambil ' : 'Akan diambil ').$this->fmt($units)
                            .($units < $wanted ? ' (kurang '.$this->fmt($wanted - $units).', stok habis)' : '');
                    }
                } catch (Throwable $e) {
                    $counts['failed']++;
                    $result = 'Gagal: '.$e->getMessage();
                }
            }

            $rows[] = [
                $order->channel.' '.$order->order_ref,
                (string) $order->order_status,
                implode(', ', array_map(fn (array $l): string => $l['sku'].' x'.$this->fmt($l['qty']), $planned['lines'])) ?: '-',
                '#'.(int) $order->aria_warehouse_id,
                match ($planned['proof']) {
                    MarketplaceOnOrderReclaimService::PROOF_CONVERTED => 'log konversi',
                    MarketplaceOnOrderReclaimService::PROOF_ARRIVED_AFTER => 'masuk setelah aturan',
                    default => '-',
                },
                $result,
            ];
        }

        $this->line(sprintf('%s — aturan mulai %s', $execute ? 'EXECUTE' : 'DRY RUN', $since->format('Y-m-d H:i')));
        $this->line(sprintf(
            '%s: %d order, %s unit · kurang stok: %s unit · perlu dicek sendiri: %d · tanpa bukti (tidak diubah): %d · menunggu --limit: %d · gagal: %d',
            $execute ? 'Diambil lagi dari qty' : 'Akan diambil lagi dari qty',
            $counts['orders'],
            $this->fmt($counts['units']),
            $this->fmt($counts['short']),
            $counts['manual'],
            $counts['no_proof'],
            $counts['later'],
            $counts['failed'],
        ));

        $log = $service->conversionLog();
        if ($log['stale_rows'] > 0) {
            $this->line(sprintf(
                'Reservasi sisa yang dihapus saat konversi: %d baris, unit yang kembali ke qty karenanya: %s',
                $log['stale_rows'],
                $this->fmt($log['stale_units']),
            ));
        }

        if ($rows !== []) {
            $this->table(['Order', 'Status', 'SKU', 'Gudang', 'Bukti', 'Hasil'], $rows);
        }

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function fmt(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.');
    }
}
