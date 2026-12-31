<?php

namespace App\Services\Marketplace;

use App\Actions\Jubelio\AdjustStock;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Jubelio\JubelioStockSync;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * After a successful FLEXI staging MOVE: optional Jubelio hub sync (both sides) and TikTok listing push.
 *
 * Failures are logged only — the Aria MOVE is never rolled back.
 */
class ShopeeFlexiStagingMovePostSync
{
    public function __construct(
        private OmnichannelFlexiStagingMovePostSyncSettings $settings,
        private AdjustStock $adjustStock,
        private MarketplaceListingStockPusher $listingPusher,
    ) {}

    public function afterSuccessfulMove(
        int $moveId,
        ?string $orderRef = null,
        string $trigger = MarketplaceListingStockPusher::TRIGGER_FLEXI_STAGING_MOVE,
    ): void {
        if ($moveId <= 0) {
            return;
        }

        if (! $this->settings->jubelioEnabled() && ! $this->settings->tiktokEnabled()) {
            return;
        }

        $transaction = Transaction::query()
            ->with(['details.item', 'sender', 'receiver'])
            ->find($moveId);

        if ($transaction === null || (int) $transaction->type !== Transaction::TYPE_MOVE) {
            return;
        }

        if ($this->settings->jubelioEnabled()) {
            try {
                $this->pushJubelioBothSides($transaction);
            } catch (Throwable $e) {
                Log::warning('FLEXI staging move Jubelio post-sync failed', [
                    'move_id' => $moveId,
                    'order_ref' => $orderRef,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        if ($this->settings->tiktokEnabled()) {
            try {
                $this->pushTikTokListings(
                    $transaction,
                    [(int) $transaction->sender_id, (int) $transaction->receiver_id],
                    $orderRef,
                    $trigger,
                );
            } catch (Throwable $e) {
                Log::warning('FLEXI staging move TikTok listing post-sync failed', [
                    'move_id' => $moveId,
                    'order_ref' => $orderRef,
                    'message' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * TikTok / Tokopedia only, at the gudang that received the units.
     */
    public function pushTikTokListingsAtReceiver(int $moveId, ?string $orderRef, string $trigger): void
    {
        $transaction = Transaction::query()->with('details')->find($moveId);
        if ($transaction === null) {
            return;
        }

        $this->pushTikTokListings($transaction, [(int) $transaction->receiver_id], $orderRef, $trigger);
    }

    private function pushJubelioBothSides(Transaction $transaction): void
    {
        if (! config('services.jubelio.active')) {
            return;
        }

        $senderId = (int) $transaction->sender_id;
        $receiverId = (int) $transaction->receiver_id;

        $this->runAsTransactionUser($transaction, function () use ($transaction, $senderId, $receiverId): void {
            if ($senderId > 0
                && ! $transaction->a_submit_by
                && ! $transaction->hasSyncWarningA()
                && Jubeliosync::query()->where('warehouse_id', $senderId)->exists()) {
                $this->pushJubelioSide(
                    $transaction,
                    JubelioStockSync::SIDE_SENDER,
                    JubelioStockSync::ADJUST_DEDUCT,
                    JubelioStockSync::WAREHOUSE_SENDER,
                );
                $transaction->refresh();
            }

            if ($receiverId > 0
                && ! $transaction->b_submit_by
                && ! $transaction->hasSyncWarningB()
                && Jubeliosync::query()->where('warehouse_id', $receiverId)->exists()) {
                $this->pushJubelioSide(
                    $transaction->fresh(['details.item', 'sender', 'receiver']),
                    JubelioStockSync::SIDE_RECEIVER,
                    JubelioStockSync::ADJUST_ADD,
                    JubelioStockSync::WAREHOUSE_RECEIVER,
                );
            }
        });
    }

    private function runAsTransactionUser(Transaction $transaction, callable $callback): void
    {
        if (Auth::check()) {
            $callback();

            return;
        }

        $userId = $transaction->user_id ?? Transaction::resolveJubelioCronUserId();
        if ($userId === null) {
            $callback();

            return;
        }

        $guard = Auth::guard();
        $previous = $guard->user();
        $actor = User::query()->find((int) $userId);
        if ($actor === null) {
            $actor = new User;
            $actor->forceFill(['id' => (int) $userId]);
        }
        $guard->setUser($actor);

        try {
            $callback();
        } finally {
            if ($previous !== null) {
                $guard->setUser($previous);
            } else {
                $guard->logout();
            }
        }
    }

    private function pushJubelioSide(
        Transaction $transaction,
        int $side,
        int $adjustType,
        int $whType,
    ): void {
        try {
            $result = $this->adjustStock->execute($transaction, $side, $adjustType, $whType);
            if (! ($result['success'] ?? false)) {
                Log::warning('FLEXI staging move Jubelio side not successful', [
                    'transaction_id' => $transaction->id,
                    'side' => $side,
                    'message' => $result['message'] ?? 'unknown',
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('FLEXI staging move Jubelio adjust failed', [
                'transaction_id' => $transaction->id,
                'side' => $side,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  list<int>  $warehouseIds
     */
    private function pushTikTokListings(
        Transaction $transaction,
        array $warehouseIds,
        ?string $orderRef,
        string $trigger,
    ): void {
        if (min($warehouseIds) <= 0) {
            return;
        }

        $itemIds = [];
        foreach ($transaction->details as $detail) {
            $itemId = (int) ($detail->item_id ?? 0);
            if ($itemId > 0) {
                $itemIds[] = $itemId;
            }
        }
        $itemIds = array_values(array_unique($itemIds));
        if ($itemIds === []) {
            return;
        }

        $channel = MarketplaceWarehouseSync::CHANNEL_TIKTOK;

        foreach ($itemIds as $itemId) {
            $item = Item::query()->find($itemId);
            if ($item === null) {
                continue;
            }

            foreach ($warehouseIds as $warehouseId) {
                $this->listingPusher->pushAllChannelsForItemAtWarehouse(
                    $item,
                    $warehouseId,
                    $trigger,
                    $orderRef,
                    $channel,
                );
            }
        }
    }
}
