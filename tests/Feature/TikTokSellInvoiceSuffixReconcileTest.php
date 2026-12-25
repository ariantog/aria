<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWarehouseSync;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Transaction;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceSellPostGuard;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['tiktok'],
        'marketplace.post_sell.fetch_tiktok_lines_on_post' => false,
    ]);
});

function seedTikTokSuffixReconcileOrder(string $orderRef = '587217622065645445'): MarketplaceChannelOrder
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    $item = Item::factory()->create([
        'code' => 'TT-LINK-SKU',
        'tiktok_shop_product_id' => 'PROD-999',
        'tiktok_shop_sku_id' => 'SKU-999',
        'price' => 50000,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    \App\Models\Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 32327,
        'jubelio_store_name' => 'TikTok Prod',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        'commerce_platform' => '',
        'shop_ref' => 'shop-cipher-1',
        'shop_cipher' => 'shop-cipher-1',
        'shop_name' => 'TikTok Test Shop',
        'platform_location_id' => '',
        'platform_warehouse_id' => 'WH-1',
        'platform_warehouse_name' => 'Online',
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
    ]);

    $order = createMarketplaceChannelOrder(array_merge(
        omnichannelSiapKirimSellPostExtras(),
        [
            'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            'order_ref' => $orderRef,
            'shop_ref' => 'shop-cipher-1',
            'order_status' => 'IN_TRANSIT',
            'aria_warehouse_id' => $warehouse->id,
            'last_event_at' => now(),
            'first_received_at' => now(),
            'marketplace_ordered_at' => now(),
        ],
    ));

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => 'shop-cipher-1',
        'idempotency_key' => 'tt-suffix-lines',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'line_items' => [
                    [
                        'seller_sku' => 'TT-LINK-SKU',
                        'quantity' => 1,
                        'product_id' => 'PROD-999',
                        'sku_id' => 'SKU-999',
                    ],
                ],
            ],
        ],
    ]);

    return $order;
}

it('resolveExistingSellInvoice matches jubelio suffixed TT invoice', function () {
    $orderRef = '586928090015303551';
    $order = seedTikTokSuffixReconcileOrder($orderRef);
    $suffixInvoice = 'TT-'.$orderRef.'-32327';

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $suffixInvoice,
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
    ]);

    $resolved = app(MarketplaceSellPostGuard::class)->resolveExistingSellInvoice($order);

    expect($resolved)->toBe($suffixInvoice);
});

it('native tiktok post skips and reconciles when suffixed sell invoice exists', function () {
    $orderRef = '587217622065645445';
    $order = seedTikTokSuffixReconcileOrder($orderRef);
    $suffixInvoice = 'TT-'.$orderRef.'-32327';

    $warehouseId = (int) $order->aria_warehouse_id;
    $customerId = (int) \App\Models\Jubeliosync::query()->where('warehouse_id', $warehouseId)->value('customer_id');

    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $suffixInvoice,
        'sender_id' => $warehouseId,
        'receiver_id' => $customerId,
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
    ]);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);

    expect($result['skipped'])->toBeTrue()
        ->and($result['posted'])->toBeFalse()
        ->and($result['error'])->toBe('Transaction sudah ada.')
        ->and($result['error'])->not->toContain('Stok tidak cukup')
        ->and($result['error'])->not->toContain('tiktok_shop_sku_id');

    $order->refresh();
    expect((int) $order->posted_transaction_id)->toBe((int) $txn->id);
});

it('resolveExistingSellInvoice matches TP suffix for tokopedia commerce platform', function () {
    $orderRef = '587339752188839754';
    $order = seedTikTokSuffixReconcileOrder($orderRef);
    $order->forceFill(['commerce_platform' => 'TOKOPEDIA'])->save();
    $suffixInvoice = 'TP-'.$orderRef.'-32327';

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $suffixInvoice,
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
    ]);

    $resolved = app(MarketplaceSellPostGuard::class)->resolveExistingSellInvoice($order->fresh());

    expect($resolved)->toBe($suffixInvoice);
});

it('resolveCanonicalSellInvoice returns suffixed TT when jubeliosync maps warehouse', function () {
    $orderRef = '588000111222333444';
    $order = seedTikTokSuffixReconcileOrder($orderRef);

    $invoice = app(MarketplaceSellPostGuard::class)->resolveCanonicalSellInvoice($order);

    expect($invoice)->toBe('TT-'.$orderRef.'-32327');
});

it('resolveCanonicalSellInvoice returns TP suffix for tokopedia commerce platform', function () {
    $orderRef = '588111222333444555';
    $order = seedTikTokSuffixReconcileOrder($orderRef);
    $order->forceFill(['commerce_platform' => 'TOKOPEDIA'])->save();

    $invoice = app(MarketplaceSellPostGuard::class)->resolveCanonicalSellInvoice($order->fresh());

    expect($invoice)->toBe('TP-'.$orderRef.'-32327');
});

it('eligibility resolveInvoice matches canonical suffixed invoice', function () {
    $orderRef = '588222333444555666';
    $order = seedTikTokSuffixReconcileOrder($orderRef);

    $invoice = app(\App\Services\Marketplace\OmnichannelPostSellEligibility::class)->resolveInvoice($order);

    expect($invoice)->toBe('TT-'.$orderRef.'-32327');
});

it('reconcile batch backfills old orders outside rolling window', function () {
    $orderRef = 'OLD-TT-SUFFIX-RECONCILE';
    $order = seedTikTokSuffixReconcileOrder($orderRef);
    $order->forceFill([
        'marketplace_ordered_at' => now()->subDays(90),
        'last_event_at' => now()->subDays(60),
    ])->saveQuietly();

    $suffixInvoice = 'TT-'.$orderRef.'-32327';
    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $suffixInvoice,
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
    ]);

    $updated = app(MarketplaceSellPostGuard::class)->reconcileNativeChannelOrdersWithExistingTransactions(
        app(OmnichannelPostSellEligibility::class),
        500,
    );

    expect($updated)->toBeGreaterThanOrEqual(1);

    $order->refresh();
    expect((int) $order->posted_transaction_id)->toBe((int) $txn->id);
});

it('native tiktok post creates sell with suffixed invoice when store mapped', function () {
    $orderRef = '588333444555666777';
    $order = seedTikTokSuffixReconcileOrder($orderRef);
    $suffixInvoice = 'TT-'.$orderRef.'-32327';

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);

    expect($result['posted'])->toBeTrue()
        ->and($result['skipped'])->toBeFalse()
        ->and(Transaction::query()->where('invoice', $suffixInvoice)->exists())->toBeTrue();

    $order->refresh();
    expect((int) $order->posted_transaction_id)->toBeGreaterThan(0);
});
