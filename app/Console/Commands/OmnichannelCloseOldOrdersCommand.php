<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowResolver;
use App\Services\Marketplace\MarketplaceOnOrderCancelRelease;
use App\Services\Marketplace\MarketplaceOrderStatusCheck;
use App\Services\Marketplace\MarketplaceSellPostGuard;
use App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * TEMPORARY, remove after ari has run it with --execute on production ("this tool should be temporary, and
 * should be removed after i execute it because it's dangerous to keep", ari, 2027-01-02). To remove: delete
 * this file, tests/Feature/OmnichannelCloseOldOrdersTest.php and its paragraph in doc/omnichannel.md.
 *
 * ari works with the omnichannel since December 2026. This clears what is left from before: the marketplace
 * is asked about every unfinished order first, and one that is still unfinished after that is closed when it
 * has no SELL and no RETURN. Closed, not deleted. An order that left the warehouse is only listed, because
 * its SELL may be missing.
 */
class OmnichannelCloseOldOrdersCommand extends Command
{
    private const ORDERED_BEFORE = '2026-12-01';

    private const NOTE = 'Ditutup otomatis: order sebelum Desember 2026 tanpa SELL / RETURN.';

    protected $signature = 'omnichannel:close-old-orders
                            {--execute : Simpan perubahan (tanpa ini hanya daftar, tidak ada yang diubah)}
                            {--include-unanswered : Tutup juga order yang tidak dijawab marketplace}';

    protected $description = 'SEMENTARA: bereskan order sebelum 1 Desember 2026 yang belum selesai dan tidak punya SELL / RETURN. Tanpa --execute hanya daftar.';

    public function __construct(
        private MarketplaceOrderStatusCheck $statusCheck,
        private MarketplaceSellPostGuard $sellPostGuard,
        private MarketplaceChannelOrderWorkflowResolver $workflowResolver,
        private MarketplaceOnOrderCancelRelease $cancelRelease,
        private OmnichannelPostSellOrderFlagsRefresher $flagsRefresher,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $execute = (bool) $this->option('execute');
        $orders = $this->statusCheck->openOrdersQuery()
            ->whereRaw('COALESCE(marketplace_ordered_at, first_received_at) < ?', [self::ORDERED_BEFORE])
            ->get();
        if ($orders->isEmpty()) {
            $this->info('Tidak ada order sebelum 1 Desember 2026 yang belum selesai.');

            return self::SUCCESS;
        }

        $rows = [];
        $counts = ['batal' => 0, 'ditutup' => 0, 'perlu dicek orang' => 0, 'tidak dijawab' => 0, 'lain' => 0, 'gagal' => 0];
        foreach ($orders as $order) {
            try {
                [$kind, $row] = $this->handleOrder($order, $execute);
            } catch (Throwable $e) {
                Log::warning('Close old orders: order failed', [
                    'channel' => $order->channel, 'order_ref' => $order->order_ref, 'message' => $e->getMessage(),
                ]);
                [$kind, $row] = ['gagal', [(string) $order->channel, (string) $order->order_ref, '', '', '', '', 'GAGAL: '.$e->getMessage()]];
            }
            $counts[$kind]++;
            $rows[] = $row;
        }

        $this->table(['Channel', 'Order', 'Tgl order', 'Status di Aria', 'Kata marketplace', 'Unit kembali', $execute ? 'Hasil' : 'Rencana'], $rows);
        $this->info(count($rows).' order: '.implode(', ', array_map(
            fn (string $kind, int $count): string => "{$count} {$kind}",
            array_keys($counts),
            $counts,
        )).'.');
        if (! $execute) {
            $this->warn('Belum ada yang diubah. Kalau daftarnya benar, jalankan lagi dengan --execute.');
        }

        return $counts['gagal'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{0: string, 1: list<string>} what it counts as, and its table row */
    private function handleOrder(MarketplaceChannelOrder $order, bool $execute): array
    {
        $unitsBefore = $this->statusCheck->unitsTakenFromStock($order);
        $answer = $execute ? $this->statusCheck->check($order) : $this->statusCheck->preview($order);
        if (! $execute) {
            // Judge by the status it would get. Never saved.
            $order->order_status = $answer['after'] === '' ? $order->order_status : $answer['after'];
        }

        [$kind, $text] = match (true) {
            $answer['result'] === MarketplaceOrderStatusCheck::RESULT_CANCELLED => ['batal', 'pindah ke Dibatalkan'],
            (int) ($order->posted_return_transaction_id ?? 0) > 0,
            $this->sellPostGuard->nativeAlreadyPosted($order) => ['lain', 'tidak ditutup: sudah ada SELL / RETURN'],
            $this->leftTheWarehouse($order) => ['perlu dicek orang', 'TIDAK ditutup: sudah keluar, SELL belum ada'],
            // No answer may be a bad moment, and then nobody knows whether the parcel left.
            $answer['result'] === MarketplaceOrderStatusCheck::RESULT_NO_ANSWER && ! $this->option('include-unanswered') => ['tidak dijawab', 'tidak ditutup: coba lagi, atau pakai --include-unanswered'],
            default => ['ditutup', 'ditutup'],
        };
        if ($kind === 'ditutup' && $execute) {
            $this->close($order);
        }

        $units = match (true) {
            $execute => $unitsBefore - $this->statusCheck->unitsTakenFromStock($order),
            in_array($kind, ['batal', 'ditutup'], true) => $unitsBefore,
            default => 0.0,
        };

        return [$kind, [
            strtoupper((string) $order->commerce_platform) === 'TOKOPEDIA' ? 'tokopedia' : (string) $order->channel,
            (string) $order->order_ref,
            ($order->marketplace_ordered_at ?? $order->first_received_at)?->format('d/m/Y') ?? '-',
            $answer['before'] === '' ? '(kosong)' : $answer['before'],
            match ($answer['result']) {
                MarketplaceOrderStatusCheck::RESULT_NO_ANSWER => 'tidak menjawab',
                MarketplaceOrderStatusCheck::RESULT_UNCHANGED => 'sama',
                default => $answer['after'],
            },
            $units > 0 ? (string) $units : '-',
            $text,
        ]];
    }

    private function leftTheWarehouse(MarketplaceChannelOrder $order): bool
    {
        return $this->workflowResolver->orderEnteredSiapKirim($order) || $this->cancelRelease->parcelLeft($order);
    }

    private function close(MarketplaceChannelOrder $order): void
    {
        $order->ops_manually_finished_at = now();
        $order->ops_manually_finished_note = self::NOTE;
        $order->save();

        $this->cancelRelease->releaseForOrder((string) $order->channel, (string) $order->order_ref);
        $this->flagsRefresher->refreshOrder($order->fresh() ?? $order);
    }
}
