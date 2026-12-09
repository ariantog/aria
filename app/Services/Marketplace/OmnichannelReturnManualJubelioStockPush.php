<?php

namespace App\Services\Marketplace;

use App\Actions\Jubelio\AdjustStock;
use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Services\Jubelio\JubelioStockSync;
use App\Services\WarehouseJubelioStockService;
use Illuminate\Support\Str;

/**
 * Manual Jubelio hub stock push from Omnichannel → Returns (AdjustStock on posted RETURN; no new RETURN post).
 */
class OmnichannelReturnManualJubelioStockPush
{
    public function __construct(
        private WarehouseJubelioStockService $jubelioStock,
        private AdjustStock $adjustStock,
    ) {}

    public function canPush(MarketplaceChannelOrder $order): bool
    {
        $transaction = $this->resolveReturnTransaction($order);
        if ($transaction === null) {
            return false;
        }

        if ($transaction->isFromJubelio()) {
            return false;
        }

        if ($transaction->b_submit_by) {
            return false;
        }

        if ($transaction->hasSyncWarningB()) {
            return false;
        }

        $warehouseId = (int) $transaction->receiver_id;
        if ($warehouseId <= 0) {
            return false;
        }

        return $this->jubelioStock->syncForWarehouse($warehouseId) instanceof Jubeliosync;
    }

    public function resolveReturnTransaction(MarketplaceChannelOrder $order): ?Transaction
    {
        $transactionId = (int) ($order->posted_return_transaction_id ?? 0);
        if ($transactionId <= 0) {
            return null;
        }

        $transaction = Transaction::query()->find($transactionId);
        if ($transaction === null || (int) $transaction->type !== Transaction::TYPE_RETURN) {
            return null;
        }

        return $transaction;
    }

    /**
     * @return array{pushed: int, skipped: int, errors: list<string>, inactive?: bool, reference_id?: int|null}
     */
    public function push(MarketplaceChannelOrder $order, ?int $userId = null): array
    {
        if (! config('services.jubelio.active')) {
            return [
                'pushed' => 0,
                'skipped' => 0,
                'errors' => ['Jubelio integration is inactive (JUBELIO_ACTIVE=false).'],
                'inactive' => true,
            ];
        }

        $transaction = $this->resolveReturnTransaction($order);
        if ($transaction === null) {
            return ['pushed' => 0, 'skipped' => 0, 'errors' => ['Posted RETURN transaction is required before Jubelio push.']];
        }

        if ($transaction->isFromJubelio()) {
            return ['pushed' => 0, 'skipped' => 0, 'errors' => ['Inbound Jubelio RETURN rows cannot be pushed back to Jubelio.']];
        }

        if ($transaction->b_submit_by) {
            return ['pushed' => 0, 'skipped' => 0, 'errors' => ['Receiver warehouse already synced to Jubelio.']];
        }

        if ($transaction->hasSyncWarningB()) {
            return ['pushed' => 0, 'skipped' => 0, 'errors' => ['RETURN has a pending Jubelio sync warning — confirm or clear on the transaction first.']];
        }

        $warehouseId = (int) $transaction->receiver_id;
        if ($this->jubelioStock->syncForWarehouse($warehouseId) === null) {
            return ['pushed' => 0, 'skipped' => 0, 'errors' => ['No Jubelio warehouse mapping for the RETURN receiver gudang.']];
        }

        try {
            $transaction->load(['details.item', 'sender', 'receiver']);
            $result = $this->adjustStock->execute(
                $transaction,
                JubelioStockSync::SIDE_RECEIVER,
                JubelioStockSync::ADJUST_ADD,
                JubelioStockSync::WAREHOUSE_RECEIVER,
            );
        } catch (\Throwable $e) {
            return ['pushed' => 0, 'skipped' => 0, 'errors' => [$e->getMessage()]];
        }

        if ($result['success'] ?? false) {
            return [
                'pushed' => 1,
                'skipped' => 0,
                'errors' => [],
                'reference_id' => isset($result['reference_id']) ? (int) $result['reference_id'] : null,
            ];
        }

        return [
            'pushed' => 0,
            'skipped' => 0,
            'errors' => [($result['message'] ?? 'Jubelio push failed.')],
        ];
    }

    /**
     * @param  array{pushed: int, skipped: int, errors: list<string>, inactive?: bool}  $stats
     */
    public function flashMessage(array $stats, string $orderRef): string
    {
        $parts = ['Order '.Str::limit($orderRef, 80).':'];

        if ($stats['inactive'] ?? false) {
            $parts[] = 'Jubelio push skipped — integration inactive.';

            return implode(' ', $parts);
        }

        $pushed = (int) ($stats['pushed'] ?? 0);
        $errors = is_array($stats['errors'] ?? null) ? $stats['errors'] : [];

        if ($pushed > 0) {
            $parts[] = 'Jubelio hub stock pushed for RETURN receiver warehouse.';
            if (! empty($stats['reference_id'])) {
                $parts[] = 'Adj #'.$stats['reference_id'].'.';
            }
        }

        if ($errors !== []) {
            $shown = array_slice($errors, 0, 3);
            $parts[] = implode('; ', $shown);
        }

        if ($pushed === 0 && $errors === []) {
            $parts[] = 'Nothing pushed to Jubelio.';
        }

        return implode(' ', $parts);
    }

    /**
     * @param  array{pushed: int, skipped: int, errors: list<string>, inactive?: bool}  $stats
     */
    public function flashLevel(array $stats): string
    {
        if ($stats['inactive'] ?? false) {
            return 'warning';
        }

        $pushed = (int) ($stats['pushed'] ?? 0);
        $errors = is_array($stats['errors'] ?? null) ? $stats['errors'] : [];

        if ($pushed > 0 && $errors === []) {
            return 'success';
        }
        if ($pushed > 0) {
            return 'warning';
        }
        if ($errors !== []) {
            return 'error';
        }

        return 'warning';
    }
}