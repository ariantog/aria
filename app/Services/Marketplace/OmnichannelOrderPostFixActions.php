<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;

/**
 * Actionable maintainer links for native post block reasons (order detail stock panel).
 *
 * @phpstan-type FixAction array{id: string, label: string, url: string, style: 'primary'|'secondary', description?: string, method?: 'get'|'post'}
 */
class OmnichannelOrderPostFixActions
{
    /**
     * @param  list<array<string, mixed>>  $lines  Presented line rows (match_error, marketplace_sku, item_id, …)
     * @return list<FixAction>
     */
    public function forOrder(MarketplaceChannelOrder $order, ?string $blockReason, array $lines): array
    {
        if ($blockReason === null || trim($blockReason) === '') {
            return [];
        }

        $reason = trim($blockReason);
        $channel = strtolower((string) $order->channel);
        $warehouseId = (int) ($order->aria_warehouse_id ?? 0);
        $orderRef = trim((string) $order->order_ref);
        $invoice = trim((string) ($order->expected_sell_invoice ?? ''));
        if ($invoice === '') {
            $invoice = app(OmnichannelPostSellEligibility::class)->resolveInvoice($order);
        }

        $actions = [];

        if (str_contains($reason, 'Transaction sudah ada')) {
            if ($invoice !== '') {
                $actions[] = $this->action(
                    'transactions-invoice',
                    'Buka transaksi / reconcile',
                    route('transactions.index', [
                        'type' => Transaction::TYPE_SELL,
                        'invoice' => $invoice,
                    ]),
                    'primary',
                    'Cari SELL dengan invoice '.$invoice,
                );
                $actions[] = $this->action(
                    'jubelio-invoice',
                    'Antrean Jubelio',
                    route('jubelio.index', ['invoice' => $invoice]),
                    'secondary',
                );
            }
        }

        if (str_contains($reason, 'Baris item tidak ditemukan')) {
            if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE && $orderRef !== '') {
                $actions[] = $this->action(
                    'shopee-shadow',
                    'Shadow compare / refresh line',
                    route('omnichannel.shopee.show', $orderRef),
                    'primary',
                    'Muat detail Shopee API untuk mengisi baris post.',
                );
            }
            $actions[] = $this->action(
                'prefetch-lines-help',
                'Prefetch baris post (CLI)',
                route('omnichannel.settings.index'),
                'secondary',
                'SSH: php artisan omnichannel:prefetch-post-sell-lines — atau dry-run harness di Settings.',
            );
        }

        if (str_contains($reason, 'Stok tidak cukup') || str_contains(mb_strtolower($reason), 'stok tidak cukup')) {
            $firstWithItem = $this->firstLineWithItemId($lines);
            if ($firstWithItem !== null) {
                $itemId = (int) ($firstWithItem['item_id'] ?? 0);
                if ($itemId > 0) {
                    $actions[] = $this->action(
                        'stock-check',
                        'Cek stok gudang',
                        route('jubelio.stock.cek', ['item_id' => $itemId]),
                        'primary',
                    );
                }
            }
            $actions[] = $this->action(
                'txn-buy',
                'Buat transaksi stok (beli)',
                route('transactions.create', ['type' => 'buy']),
                'secondary',
            );
            $actions[] = $this->action(
                'txn-move',
                'Buat transaksi stok (pindah)',
                route('transactions.create', ['type' => 'move']),
                'secondary',
            );
        }

        if (str_contains($reason, 'Jubelio queue')) {
            if ($invoice !== '') {
                $actions[] = $this->action(
                    'jubelio-queue',
                    'Antrean Jubelio',
                    route('jubelio.index', ['invoice' => $invoice]),
                    'primary',
                );
            }
            if ($orderRef !== '' && $channel !== '') {
                $urlChannel = $channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK
                    && strtoupper((string) ($order->commerce_platform ?? '')) === 'TOKOPEDIA'
                    ? 'tokopedia'
                    : $channel;
                $actions[] = $this->action(
                    'defer-jubelio-queue',
                    'Defer ke native',
                    route('omnichannel.orders.defer-jubelio-queue', [
                        'channel' => $urlChannel,
                        'orderRef' => $orderRef,
                    ]),
                    'secondary',
                    'Tandai antrian Jubelio pending untuk invoice native sebagai ditunda ke omnichannel (tanpa Jubelio cron). CLI: php artisan omnichannel:defer-jubelio-native-queue --invoice=…',
                    'post',
                );
            }
        }

        if (str_contains($reason, 'Gudang belum dipetakan') || str_contains($reason, 'Customer channel')) {
            $actions[] = $this->action(
                'warehouse-map',
                'Peta gudang / channel',
                route('omnichannel.settings.index'),
                'primary',
            );
        }

        if ($this->reasonLooksLikeSkuLinkBlock($reason)) {
            $q = $this->extractSkuFromReason($reason) ?? $this->firstLineSearchQuery($lines);
            $actions[] = $this->action(
                'item-links-order',
                'Hubungkan di Item links',
                $this->itemLinksUrl($warehouseId, $channel, $q),
                'primary',
            );
        }

        return $this->dedupe($actions);
    }

    /**
     * @param  array<string, mixed>  $rawLine
     * @return list<FixAction>
     */
    public function forLine(
        string $channel,
        int $warehouseId,
        array $rawLine,
        ?string $matchError,
        ?Item $item,
        bool $physicalShort,
    ): array {
        $channel = strtolower(trim($channel));
        $sku = strtoupper(trim((string) ($rawLine['sku'] ?? '')));
        $actions = [];

        if ($matchError !== null && $matchError !== '') {
            $actions = array_merge($actions, $this->actionsForMatchError($channel, $warehouseId, $rawLine, $matchError, $item, $sku));
        }

        if ($physicalShort && $item !== null) {
            $actions[] = $this->action(
                'stock-check-line-'.$item->id,
                'Cek stok gudang',
                route('jubelio.stock.cek', ['item_id' => $item->id]),
                'primary',
            );
            $actions[] = $this->action(
                'txn-buy-line-'.$item->id,
                'Buat transaksi stok (beli)',
                route('transactions.create', ['type' => 'buy']),
                'secondary',
            );
        }

        return $this->dedupe($actions);
    }

    /**
     * @param  array<string, mixed>  $rawLine
     * @return list<FixAction>
     */
    private function actionsForMatchError(
        string $channel,
        int $warehouseId,
        array $rawLine,
        string $matchError,
        ?Item $item,
        string $sku,
    ): array {
        $actions = [];
        $searchQ = $sku !== '' ? $sku : $this->extractSkuFromReason($matchError);

        if ($this->isShopeeUnlinkedError($matchError)) {
            $actions[] = $this->action(
                'item-links-shopee',
                'Hubungkan di Item links',
                $this->itemLinksUrl($warehouseId, MarketplaceWebhookRecorder::CHANNEL_SHOPEE, $searchQ),
                'primary',
                $this->shopeeIdHint($rawLine),
            );
            if ($item !== null) {
                $actions[] = $this->action(
                    'edit-shopee-ids-'.$item->id,
                    'Edit SKU (Shopee ids)',
                    $item->editUrl(),
                    'secondary',
                    'Isi shopee_item_id + shopee_model_id pada SKU ini.',
                );
            } elseif ($sku !== '') {
                $byCode = Item::query()
                    ->where(function ($q) use ($sku) {
                        $q->where('code', $sku)->orWhere('legacy_code', $sku);
                    })
                    ->orderBy('id')
                    ->first();
                if ($byCode !== null && MarketplaceUnlinkedItemsService::isShopeeUnlinked($byCode)) {
                    $actions[] = $this->action(
                        'edit-shopee-ids-'.$byCode->id,
                        'Edit SKU (Shopee ids)',
                        $byCode->editUrl(),
                        'secondary',
                    );
                }
            }
        } elseif ($this->isTikTokUnlinkedError($matchError)) {
            $actions[] = $this->action(
                'item-links-tiktok',
                'Hubungkan di Item links',
                $this->itemLinksUrl($warehouseId, MarketplaceWebhookRecorder::CHANNEL_TIKTOK, $searchQ),
                'primary',
            );
            if ($item !== null) {
                $actions[] = $this->action(
                    'edit-tiktok-ids-'.$item->id,
                    'Edit SKU (TikTok ids)',
                    $item->editUrl(),
                    'secondary',
                );
            }
        } elseif (str_contains($matchError, 'tidak cocok')) {
            $actions[] = $this->action(
                'item-links-mismatch',
                'Hubungkan di Item links',
                $this->itemLinksUrl($warehouseId, $channel, $searchQ),
                'primary',
            );
            if ($item !== null) {
                $actions[] = $this->action(
                    'edit-item-mismatch-'.$item->id,
                    'Edit SKU',
                    $item->editUrl(),
                    'secondary',
                );
            }
        } elseif (str_contains($matchError, 'Item tidak ditemukan') || str_contains($matchError, 'belum terhubung')) {
            $actions[] = $this->action(
                'item-links-generic',
                'Hubungkan di Item links',
                $this->itemLinksUrl($warehouseId, $channel, $searchQ),
                'primary',
            );
        }

        return $actions;
    }

    private function isShopeeUnlinkedError(string $error): bool
    {
        return str_contains($error, 'belum terhubung Shopee')
            || str_contains($error, 'SKU belum terhubung Shopee')
            || (str_contains($error, 'model_id') && str_contains($error, 'Shopee'));
    }

    private function isTikTokUnlinkedError(string $error): bool
    {
        return str_contains($error, 'tiktok_shop_sku_id')
            || str_contains($error, 'belum terhubung TikTok')
            || str_contains($error, 'TikTok Shop');
    }

    private function reasonLooksLikeSkuLinkBlock(string $reason): bool
    {
        if (str_contains($reason, 'Transaction sudah ada')) {
            return false;
        }
        if (str_contains($reason, 'Stok tidak cukup')) {
            return false;
        }
        if (str_contains($reason, 'Baris item tidak ditemukan')) {
            return false;
        }

        return $this->isShopeeUnlinkedError($reason)
            || $this->isTikTokUnlinkedError($reason)
            || str_contains($reason, 'tidak cocok')
            || str_contains($reason, 'SKU');
    }

    /**
     * @param  array<string, mixed>  $rawLine
     */
    private function shopeeIdHint(array $rawLine): ?string
    {
        $itemId = (int) ($rawLine['shopee_item_id'] ?? 0);
        $modelId = (int) ($rawLine['shopee_model_id'] ?? 0);
        if ($modelId <= 0 && $itemId <= 0) {
            return null;
        }

        $parts = [];
        if ($itemId > 0) {
            $parts[] = 'item_id '.$itemId;
        }
        if ($modelId > 0) {
            $parts[] = 'model_id '.$modelId;
        }

        return 'Shopee: '.implode(', ', $parts).' — tautkan di Item links lalu cek SKU.';
    }

    private function itemLinksUrl(int $warehouseId, string $channel, ?string $q): string
    {
        return route('omnichannel.item-links.index', array_filter([
            'warehouse_id' => $warehouseId > 0 ? $warehouseId : null,
            'channel' => $channel !== '' ? $channel : null,
            'q' => $q !== null && $q !== '' ? $q : null,
        ]));
    }

    private function extractSkuFromReason(string $text): ?string
    {
        if (preg_match('/SKU\s+([A-Z0-9][A-Z0-9\-_.\/]+)/i', $text, $m)) {
            return strtoupper(trim($m[1]));
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>|null
     */
    private function firstLineWithItemId(array $lines): ?array
    {
        foreach ($lines as $line) {
            if (! empty($line['item_id'])) {
                return $line;
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function firstLineSearchQuery(array $lines): ?string
    {
        foreach ($lines as $line) {
            $code = trim((string) ($line['item_code'] ?? ''));
            if ($code !== '') {
                return strtoupper($code);
            }
            $sku = trim((string) ($line['marketplace_sku'] ?? ''));
            if ($sku !== '') {
                return strtoupper($sku);
            }
        }

        return null;
    }

    /**
     * @return FixAction
     */
    private function action(
        string $id,
        string $label,
        string $url,
        string $style,
        ?string $description = null,
        string $method = 'get',
    ): array {
        $row = [
            'id' => $id,
            'label' => $label,
            'url' => $url,
            'style' => $style === 'secondary' ? 'secondary' : 'primary',
        ];
        if ($description !== null && $description !== '') {
            $row['description'] = $description;
        }
        if ($method === 'post') {
            $row['method'] = 'post';
        }

        return $row;
    }

    /**
     * @param  list<FixAction>  $actions
     * @return list<FixAction>
     */
    private function dedupe(array $actions): array
    {
        $seen = [];
        $out = [];
        foreach ($actions as $action) {
            $key = ($action['id'] ?? '').'|'.($action['url'] ?? '');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $action;
        }

        return $out;
    }
}
