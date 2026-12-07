<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Support\Facades\Schema;

/**
 * Per-return line keys excluded from native Verify RETURN (handled via Jubelio instead).
 */
class OmnichannelReturnLineExclusions
{
    public function columnReady(): bool
    {
        return Schema::hasColumn('marketplace_channel_orders', 'return_excluded_line_keys');
    }

    /**
     * @return list<string>
     */
    public function excludedKeys(MarketplaceChannelOrder $order): array
    {
        if (! $this->columnReady()) {
            return [];
        }

        $stored = $order->return_excluded_line_keys;
        if (! is_array($stored)) {
            return [];
        }

        $keys = [];
        foreach ($stored as $key) {
            if (! is_string($key)) {
                continue;
            }
            $trimmed = trim($key);
            if ($trimmed !== '' && strlen($trimmed) <= 191) {
                $keys[] = $trimmed;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * @param  list<string>  $keys
     */
    public function saveExcludedKeys(MarketplaceChannelOrder $order, array $keys): void
    {
        if (! $this->columnReady()) {
            throw new \RuntimeException('Return line exclusions are not available (run migrations).');
        }

        $normalized = [];
        foreach ($keys as $key) {
            if (! is_string($key)) {
                continue;
            }
            $trimmed = trim($key);
            if ($trimmed !== '' && strlen($trimmed) <= 191) {
                $normalized[] = $trimmed;
            }
        }

        $order->forceFill([
            'return_excluded_line_keys' => array_values(array_unique($normalized)),
        ])->save();
    }

    /**
     * Stable key for a resolved marketplace line row (shadow / webhook shape).
     *
     * @param  array<string, mixed>  $line
     */
    public function lineKey(string $channel, array $line): string
    {
        $channel = strtolower(trim($channel));

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $shopeeItemId = isset($line['shopee_item_id']) ? (int) $line['shopee_item_id'] : 0;
            $shopeeModelId = isset($line['shopee_model_id']) ? (int) $line['shopee_model_id'] : 0;
            if ($shopeeItemId > 0 && $shopeeModelId > 0) {
                return 'shopee:'.$shopeeItemId.':'.$shopeeModelId;
            }
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $productId = trim((string) ($line['tiktok_shop_product_id'] ?? ''));
            $skuId = trim((string) ($line['tiktok_shop_sku_id'] ?? ''));
            if ($productId !== '' && $skuId !== '') {
                return 'tiktok:'.$productId.':'.$skuId;
            }
        }

        return 'sku:'.strtoupper(trim((string) ($line['sku'] ?? '')));
    }

    /**
     * @param  list<array<string, mixed>>  $rawLines
     * @return list<array<string, mixed>>
     */
    public function filterRawLines(MarketplaceChannelOrder $order, array $rawLines): array
    {
        $excluded = array_flip($this->excludedKeys($order));
        if ($excluded === []) {
            return $rawLines;
        }

        $channel = (string) $order->channel;
        $out = [];
        foreach ($rawLines as $line) {
            if (! is_array($line)) {
                continue;
            }
            $key = $this->lineKey($channel, $line);
            if (isset($excluded[$key])) {
                continue;
            }
            $out[] = $line;
        }

        return $out;
    }

    /**
     * @return list<array{key: string, sku: string, qty: float, excluded: bool, item_code: ?string}>
     */
    public function previewLines(
        MarketplaceChannelOrder $order,
        OmnichannelPostSellLineResolver $lineResolver,
        OmnichannelPostSellItemMatcher $itemMatcher,
    ): array {
        $rawLines = $lineResolver->persistedLinesForOrder($order);
        if ($rawLines === []) {
            return [];
        }

        $excluded = array_flip($this->excludedKeys($order));
        $channel = (string) $order->channel;
        $shopRef = (string) ($order->shop_ref ?? '');
        $out = [];

        foreach ($rawLines as $line) {
            if (! is_array($line)) {
                continue;
            }
            $key = $this->lineKey($channel, $line);
            $sku = strtoupper(trim((string) ($line['sku'] ?? '')));
            $qty = (float) ($line['qty'] ?? 0);
            if ($sku === '' || $qty <= 0) {
                continue;
            }

            $itemCode = null;
            $match = $itemMatcher->match($channel, [$line], $shopRef);
            if ($match['error'] === null && ($match['items'][0]['code'] ?? null) !== null) {
                $itemCode = (string) $match['items'][0]['code'];
            }

            $out[] = [
                'key' => $key,
                'sku' => $sku,
                'qty' => $qty,
                'excluded' => isset($excluded[$key]),
                'item_code' => $itemCode,
            ];
        }

        return $out;
    }
}