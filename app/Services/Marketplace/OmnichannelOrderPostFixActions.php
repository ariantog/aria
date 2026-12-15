<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\Jubelioorder;
use App\Models\MarketplaceChannelOrder;
use App\Models\Omnichannel;
use App\Models\Transaction;
use App\Models\User;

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
    public function forOrder(MarketplaceChannelOrder $order, ?string $blockReason, array $lines, ?User $viewer = null): array
    {
        $channel = strtolower((string) $order->channel);
        $warehouseId = (int) ($order->aria_warehouse_id ?? 0);
        $orderRef = trim((string) $order->order_ref);
        $invoice = trim((string) ($order->expected_sell_invoice ?? ''));
        if ($invoice === '') {
            $invoice = app(OmnichannelPostSellEligibility::class)->resolveInvoice($order);
        }

        if ($blockReason === null || trim($blockReason) === '') {
            return $this->dedupe(array_merge(
                $this->actionsForWrongWarehouseReservations($order, $channel, $viewer),
                $this->actionsForJubelioGhostQueue($order, $channel, $invoice, $viewer),
            ));
        }

        $reason = trim($blockReason);
        $actions = [];

        if (str_contains($reason, 'Transaction sudah ada')) {
            if (app(OmnichannelOnOrderStaleReservationRelease::class)->orderHasStaleReservations($order)) {
                $actions[] = $this->action(
                    'release-stale-on-order-reservations',
                    'Hapus reservasi usang (order ini)',
                    route('omnichannel.orders.release-stale-on-order-reservations', [
                        'channel' => $channel,
                        'orderRef' => $orderRef,
                    ]),
                    'primary',
                    'SELL sudah terpost — hapus baris reservasi untuk order ini, lalu reconcile SKU bila on_order masih salah.',
                    'post',
                );
            }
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

        if (str_contains($reason, OmnichannelPostSellEligibility::REJECT_JUBELIO_QUEUE)) {
            $actions = array_merge($actions, $this->actionsForJubelioQueueBlock($order, $channel, $invoice, $viewer));
        }

        if (str_contains($reason, 'Baris item tidak ditemukan')) {
            if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE && $orderRef !== '') {
                $actions[] = $this->action(
                    'shopee-order-detail',
                    'Order detail',
                    route('omnichannel.shopee.show', $orderRef),
                    'primary',
                    'Buka order detail Shopee lalu Ambil data terbaru untuk muat API live dan baris post.',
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
                $this->marketplaceItemLinkUrl($channel, $warehouseId, null, $q),
                'primary',
            );
        }

        $actions = array_merge(
            $actions,
            $this->actionsForWrongWarehouseReservations($order, $channel, $viewer),
            $this->actionsForJubelioGhostQueue($order, $channel, $invoice, $viewer),
        );

        return $this->dedupe($actions);
    }

    /**
     * @return list<FixAction>
     */
    private function actionsForWrongWarehouseReservations(
        MarketplaceChannelOrder $order,
        string $urlChannel,
        ?User $viewer,
    ): array {
        if ($viewer === null) {
            return [];
        }

        if (! Omnichannel::userCanOrders($viewer) && ! Omnichannel::userCanTools($viewer)) {
            return [];
        }

        if (app(MarketplaceSellPostGuard::class)->nativeAlreadyPosted($order)) {
            return [];
        }

        $realign = app(MarketplaceShopeePickupOnOrderRealign::class);
        if (! $realign->enabledForOrder($order)) {
            return [];
        }

        $toWarehouseId = (int) ($order->aria_warehouse_id ?? 0);
        if ($toWarehouseId <= 0) {
            return [];
        }

        if ($realign->distinctReservationWarehouseIdsOtherThan($order, $toWarehouseId) === []) {
            return [];
        }

        $urlChannel = strtolower(trim($urlChannel));

        return [
            $this->action(
                'realign-pickup-on-order',
                'Pindahkan reservasi ke gudang order',
                route('omnichannel.orders.realign-pickup-on-order', [
                    'channel' => $urlChannel,
                    'orderRef' => (string) $order->order_ref,
                ]),
                'primary',
                'Pindahkan reservasi on_order dari gudang pickup lama ke gudang yang dipetakan pada order ini.',
                'post',
            ),
        ];
    }

    /**
     * @return list<FixAction>
     */
    private function actionsForJubelioGhostQueue(
        MarketplaceChannelOrder $order,
        string $urlChannel,
        string $invoice,
        ?User $viewer,
    ): array {
        if ($invoice === '' || $viewer === null || ! Omnichannel::userCanTools($viewer)) {
            return [];
        }

        $ghost = app(MarketplaceSellPostGuard::class)->findGhostJubelioSellForInvoice($invoice);
        if ($ghost === null) {
            return [];
        }

        return [
            $this->action(
                'reset-jubelio-ghost',
                'Reset antrian Jubelio (ghost success)',
                route('omnichannel.orders.reset-jubelio-ghost-queue', [
                    'channel' => $urlChannel,
                    'orderRef' => (string) $order->order_ref,
                ]),
                'primary',
                'Antrian SUCCESS tanpa transaksi SELL di Aria — kembalikan ke pending lalu refresh status native.',
                'post',
            ),
            $this->action(
                'jubelio-ghost-detail',
                'Detail antrian Jubelio',
                route('jubelio.show', (int) $ghost->id),
                'secondary',
            ),
        ];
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
                $this->marketplaceItemLinkUrl(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, $warehouseId, $item, $searchQ),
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
                $this->marketplaceItemLinkUrl(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, $warehouseId, $item, $searchQ),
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
                $this->marketplaceItemLinkUrl($channel, $warehouseId, $item, $searchQ),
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
                $this->marketplaceItemLinkUrl($channel, $warehouseId, $item, $searchQ),
                'primary',
            );
        }

        return $actions;
    }

    /**
     * @return list<FixAction>
     */
    private function actionsForJubelioQueueBlock(
        MarketplaceChannelOrder $order,
        string $urlChannel,
        string $invoice,
        ?User $viewer,
    ): array {
        if ($invoice === '') {
            return [];
        }

        $actions = [];
        $jubelioId = Jubelioorder::query()
            ->where('type', 'SELL')
            ->where('invoice', $invoice)
            ->orderByDesc('id')
            ->value('id');
        if ($jubelioId !== null) {
            $actions[] = $this->action(
                'jubelio-queue-edit',
                'Edit baris antrian Jubelio',
                route('jubelio.show', (int) $jubelioId),
                'primary',
                'Hand-off ke native atau edit status/error pada detail Jubelio.',
            );
        }
        $actions[] = $this->action(
            'jubelio-queue',
            'Antrean Jubelio',
            route('jubelio.index', ['invoice' => $invoice]),
            'secondary',
        );

        if ($viewer !== null && Omnichannel::userCanTools($viewer)) {
            $actions[] = $this->action(
                'defer-jubelio-native',
                'Lepas antrean Jubelio → native',
                route('omnichannel.orders.defer-jubelio-for-native', [
                    'channel' => $urlChannel,
                    'orderRef' => (string) $order->order_ref,
                ]),
                'secondary',
                'Selesaikan baris antrian Jubelio tanpa transaksi Jubelio agar native post dapat lanjut.',
                'post',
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

    /**
     * Prefer per-SKU Shopee / TikTok tab; fall back to omnichannel Item links hub when SKU unknown.
     */
    public function marketplaceItemLinkUrl(
        string $channel,
        int $warehouseId,
        ?Item $item,
        ?string $sku,
    ): string {
        $skuNorm = $sku !== null ? strtoupper(trim($sku)) : '';

        if ($item === null && $skuNorm !== '') {
            $item = Item::findByCodeOrLegacySku($skuNorm);
        }

        if ($item !== null) {
            $tabUrl = $item->marketplaceChannelLinkUrl($channel);
            if ($tabUrl !== null) {
                return $tabUrl;
            }
        }

        return $this->itemLinksHubUrl($warehouseId, $channel, $skuNorm !== '' ? $skuNorm : null);
    }

    private function itemLinksHubUrl(int $warehouseId, string $channel, ?string $q): string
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
