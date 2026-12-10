<?php

namespace App\Services\Marketplace;

/**
 * Build CTS-style per-line money columns from marketplace JSON + resolved sell lines.
 */
class OmnichannelOrderDataExportFinancialBuilder
{
    /**
     * @param  list<array{sku: string, qty: float, unit_price: float, line_key: string}>  $catalogLines
     * @param  array{
     *     grand_total: float|null,
     *     order_diskon: float,
     *     diskon_lainnya: float,
     *     potongan_biaya: float,
     *     biaya_lainnya: float,
     *     ongkir: float,
     *     asuransi: float,
     *     pajak: float,
     * }  $orderFees
     * @return list<array{
     *     qty: int,
     *     harga: float,
     *     diskon: float,
     *     pajak: float,
     *     diskon_lainnya: float,
     *     potongan_biaya: float,
     *     biaya_lainnya: float,
     *     ongkir: float,
     *     asuransi: float,
     *     total: float,
     *     grand_total: float,
     * }>
     */
    public function allocateLines(array $catalogLines, array $orderFees): array
    {
        if ($catalogLines === []) {
            return [];
        }

        $weights = [];
        $grossSum = 0.0;
        foreach ($catalogLines as $index => $line) {
            $qty = max(1, (int) round((float) ($line['qty'] ?? 0)));
            $unit = max(0.0, (float) ($line['unit_price'] ?? 0));
            $gross = $unit * $qty;
            $weights[$index] = $gross;
            $grossSum += $gross;
        }

        if ($grossSum <= 0) {
            $grossSum = (float) count($catalogLines);
            foreach ($weights as $i => $_w) {
                $weights[$i] = 1.0;
            }
        }

        $grand = $orderFees['grand_total'];
        if ($grand === null || $grand < 0) {
            $grand = $grossSum
                - (float) $orderFees['order_diskon']
                - (float) $orderFees['diskon_lainnya']
                - (float) $orderFees['potongan_biaya']
                - (float) $orderFees['biaya_lainnya']
                + (float) $orderFees['ongkir']
                + (float) $orderFees['asuransi']
                + (float) $orderFees['pajak'];
        }

        $rows = [];
        foreach ($catalogLines as $index => $line) {
            $qty = max(1, (int) round((float) ($line['qty'] ?? 0)));
            $harga = round(max(0.0, (float) ($line['unit_price'] ?? 0)), 2);
            $share = $weights[$index] / $grossSum;

            $diskon = $this->singleLineFee((float) $orderFees['order_diskon'], $share, count($catalogLines), $index);
            $diskonLainnya = round((float) $orderFees['diskon_lainnya'] * $share, 10);
            $potongan = round((float) $orderFees['potongan_biaya'] * $share, 10);
            $biayaLainnya = round((float) $orderFees['biaya_lainnya'] * $share, 10);
            $ongkir = round((float) $orderFees['ongkir'] * $share, 10);
            $asuransi = round((float) $orderFees['asuransi'] * $share, 10);
            $pajak = round((float) $orderFees['pajak'] * $share, 10);

            $lineGross = $harga * $qty;
            $total = round(
                $lineGross - $diskon - $diskonLainnya - $potongan - $biayaLainnya,
                10,
            );

            $rows[] = [
                'qty' => $qty,
                'harga' => $harga,
                'diskon' => $diskon,
                'pajak' => $pajak,
                'diskon_lainnya' => $diskonLainnya,
                'potongan_biaya' => $potongan,
                'biaya_lainnya' => $biayaLainnya,
                'ongkir' => $ongkir,
                'asuransi' => $asuransi,
                'total' => $total,
                'grand_total' => round($grand, 10),
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>|null  $shopeeOrderRow
     * @param  list<array{sku: string, qty: float, amount: float|null}>  $lines
     * @return array{
     *     grand_total: float|null,
     *     order_diskon: float,
     *     diskon_lainnya: float,
     *     potongan_biaya: float,
     *     biaya_lainnya: float,
     *     ongkir: float,
     *     asuransi: float,
     *     pajak: float,
     * }
     */
    public function orderFeesFromShopeeRow(?array $shopeeOrderRow, array $lines, ?float $platformTotal): array
    {
        $fees = $this->emptyOrderFees($platformTotal);

        if (! is_array($shopeeOrderRow)) {
            $fees['_catalog'] = $this->catalogLinesFromResolved($lines);

            return $fees;
        }

        $fees['order_diskon'] = $this->sumNumericKeys($shopeeOrderRow, [
            'voucher_from_seller',
            'seller_discount',
            'seller_voucher',
        ]);

        $fees['diskon_lainnya'] = $this->sumNumericKeys($shopeeOrderRow, [
            'voucher_from_shopee',
            'coin_offset',
            'credit_card_promotion',
        ]);

        $fees['potongan_biaya'] = $this->sumNumericKeys($shopeeOrderRow, [
            'commission_fee',
            'service_fee',
            'seller_transaction_fee',
        ]);

        $fees['ongkir'] = $this->firstNumeric($shopeeOrderRow, [
            'actual_shipping_fee',
            'buyer_paid_shipping_fee',
            'shipping_fee',
        ]) ?? 0.0;

        $fees['asuransi'] = $this->firstNumeric($shopeeOrderRow, [
            'insurance_premium',
            'buyer_paid_insurance',
        ]) ?? 0.0;

        $lineList = $shopeeOrderRow['item_list'] ?? [];
        if (is_array($lineList) && $lineList !== []) {
            $fees['_catalog'] = $this->catalogLinesFromShopeeItemList($lineList, $lines);
        } else {
            $fees['_catalog'] = $this->catalogLinesFromResolved($lines);
        }

        return $fees;
    }

    /**
     * @param  array<string, mixed>|null  $tiktokOrderRow
     * @param  list<array{sku: string, qty: float, amount: float|null}>  $lines
     * @return array<string, mixed>
     */
    public function orderFeesFromTikTokRow(?array $tiktokOrderRow, array $lines, ?float $platformTotal): array
    {
        $fees = $this->emptyOrderFees($platformTotal);

        if (! is_array($tiktokOrderRow)) {
            $fees['_catalog'] = $this->catalogLinesFromResolved($lines);

            return $fees;
        }

        $payment = is_array($tiktokOrderRow['payment'] ?? null) ? $tiktokOrderRow['payment'] : $tiktokOrderRow;

        $fees['order_diskon'] = $this->sumNumericKeys($payment, [
            'seller_discount',
            'platform_discount',
            'product_discount',
        ]);

        $fees['potongan_biaya'] = $this->sumNumericKeys($payment, [
            'platform_commission',
            'transaction_fee',
            'service_fee',
        ]);

        $fees['ongkir'] = $this->firstNumeric($payment, [
            'shipping_fee',
            'original_shipping_fee',
        ]) ?? 0.0;

        $fees['_catalog'] = $this->catalogLinesFromTikTokRow($tiktokOrderRow, $lines);

        return $fees;
    }

    /**
     * @param  list<array{sku: string, qty: float, amount: float|null}>  $lines
     * @return list<array{sku: string, qty: float, unit_price: float, line_key: string}>
     */
    public function catalogLinesFromResolved(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $sku = strtoupper(trim((string) ($line['sku'] ?? '')));
            if ($sku === '') {
                continue;
            }
            $qty = max(1, (int) round((float) ($line['qty'] ?? 0)));
            $amount = isset($line['amount']) ? (float) $line['amount'] : null;
            $unit = $amount !== null && $qty > 0 ? $amount / $qty : ($amount ?? 0.0);

            $out[] = [
                'sku' => $sku,
                'qty' => (float) $qty,
                'unit_price' => max(0.0, $unit),
                'line_key' => $sku,
            ];
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $itemList
     * @param  list<array{sku: string, qty: float, amount: float|null}>  $fallbackLines
     * @return list<array{sku: string, qty: float, unit_price: float, line_key: string}>
     */
    private function catalogLinesFromShopeeItemList(array $itemList, array $fallbackLines): array
    {
        $builder = app(ShopeeOrderLineSummary::class);
        $parsed = $builder->fromOrderRow(['item_list' => $itemList]);
        $out = [];

        foreach ($parsed['lines'] as $row) {
            $sku = strtoupper(trim((string) ($row['sku'] ?? '')));
            $qty = max(1, (int) round((float) ($row['qty'] ?? 0)));
            if ($sku === '') {
                continue;
            }
            $unit = $qty > 0 ? ((float) ($row['amount'] ?? 0)) / $qty : 0.0;

            foreach ($itemList as $raw) {
                if (! is_array($raw)) {
                    continue;
                }
                $rawSku = strtoupper(trim((string) ($raw['model_sku'] ?? $raw['item_sku'] ?? '')));
                if ($rawSku !== $sku) {
                    continue;
                }
                if (isset($raw['model_original_price']) && is_numeric($raw['model_original_price'])) {
                    $unit = (float) $raw['model_original_price'];
                }
                break;
            }

            $out[] = [
                'sku' => $sku,
                'qty' => (float) $qty,
                'unit_price' => max(0.0, $unit),
                'line_key' => $sku,
            ];
        }

        if ($out === []) {
            return $this->catalogLinesFromResolved($fallbackLines);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $orderRow
     * @param  list<array{sku: string, qty: float, amount: float|null}>  $fallbackLines
     * @return list<array{sku: string, qty: float, unit_price: float, line_key: string}>
     */
    private function catalogLinesFromTikTokRow(array $orderRow, array $fallbackLines): array
    {
        $summary = app(TikTokOrderLineSummary::class)->fromOrderDetailResponse(['data' => ['order_list' => [$orderRow]]]);
        if ($summary === []) {
            return $this->catalogLinesFromResolved($fallbackLines);
        }

        $out = [];
        foreach ($summary as $row) {
            $sku = strtoupper(trim((string) ($row['sku'] ?? '')));
            if ($sku === '') {
                continue;
            }
            $qty = max(1, (int) round((float) ($row['qty'] ?? 0)));
            $amount = isset($row['amount']) ? (float) $row['amount'] : 0.0;
            $unit = $qty > 0 ? $amount / $qty : 0.0;
            $out[] = [
                'sku' => $sku,
                'qty' => (float) $qty,
                'unit_price' => max(0.0, $unit),
                'line_key' => $sku,
            ];
        }

        return $out;
    }

    /**
     * @return array{
     *     grand_total: float|null,
     *     order_diskon: float,
     *     diskon_lainnya: float,
     *     potongan_biaya: float,
     *     biaya_lainnya: float,
     *     ongkir: float,
     *     asuransi: float,
     *     pajak: float,
     * }
     */
    private function emptyOrderFees(?float $platformTotal): array
    {
        return [
            'grand_total' => $platformTotal,
            'order_diskon' => 0.0,
            'diskon_lainnya' => 0.0,
            'potongan_biaya' => 0.0,
            'biaya_lainnya' => 0.0,
            'ongkir' => 0.0,
            'asuransi' => 0.0,
            'pajak' => 0.0,
        ];
    }

    /**
     * @param  array<string, mixed>  $bag
     * @param  list<string>  $keys
     */
    private function sumNumericKeys(array $bag, array $keys): float
    {
        $sum = 0.0;
        foreach ($keys as $key) {
            if (! isset($bag[$key]) || ! is_numeric($bag[$key])) {
                continue;
            }
            $value = (float) $bag[$key];
            if ($value > 0) {
                $sum += $value;
            }
        }

        return round($sum, 2);
    }

    /**
     * @param  array<string, mixed>  $bag
     * @param  list<string>  $keys
     */
    private function firstNumeric(array $bag, array $keys): ?float
    {
        foreach ($keys as $key) {
            if (! isset($bag[$key]) || ! is_numeric($bag[$key])) {
                continue;
            }

            return (float) $bag[$key];
        }

        return null;
    }

    private function singleLineFee(float $amount, float $share, int $lineCount, int $index): float
    {
        if ($amount <= 0) {
            return 0.0;
        }

        if ($lineCount === 1) {
            return round($amount, 2);
        }

        return round($amount * $share, 2);
    }
}