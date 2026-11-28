<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\Transaction;

/**
 * Push current sellable listing qty for transaction line SKUs at one warehouse side.
 */
class TransactionMarketplaceListingPush
{
    public function __construct(
        private MarketplaceListingStockPusher $pusher,
        private MarketplaceTransactionListingSyncPresenter $presenter,
    ) {}

    /**
     * @return array{pushed: int, skipped: int, errors: list<string>}
     */
    public function pushSide(Transaction $transaction, int $side, ?string $channelOnly = null): array
    {
        $transaction->loadMissing(['details.item']);

        if (! $transaction->isManual()) {
            return [
                'pushed' => 0,
                'skipped' => 0,
                'errors' => ['Transaksi bukan input manual — push listing tidak tersedia.'],
            ];
        }

        if (! $this->presenter->sideAllowedForTransaction($transaction, $side)) {
            return [
                'pushed' => 0,
                'skipped' => 0,
                'errors' => ['Sisi gudang tidak berlaku untuk tipe transaksi ini atau belum ada mapping marketplace.'],
            ];
        }

        $warehouseId = MarketplaceTransactionListingSyncPresenter::warehouseIdForSide($transaction, $side);
        $orderRef = filled($transaction->invoice) ? (string) $transaction->invoice : 'tx-'.$transaction->id;

        $stats = ['pushed' => 0, 'skipped' => 0, 'errors' => []];

        $items = $transaction->details
            ->map(fn ($detail) => $detail->item)
            ->filter(fn ($item) => $item instanceof Item)
            ->unique('id')
            ->values();

        if ($items->isEmpty()) {
            $stats['errors'][] = 'Tidak ada baris item untuk push listing.';

            return $stats;
        }

        foreach ($items as $item) {
            $result = $this->pusher->pushAllChannelsForItemAtWarehouse(
                $item,
                $warehouseId,
                MarketplaceListingStockPusher::TRIGGER_TRANSACTION_MANUAL,
                $orderRef,
                $channelOnly,
            );
            $stats['pushed'] += $result['pushed'];
            $stats['skipped'] += $result['skipped'];
            $stats['errors'] = array_merge($stats['errors'], $result['errors']);
        }

        return $stats;
    }
}