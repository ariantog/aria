<?php

namespace App\Console\Commands;

use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceWebhookEvent;
use App\Models\TransactionDetail;
use App\Services\Marketplace\MarketplaceCancelBeforePickup;
use App\Services\Marketplace\MarketplaceOnOrderCancelRelease;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class OmnichannelReturnCancelledBeforePickupCommand extends Command
{
    protected $signature = 'omnichannel:return-cancelled-before-pickup
                            {--order=* : Only these order numbers}
                            {--execute : Give the units back (without this the command only lists)}';

    protected $description = 'List orders that the marketplace cancelled before the courier came and whose units are still out of stock; --execute posts a RETURN for the SELL, or frees the reservation.';

    private const CANCELLED = ['CANCEL', 'CANCELLED', 'CANCELED'];

    public function handle(MarketplaceCancelBeforePickup $beforePickup, MarketplaceOnOrderCancelRelease $cancelRelease): int
    {
        $execute = (bool) $this->option('execute');
        $refs = array_values(array_filter(array_map('trim', (array) $this->option('order'))));
        // Older pushes are deleted, so "never reported shipped" could not be checked any more.
        $since = now()->subDays((int) config('marketplace.webhook.events_retention_days', 90));

        $rows = [];
        $failed = 0;

        MarketplaceChannelOrder::query()
            ->whereIn('order_status', self::CANCELLED)
            ->whereNull('ready_to_ship_cleared_at')
            ->where('posted_return_transaction_id', '<=', 0)
            ->where('first_received_at', '>=', $since)
            ->when($refs !== [], fn ($q) => $q->whereIn('order_ref', $refs))
            ->where(fn ($q) => $q
                ->where('posted_transaction_id', '>', 0)
                ->orWhere('has_sell_invoice', true)
                ->orWhereExists(fn ($r) => $r
                    ->from('marketplace_on_order_reservations as r')
                    ->whereColumn('r.channel', 'marketplace_channel_orders.channel')
                    ->whereColumn('r.order_ref', 'marketplace_channel_orders.order_ref')))
            ->chunkById(200, function (Collection $orders) use ($beforePickup, $cancelRelease, $execute, &$rows, &$failed): void {
                foreach ($orders as $order) {
                    if (! $beforePickup->hasStatusHistory($order)) {
                        continue;
                    }

                    $sell = $beforePickup->saleToReverse($order);
                    $reserved = $sell === null && ! $cancelRelease->shouldSkipCancelRelease($order)
                        ? MarketplaceOnOrderReservation::query()
                            ->where('channel', $order->channel)
                            ->where('order_ref', $order->order_ref)
                            ->get(['warehouse_id', 'item_id', 'qty'])
                        : collect();
                    if ($sell === null && $reserved->isEmpty()) {
                        continue;
                    }

                    if ($sell !== null) {
                        $result = $execute ? $beforePickup->afterCancel($order) : null;
                        $failed += $result !== null && ! $result['posted'] ? 1 : 0;
                        $status = match (true) {
                            $result === null => 'SELL #'.$sell->id.': RETURN akan diposting, kecuali marketplace mencatat kurir sudah mengambil paket',
                            $result['posted'] => 'RETURN diposting',
                            default => 'Tidak diposting: '.$result['error'],
                        };
                        $lines = TransactionDetail::query()->where('transaction_id', $sell->id)->get(['item_id', 'quantity as qty']);
                    } else {
                        if ($execute) {
                            $cancelRelease->releaseForOrder((string) $order->channel, (string) $order->order_ref);
                        }
                        $status = $execute ? 'Reservasi dilepas' : 'Reservasi akan dilepas';
                        $lines = $reserved;
                    }

                    $rows[] = [
                        $order->channel,
                        $order->order_ref,
                        '#'.($sell->sender_id ?? $reserved->first()?->warehouse_id),
                        $this->lines($lines),
                        $order->awb_scanned_at?->format('d/m H:i') ?? '-',
                        $this->cancelledAt($order),
                        $status,
                    ];
                }
            });

        if ($rows === []) {
            $this->info('Tidak ada order batal yang unitnya masih tertahan.');

            return self::SUCCESS;
        }

        $this->table(['Channel', 'Order', 'Gudang', 'Item', 'Scan', 'Batal', $execute ? 'Hasil' : 'Rencana'], $rows);
        $this->line(count($rows).' order.');
        if (! $execute) {
            $this->warn('Belum ada yang diubah. Cek dulu barangnya memang ada di rak dan stoknya belum dikoreksi manual, lalu jalankan dengan --execute (atau --order=... untuk sebagian).');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function lines(Collection $lines): string
    {
        $codes = Item::query()->whereIn('id', $lines->pluck('item_id'))->pluck('code', 'id');

        return $lines
            ->map(fn ($line): string => ($codes[$line->item_id] ?? 'item #'.$line->item_id).' x'.(float) $line->qty)
            ->implode(', ');
    }

    private function cancelledAt(MarketplaceChannelOrder $order): string
    {
        $at = MarketplaceWebhookEvent::query()
            ->where('channel', $order->channel)
            ->where('order_ref', $order->order_ref)
            ->whereIn('order_status', self::CANCELLED)
            ->min('received_at');

        return $at !== null ? Carbon::parse($at)->format('d/m H:i') : '-';
    }
}
