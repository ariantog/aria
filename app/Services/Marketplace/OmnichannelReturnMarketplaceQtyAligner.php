<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;

/**
 * Align native RETURN matched rows with marketplace return shadow/webhook quantities (partial returns).
 */
class OmnichannelReturnMarketplaceQtyAligner
{
    public function __construct(
        private OmnichannelPostSellLineResolver $lineResolver,
    ) {}

    /**
     * @return array<string, float> uppercase SKU => qty
     */
    public function quantityOverlayBySku(MarketplaceChannelOrder $order): array
    {
        $overlayLines = $this->lineResolver->persistedLinesForOrder($order);
        if ($overlayLines === []) {
            $overlayLines = $this->lineResolver->linesForOrder($order, allowLiveMarketplaceApi: true);
        }

        $bySku = [];
        foreach ($overlayLines as $line) {
            $sku = strtoupper(trim((string) ($line['sku'] ?? '')));
            $qty = (float) ($line['qty'] ?? 0);
            if ($sku === '' || $qty <= 0) {
                continue;
            }
            $bySku[$sku] = ($bySku[$sku] ?? 0) + $qty;
        }

        return $bySku;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public function alignMatchedItems(MarketplaceChannelOrder $order, array $items): array
    {
        $overlay = $this->quantityOverlayBySku($order);
        if ($overlay === []) {
            return $items;
        }

        $aligned = [];
        foreach ($items as $row) {
            $code = strtoupper(trim((string) ($row['code'] ?? '')));
            if ($code !== '' && isset($overlay[$code])) {
                $qty = (float) $overlay[$code];
                if ($qty <= 0) {
                    continue;
                }
                $unit = (float) ($row['price'] ?? 0);
                $row['quantity'] = $qty;
                $row['subtotal'] = round($unit * $qty, 2);
            }
            $aligned[] = $row;
        }

        return $aligned !== [] ? $aligned : $items;
    }
}