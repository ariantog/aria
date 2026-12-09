<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\OmnichannelReturnJubelioStockPush;
use App\Models\Transaction;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class OmnichannelReturnJubelioStockPushRecorder
{
    /**
     * @param  array{pushed: int, skipped: int, errors: list<string>, inactive?: bool, reference_id?: int|null}  $stats
     */
    public function record(
        MarketplaceChannelOrder $order,
        ?Transaction $returnTransaction,
        array $stats,
        ?int $userId = null,
    ): ?OmnichannelReturnJubelioStockPush {
        if (! Schema::hasTable('omnichannel_return_jubelio_stock_pushes') || $returnTransaction === null) {
            return null;
        }

        $outcome = $this->resolveOutcome($stats);
        $errors = is_array($stats['errors'] ?? null) ? $stats['errors'] : [];
        $errorMessage = $errors !== [] ? Str::limit((string) $errors[0], 500) : null;
        if ($outcome === 'success') {
            $errorMessage = null;
        }

        $pushed = (int) ($stats['pushed'] ?? 0);
        $referenceId = isset($stats['reference_id']) ? (int) $stats['reference_id'] : null;

        return OmnichannelReturnJubelioStockPush::query()->create([
            'marketplace_channel_order_id' => (int) $order->id,
            'return_transaction_id' => (int) $returnTransaction->id,
            'order_ref' => (string) $order->order_ref,
            'outcome' => $outcome,
            'error_message' => $errorMessage,
            'jubelio_reference_id' => $referenceId > 0 ? $referenceId : null,
            'pushed_by' => $userId,
            'pushed_at' => $pushed > 0 && $outcome === 'success' ? now() : null,
        ]);
    }

    /**
     * @param  array{pushed: int, skipped: int, errors: list<string>, inactive?: bool}  $stats
     */
    private function resolveOutcome(array $stats): string
    {
        if ($stats['inactive'] ?? false) {
            return 'warning';
        }

        $pushed = (int) ($stats['pushed'] ?? 0);
        $errors = is_array($stats['errors'] ?? null) ? $stats['errors'] : [];

        if ($pushed > 0 && $errors === []) {
            return 'success';
        }
        if ($pushed > 0 && $errors !== []) {
            return 'warning';
        }
        if ($errors !== []) {
            return 'failed';
        }

        return 'warning';
    }
}