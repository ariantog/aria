<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Transaction;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelMarketplaceCustomerResolver;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
        'marketplace.post_sell.fetch_tiktok_lines_on_post' => false,
    ]);
});

it('resolves tiktok channel customer when warehouse has multiple jubeliosync rows', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $shopeeCustomer = Addrbook::factory()->customer()->create(['name' => 'Shopee - CORE Customer']);
    $tiktokCustomer = Addrbook::factory()->customer()->create(['name' => 'TikTok - CORE Customer']);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $shopeeCustomer->id,
        'jubelio_store_id' => 2475,
        'jubelio_store_name' => 'Shopee - CORE Store',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $tiktokCustomer->id,
        'jubelio_store_id' => 18695,
        'jubelio_store_name' => 'TIKTOK - TIKTOK',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $orderRef = '587583352877844404';
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $item = Item::factory()->create([
        'code' => 'TT-CUST-SKU',
        'tiktok_shop_product_id' => 'PROD-CUST',
        'tiktok_shop_sku_id' => 'SKU-CUST',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'idempotency_key' => 'tt-customer-map-'.uniqid(),
        'received_at' => now(),
        'signature_ok' => true,
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'IN_TRANSIT',
                'line_items' => [[
                    'seller_sku' => 'TT-CUST-SKU',
                    'quantity' => 1,
                    'sale_price' => 169000,
                    'product_id' => 'PROD-CUST',
                    'sku_id' => 'SKU-CUST',
                ]],
            ],
        ],
    ]);

    expect(app(OmnichannelMarketplaceCustomerResolver::class)->customerIdForOrder($order->fresh()))
        ->toBe($tiktokCustomer->id);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);

    expect($result['posted'])->toBeTrue();

    $transaction = Transaction::query()
        ->where('invoice', 'TT-'.$orderRef.'-18695')
        ->orWhere('invoice', 'like', 'TT-'.$orderRef.'%')
        ->latest('id')
        ->first();

    expect($transaction)->not->toBeNull()
        ->and((int) $transaction->receiver_id)->toBe($tiktokCustomer->id)
        ->and((int) $transaction->submit_type)->toBe(Transaction::SUBMIT_TYPE_MARKETPLACE)
        ->and((int) $transaction->total)->toBe(-169000);
});