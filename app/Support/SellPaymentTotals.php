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

    /**
     * Fee-adjust close: amount field equals remaining — post full gap as Adjust, no new invoice cash-in.
     */
    public static function selisihOnlyClose(float $sellRemaining, float $invoiceFieldAmount): bool
    {
        $sellRemaining = round(max(0, abs($sellRemaining)), 2);
        $invoiceFieldAmount = round(max(0, abs($invoiceFieldAmount)), 2);

        return $sellRemaining >= 0.01
            && $invoiceFieldAmount >= $sellRemaining - 0.01;
    }

    /**
     * Resolved selisih for fee adjust (unsigned amounts).
     */
    public static function resolveFeeAdjustSelisih(float $sellRemaining, float $invoiceFieldAmount): ?float
    {
        $sellRemaining = round(max(0, abs($sellRemaining)), 2);
        $invoiceFieldAmount = round(max(0, abs($invoiceFieldAmount)), 2);

        if ($sellRemaining < 0.01) {
            return null;
        }

        if (self::selisihOnlyClose($sellRemaining, $invoiceFieldAmount)) {
            return $sellRemaining;
        }

        return self::selisihAmount($sellRemaining, $invoiceFieldAmount);
    }

    public static function bankAmountFromCashIn(?Transaction $cashIn): ?float
    {
        if (! $cashIn || (int) $cashIn->type !== Transaction::TYPE_CASH_IN) {
            return null;
        }

        return round(abs((float) $cashIn->total), 2);
    }
}