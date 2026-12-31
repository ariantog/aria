<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\WarehouseItem;

/**
 * FLEXI units that did not make it into the FLEXI gudang. Minta AWB still succeeds at Shopee when the
 * original gudang is short, so the order keeps a warning until its MOVE is posted (ari, 2026-12-31).
 */
class ShopeeFlexiPickupStock
{
    public function __construct(
        private ShopeeFlexiStagingWarehouse $stagingWarehouse,
        private ShopeeFlexiSellItemMatcher $itemMatcher,
        private OmnichannelPostSellLineResolver $lineResolver,
    ) {}

    /**
     * Derived from stock and MOVE on every call, so it disappears by itself once the MOVE exists.
     */
    public function missingMoveWarning(MarketplaceChannelOrder $order): ?string
    {
        if (! (bool) config('marketplace.flexi.auto_staging_move', true)
            || ! $this->moveWasDue($order)
            || ShopeeFlexiStagingMovePoster::moveExistsForOrder((string) $order->order_ref)) {
            return null;
        }

        $pickupId = (int) ($order->aria_warehouse_id ?? 0);
        $staging = $this->stagingWarehouse->resolveWarehouse();
        if ($staging !== null && (int) $staging->id === $pickupId) {
            return null;
        }

        // Minta AWB and the handover button post the MOVE; after the handover only the FLEXI page still can.
        $retry = filled($order->ready_to_ship_cleared_at ?? null)
            ? 'buat MOVE dari halaman FLEXI orders setelah order COMPLETED.'
            : 'klik Minta AWB lagi atau Sudah diserahkan kurir.';

        if ($pickupId <= 0 || $staging === null) {
            return ($pickupId <= 0 ? 'Gudang order' : 'Gudang FLEXI')
                .' belum dipetakan. Unit belum dipindah ke gudang FLEXI. Betulkan mapping, lalu '.$retry;
        }

        $matched = $this->itemMatcher->matchLines($this->lineResolver->persistedLinesForOrder($order));
        $short = $matched['error'] === null ? $this->shortage($pickupId, $matched['items']) : null;

        return $short !== null
            ? 'Stok gudang asal kurang: '.$short.'. Unit belum dipindah ke gudang FLEXI. Betulkan stok, lalu '.$retry
            : 'Unit belum dipindah ke gudang FLEXI, '.$retry;
    }

    /**
     * @param  list<array<string, mixed>>  $items  Rows of {@see ShopeeFlexiSellItemMatcher::matchLines()}
     * @return string|null "SKU-A (ada 1, butuh 2)"; null = enough stock
     */
    public function shortage(int $warehouseId, array $items): ?string
    {
        $needed = [];
        $codes = [];
        foreach ($items as $row) {
            $itemId = (int) ($row['itemId'] ?? 0);
            $needed[$itemId] = ($needed[$itemId] ?? 0.0) + (float) ($row['quantity'] ?? 0);
            $codes[$itemId] = (string) ($row['code'] ?? '#'.$itemId);
        }

        $available = WarehouseItem::query()
            ->where('warehouse_id', $warehouseId)
            ->whereIn('item_id', array_keys($needed))
            ->pluck('quantity', 'item_id');

        $short = [];
        foreach ($needed as $itemId => $qty) {
            $have = (float) ($available[$itemId] ?? 0);
            if ($itemId > 0 && $qty > $have) {
                $short[] = $codes[$itemId].' (ada '.$this->number($have).', butuh '.$this->number($qty).')';
            }
        }

        return $short === [] ? null : implode(', ', $short);
    }

    /** The moments that post the MOVE: AWB ready after Minta, scan / Lewati scan, Sudah diserahkan kurir. */
    private function moveWasDue(MarketplaceChannelOrder $order): bool
    {
        return filled($order->awb_document_ready_at ?? null)
            || filled($order->awb_printed_at ?? null)
            || filled($order->awb_scanned_at ?? null)
            || filled($order->ready_to_ship_cleared_at ?? null);
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
