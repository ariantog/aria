<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\ShopeeFlexiStagingMoveBack;
use App\Services\Marketplace\ShopeeFlexiStagingMovePoster;
use Illuminate\Console\Command;

class OmnichannelFlexiMoveBackCancelledCommand extends Command
{
    protected $signature = 'omnichannel:flexi-move-back-cancelled
                            {--order=* : Only these order numbers}
                            {--limit=200 : Max orders to move back per run}
                            {--execute : Post the moves (without this the command only lists)}';

    protected $description = 'List cancelled Shopee FLEXI orders whose units are still in the FLEXI gudang; --execute moves back the ones that never left the warehouse. Shipped ones go through Returns → Verify.';

    public function handle(ShopeeFlexiStagingMoveBack $moveBack): int
    {
        $execute = (bool) $this->option('execute');
        $limit = max(1, (int) $this->option('limit'));
        $refs = array_values(array_filter(array_map('trim', (array) $this->option('order'))));

        $rows = [];
        $counts = ['back' => 0, 'left' => 0, 'short' => 0, 'later' => 0];

        MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->whereIn('order_status', ['CANCELLED', 'CANCELED'])
            ->when($refs !== [], fn ($q) => $q->whereIn('order_ref', $refs))
            ->chunkById(500, function ($orders) use ($moveBack, $execute, $limit, &$rows, &$counts): void {
                // One lookup per chunk: most cancelled orders never had a FLEXI move.
                $moved = Transaction::query()
                    ->where('type', Transaction::TYPE_MOVE)
                    ->whereIn('invoice', $orders->map(
                        fn (MarketplaceChannelOrder $o): string => ShopeeFlexiStagingMovePoster::moveInvoice((string) $o->order_ref),
                    )->all())
                    ->pluck('id', 'invoice');

                foreach ($orders as $order) {
                    if (! $moved->has(ShopeeFlexiStagingMovePoster::moveInvoice((string) $order->order_ref))) {
                        continue;
                    }

                    $move = $moveBack->openMove($order);
                    if ($move === null) {
                        continue;
                    }

                    $units = (float) $move->total_items;
                    $left = $moveBack->leftWarehouseReason($order);
                    if ($left !== null) {
                        $counts['left']++;
                        $result = 'Sudah keluar ('.$left.') — pakai Returns → Verify';
                    } elseif (($short = $moveBack->stagingShortage($move)) !== null) {
                        $counts['short']++;
                        $result = $short;
                    } elseif ($counts['back'] >= $limit) {
                        $counts['later']++;
                        $result = 'Menunggu run berikutnya (--limit)';
                    } elseif (! $execute) {
                        $counts['back']++;
                        $result = 'Akan dikembalikan';
                    } else {
                        $outcome = $moveBack->afterCancel($order);
                        $counts[$outcome['posted'] ? 'back' : 'short']++;
                        $result = $outcome['posted']
                            ? 'Dikembalikan (MOVE #'.$outcome['move_id'].')'
                            : 'Gagal: '.($outcome['error'] ?? $outcome['held'] ?? 'tidak diketahui');
                    }

                    $rows[] = [
                        (string) $order->order_ref,
                        rtrim(rtrim(number_format($units, 2, '.', ''), '0'), '.'),
                        '#'.$move->receiver_id.' → #'.$move->sender_id,
                        $result,
                    ];
                }
            });

        $this->line(sprintf(
            '%s — %s: %d · sudah keluar gudang: %d · gagal / stok kurang: %d · menunggu --limit: %d',
            $execute ? 'EXECUTE' : 'DRY RUN',
            $execute ? 'dikembalikan' : 'akan dikembalikan',
            $counts['back'],
            $counts['left'],
            $counts['short'],
            $counts['later'],
        ));

        if ($rows !== []) {
            $this->table(['Order', 'Unit', 'Gudang', 'Hasil'], $rows);
        }

        return self::SUCCESS;
    }
}
