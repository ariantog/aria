<?php

namespace App\Services\Jubelio;

use App\Models\TransactionJubelioStockPush;
use Illuminate\Support\Facades\Schema;

class TransactionJubelioStockPushAuditSummary
{
    /**
     * @return array{status: ?string, error: ?string, last_at: ?string}
     */
    public function summarizeForSide(int $transactionId, int $side): array
    {
        $empty = [
            'status' => null,
            'error' => null,
            'last_at' => null,
        ];

        if (! Schema::hasTable('transaction_jubelio_stock_pushes') || $transactionId <= 0) {
            return $empty;
        }

        $latest = TransactionJubelioStockPush::query()
            ->where('transaction_id', $transactionId)
            ->where('side', $side)
            ->orderByDesc('id')
            ->first();

        if ($latest === null) {
            return $empty;
        }

        $status = match ((string) $latest->outcome) {
            'success' => 'success',
            'failed' => 'failed',
            default => 'warning',
        };

        $error = $latest->error_message;
        if ($status === 'failed' && ($error === null || $error === '')) {
            $error = 'Jubelio push failed.';
        }

        $lastAt = $latest->pushed_at ?? $latest->created_at;

        return [
            'status' => $status,
            'error' => is_string($error) && $error !== '' ? $error : null,
            'last_at' => $lastAt?->format('Y-m-d H:i'),
        ];
    }
}