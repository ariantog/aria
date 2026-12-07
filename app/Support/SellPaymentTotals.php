<?php

namespace App\Support;

use App\Models\Transaction;

class SellPaymentTotals
{
    /**
     * Selisih underpayment posted to biaya ledger (sell remaining − bank invoice portion).
     */
    public static function selisihAmount(float $sellRemaining, float $invoiceBankAmount): ?float
    {
        $sellRemaining = round(max(0, abs($sellRemaining)), 2);
        $invoiceBankAmount = round(max(0, abs($invoiceBankAmount)), 2);

        if ($invoiceBankAmount >= $sellRemaining - 0.01) {
            return null;
        }

        return round($sellRemaining - $invoiceBankAmount, 2);
    }

    public static function bankAmountFromCashIn(?Transaction $cashIn): ?float
    {
        if (! $cashIn || (int) $cashIn->type !== Transaction::TYPE_CASH_IN) {
            return null;
        }

        return round(abs((float) $cashIn->total), 2);
    }
}