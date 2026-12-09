<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\OmnichannelReturnJubelioStockPush;
use Illuminate\Support\Facades\Schema;

class OmnichannelReturnJubelioStockPushAuditSummary
{
    /**
     * @return array{status: ?string, error: ?string, last_at: ?string}
     */
    public function summarizeForOrder(MarketplaceChannelOrder $order): array
    {
        $empty = [
            'status' => null,
            'error' => null,
            'last_at' => null,
        ];

        if (! Schema::hasTable('omnichannel_return_jubelio_stock_pushes')) {
            return $empty;
        }

        $returnTransactionId = (int) ($order->posted_return_transaction_id ?? 0);
        if ($returnTransactionId <= 0) {
            return $empty;
        }

        $latest = OmnichannelReturnJubelioStockPush::query()
            ->where('marketplace_channel_order_id', (int) $order->id)
            ->where('return_transaction_id', $returnTransactionId)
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