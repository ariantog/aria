<?php

namespace App\Services\Jubelio;

use App\Models\Transaction;
use App\Models\TransactionJubelioStockPush;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class TransactionJubelioStockPushRecorder
{
    public function record(
        Transaction $transaction,
        int $side,
        int $warehouseId,
        string $outcome,
        ?string $errorMessage = null,
        ?int $referenceId = null,
        ?int $userId = null,
    ): ?TransactionJubelioStockPush {
        if (! Schema::hasTable('transaction_jubelio_stock_pushes')) {
            return null;
        }

        $orderRef = filled($transaction->invoice)
            ? (string) $transaction->invoice
            : 'tx-'.$transaction->id;

        $normalizedOutcome = match ($outcome) {
            'success', 'failed', 'warning' => $outcome,
            default => 'warning',
        };

        $trimmedError = $errorMessage !== null && $errorMessage !== ''
            ? Str::limit($errorMessage, 500)
            : null;
        if ($normalizedOutcome === 'success') {
            $trimmedError = null;
        }

        $ref = $referenceId !== null && $referenceId > 0 ? $referenceId : null;

        return TransactionJubelioStockPush::query()->create([
            'transaction_id' => (int) $transaction->id,
            'side' => $side,
            'warehouse_id' => $warehouseId,
            'order_ref' => $orderRef,
            'outcome' => $normalizedOutcome,
            'error_message' => $trimmedError,
            'jubelio_reference_id' => $ref,
            'pushed_by' => $userId ?? Auth::id(),
            'pushed_at' => $normalizedOutcome === 'success' ? now() : null,
        ]);
    }
}