<?php

namespace App\Services\Jubelio;

use App\Models\Jubelioorder;
use App\Models\Transaction;
use App\Support\PageLookupMemo;

class JubelioSellReturnGuard
{
    /** {@see PageLookupMemo} group: sell invoice => a RETURN carries it as invoice or description. */
    public const MEMO_RETURN_POSTED = 'return_posted_for_sell';

    public function returnPostedForSell(string $sellInvoice): bool
    {
        if ($sellInvoice === '') {
            return false;
        }

        // No index covers description, so this reads the whole transactions table: a list page asks it for
        // all its rows at once (MarketplaceReturnPostGuard::returnRowsForSellInvoices) and reads the answer here.
        return PageLookupMemo::remember(self::MEMO_RETURN_POSTED.':'.$sellInvoice, static fn (): bool => Transaction::query()
            ->where('type', Transaction::TYPE_RETURN)
            ->where(function ($query) use ($sellInvoice) {
                $query->where('invoice', $sellInvoice)
                    ->orWhere('description', $sellInvoice);
            })
            ->exists());
    }

    public function sellAlreadyReturned(string $sellInvoice, ?int $exceptJubelioOrderId = null): bool
    {
        return $this->returnPostedForSell($sellInvoice)
            || $this->pendingJubelioReturnQueue($sellInvoice, $exceptJubelioOrderId);
    }

    public function pendingJubelioReturnQueue(string $sellInvoice, ?int $exceptJubelioOrderId = null): bool
    {
        if ($sellInvoice === '') {
            return false;
        }

        if ($this->hasSourceSellInvoiceColumn()) {
            return PageLookupMemo::remember(
                'jubelio_return_pending:'.$sellInvoice.':'.($exceptJubelioOrderId ?? ''),
                static fn (): bool => Jubelioorder::query()
                    ->where('type', 'RETURN')
                    ->where('source_sell_invoice', $sellInvoice)
                    ->whereIn('status', [0, 1])
                    ->when($exceptJubelioOrderId !== null, fn ($query) => $query->where('id', '!=', $exceptJubelioOrderId))
                    ->exists(),
            );
        }

        return false;
    }

    private function hasSourceSellInvoiceColumn(): bool
    {
        static $hasColumn = null;

        if ($hasColumn === null) {
            $hasColumn = \Illuminate\Support\Facades\Schema::hasColumn('jubelioorders', 'source_sell_invoice');
        }

        return $hasColumn;
    }
}
