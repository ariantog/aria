<?php

namespace App\Actions\Jubelio;

use App\Models\Jubeliosync;
use App\Models\Transaction;
use App\Services\Jubelio\JubelioAdjustmentHint;
use App\Services\Jubelio\JubelioAdjustmentResponse;
use App\Services\Jubelio\JubelioPartialSyncRecorder;
use App\Services\Jubelio\JubelioStockSync;
use App\Services\Jubelio\TransactionJubelioStockPushRecorder;
use App\Services\JubelioService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Pushes one warehouse side of a manual Aria transaction to Jubelio.
 *
 * @see JubelioStockSync for a_submit_by / b_submit_by and side / whType / adjustType.
 */
class AdjustStock
{
    /**
     * @param  int  $side  JubelioStockSync::SIDE_SENDER (1) or SIDE_RECEIVER (2)
     * @param  int  $adjustType  JubelioStockSync::ADJUST_ADD (1) or ADJUST_DEDUCT (2)
     * @param  int  $whType  JubelioStockSync::WAREHOUSE_RECEIVER (1) or WAREHOUSE_SENDER (2)
     */
    public function execute(Transaction $transaction, int $side, int $adjustType, int $whType): array
    {
        if (JubelioStockSync::isSenderSide($side)) {
            if ($transaction->a_submit_by) {
                throw new \RuntimeException('Side A already synced.');
            }
            if ($transaction->hasSyncWarningA()) {
                throw new \RuntimeException('Side A has a pending sync warning. Confirm or clear it first.');
            }
        } else {
            if ($transaction->b_submit_by) {
                throw new \RuntimeException('Side B already synced.');
            }
            if ($transaction->hasSyncWarningB()) {
                throw new \RuntimeException('Side B has a pending sync warning. Confirm or clear it first.');
            }
        }

        $posted = false;
        $warehouseId = 0;

        try {
            $warehouseId = JubelioStockSync::warehouseId($transaction, $whType);
            $jubSync = Jubeliosync::where('warehouse_id', $warehouseId)->first();
            if (! $jubSync) {
                throw new \RuntimeException('Jubelio mapping not found.');
            }

            config(['services.jubelio.active' => true, 'services.jubelio.verify_ssl' => false]);
            $jubelioService = app(JubelioService::class);
            if (! $jubelioService->authenticatedRequest()) {
                throw new \RuntimeException('Jubelio auth failed.');
            }

            $binId = $this->resolveBinId($jubSync, $jubelioService);

            $transaction->loadMissing(['details.item', 'sender', 'receiver']);
            $partialSync = app(JubelioPartialSyncRecorder::class);
            $skippedLines = $partialSync->skippedLines($transaction);

            $items = [];
            foreach ($transaction->details as $row) {
                if ((float) $row->quantity === 0.0) {
                    continue;
                }
                if (! $row->item?->jubelio_item_id || (int) $row->item->jubelio_item_id < 1) {
                    continue;
                }
                $qty = JubelioStockSync::signedQty((float) $row->quantity, $adjustType);
                $items[] = [
                    'item_adj_detail_id' => 0,
                    'item_id' => $row->item->jubelio_item_id,
                    'serial_no' => null,
                    'qty_in_base' => $qty,
                    'original_item_adj_detail_id' => 0,
                    'unit' => 'Buah',
                    'amount' => abs((float) $row->total),
                    'location_id' => $jubSync->jubelio_location_id,
                    'account_id' => 75,
                    'description' => 'Item '.$row->item->code,
                    'bin_id' => $binId > 0 ? $binId : null,
                    'batch_no' => null,
                    'expired_date' => null,
                    'cost' => 0,
                ];
            }

            if ($items === []) {
                throw new \RuntimeException('No linked Jubelio items to sync.');
            }

            $this->markAttempt($transaction, $side);
            $posted = true;

            $response = $jubelioService->post('https://api2.jubelio.com/inventory/adjustments/warehouse', [
                'item_adj_id' => 0,
                'item_adj_no' => '[auto]',
                'transaction_date' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
                'note' => 'Adjust from Aria #'.$transaction->invoice,
                'location_id' => $jubSync->jubelio_location_id,
                'is_opening_balance' => false,
                'items' => $items,
            ]);

            if (! $response) {
                $this->logOutcome($transaction, $side, null, null, 'no-response');
                $noResponseMessage = 'Tidak ada respons dari Jubelio setelah push. Jangan tandai berhasil — konfirmasi di Jubelio atau hapus peringatan untuk coba lagi.';
                $this->recordPushAudit($transaction, $side, $warehouseId, 'warning', $noResponseMessage);

                return $this->failure($noResponseMessage);
            }

            $parsed = JubelioAdjustmentResponse::fromHttp(
                $response->status(),
                $response->json(),
                $response->body(),
            );
            $this->logOutcome($transaction, $side, $response->status(), $response->body(), $parsed->outcome);

            if ($parsed->created()) {
                $syncedLineCount = count($items);
                $warehouseLabel = JubelioStockSync::isSenderSide($side)
                    ? ($transaction->sender->name ?? 'Gudang pengirim')
                    : ($transaction->receiver->name ?? 'Gudang penerima');

                DB::transaction(function () use ($transaction, $side, $parsed, $partialSync, $skippedLines, $syncedLineCount, $warehouseLabel) {
                    if (JubelioStockSync::isSenderSide($side)) {
                        $transaction->update([
                            'a_submit_by' => Auth::id(),
                            'a_reference_id' => $parsed->referenceId,
                        ]);
                    } else {
                        $transaction->update([
                            'b_submit_by' => Auth::id(),
                            'b_reference_id' => $parsed->referenceId,
                        ]);
                    }

                    $partialSync->appendSkipNoteToDescription(
                        $transaction->fresh(),
                        $side,
                        $warehouseLabel,
                        $skippedLines,
                        $syncedLineCount,
                        $parsed->referenceId !== null ? (string) $parsed->referenceId : null,
                    );
                });

                $message = 'Penyesuaian Jubelio berhasil ('.$syncedLineCount.' baris).';
                if ($skippedLines !== []) {
                    $message .= ' '.count($skippedLines).' baris dilewati (belum terhubung) — catatan ditambahkan ke deskripsi transaksi.';
                }

                $this->recordPushAudit(
                    $transaction,
                    $side,
                    $warehouseId,
                    'success',
                    null,
                    $parsed->referenceId,
                );

                return ['success' => true, 'message' => $message];
            }

            if ($parsed->failed()) {
                $this->clearAttempt($transaction, $side);
                $failMessage = $parsed->message ?? 'API Error: '.$response->status();
                $this->recordPushAudit($transaction, $side, $warehouseId, 'failed', $failMessage);

                return $this->failure($failMessage);
            }

            $unclearMessage = $parsed->message ?? 'Respons API Jubelio tidak jelas (tidak ada reference ID). Jangan tandai berhasil sebelum ada nomor penyesuaian di Jubelio.';
            $this->recordPushAudit($transaction, $side, $warehouseId, 'warning', $unclearMessage);

            return $this->failure($unclearMessage);
        } catch (\Exception $e) {
            if (! $posted) {
                $this->clearAttempt($transaction, $side);
            }

            if ($posted) {
                $this->logOutcome($transaction, $side, null, $e->getMessage(), 'exception-after-post');
                $this->recordPushAudit($transaction, $side, $warehouseId, 'warning', $e->getMessage());
            } elseif ($warehouseId > 0) {
                $this->recordPushAudit($transaction, $side, $warehouseId, 'failed', $e->getMessage());
            }

            return $this->failure($e->getMessage());
        }
    }

    /**
     * @return array{success: false, message: string, hint: string}
     */
    private function failure(string $message): array
    {
        return [
            'success' => false,
            'message' => $message,
            'hint' => JubelioAdjustmentHint::for($message),
        ];
    }

    private function resolveBinId(Jubeliosync $jubSync, JubelioService $jubelioService): int
    {
        $binId = (int) $jubSync->bin_id;
        if ($binId > 0) {
            return $binId;
        }

        $locationId = (int) $jubSync->jubelio_location_id;
        $result = $jubelioService->fetchDefaultBinId($locationId);
        if (! $result['ok']) {
            return 0;
        }

        $binId = (int) ($result['bin_id'] ?? 0);
        if ($binId > 0) {
            $jubSync->update(['bin_id' => $binId]);
        }

        return $binId;
    }

    private function markAttempt(Transaction $transaction, int $side): void
    {
        if (JubelioStockSync::isSenderSide($side)) {
            $transaction->increment('submit_a_count');
        } else {
            $transaction->increment('submit_b_count');
        }
    }

    private function clearAttempt(Transaction $transaction, int $side): void
    {
        if (JubelioStockSync::isSenderSide($side)) {
            if ($transaction->a_submit_by) {
                return;
            }
            $transaction->update(['submit_a_count' => 0]);
        } else {
            if ($transaction->b_submit_by) {
                return;
            }
            $transaction->update(['submit_b_count' => 0]);
        }
    }

    private function recordPushAudit(
        Transaction $transaction,
        int $side,
        int $warehouseId,
        string $outcome,
        ?string $message = null,
        ?int $referenceId = null,
    ): void {
        if ($warehouseId <= 0) {
            return;
        }

        app(TransactionJubelioStockPushRecorder::class)->record(
            $transaction,
            $side,
            $warehouseId,
            $outcome,
            $message,
            $referenceId,
        );
    }

    private function logOutcome(Transaction $transaction, int $side, ?int $status, ?string $body, string $outcome): void
    {
        $skus = $transaction->relationLoaded('details')
            ? $transaction->details
                ->filter(fn ($row) => (float) $row->quantity !== 0.0)
                ->map(fn ($row) => $row->item?->code)
                ->filter()
                ->values()
                ->all()
            : [];

        $context = [
            'transaction_id' => $transaction->id,
            'invoice' => $transaction->invoice,
            'side' => $side,
            'http_status' => $status,
            'outcome' => $outcome,
            'item_codes' => $skus,
            'body' => $body !== null ? Str::limit($body, 500) : null,
        ];

        if ($outcome === JubelioAdjustmentResponse::OUTCOME_CREATED) {
            Log::info('Jubelio stock adjustment created.', $context);
        } elseif ($outcome === JubelioAdjustmentResponse::OUTCOME_FAILED) {
            Log::error('Jubelio stock adjustment failed.', $context);
        } else {
            Log::warning('Jubelio stock adjustment status unclear.', $context);
        }
    }
}
