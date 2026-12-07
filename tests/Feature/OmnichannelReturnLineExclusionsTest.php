<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceOrderShadow;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelReturnLineExclusions;
use App\Services\Marketplace\OmnichannelReturnOrderPoster;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;

beforeEach(function () {
    config([
        'marketplace.post_return.enabled' => true,
        'marketplace.post_return.dry_run' => false,
        'marketplace.post_return.require_physical_verify' => true,
        'marketplace.post_return.max_age_days' => 30,
        'marketplace.post_return.channels' => ['shopee', 'tiktok', 'tokopedia'],
    ]);
});

function seedTwoLineReturnFixture(): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    $itemA = Item::factory()->create([
        'code' => 'RET-LINE-A',
        'price' => 40000,
        'shopee_item_id' => 88002,
        'shopee_model_id' => 99002,
    ]);
    $itemB = Item::factory()->create([
        'code' => 'RET-LINE-B',
        'price' => 30000,
        'shopee_item_id' => 88003,
        'shopee_model_id' => 99003,
    ]);

    foreach ([$itemA, $itemB] as $item) {
        WarehouseItem::create([
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'quantity' => 10,
            'on_order' => 0,
        ]);
    }

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Return',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        '9001',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-TWOLINE',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 140000),
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'TWOLINE',
        'shop_ref' => '9001',
        'order_status' => 'TO_RETURN',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDay(),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9001,
        'external_order_sn' => 'TWOLINE',
        'channel_status' => 'TO_RETURN',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'RET-LINE-A',
                    'qty' => 2,
                    'amount' => 80000,
                    'shopee_item_id' => 88002,
                    'shopee_model_id' => 99002,
                ],
                [
                    'sku' => 'RET-LINE-B',
                    'qty' => 1,
                    'amount' => 30000,
                    'shopee_item_id' => 88003,
                    'shopee_model_id' => 99003,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    return compact('warehouse', 'customer', 'itemA', 'itemB', 'order');
}

it('verify posts return for included lines only when one line is excluded', function () {
    $user = User::factory()->create(['id' => 1]);
    ['warehouse' => $warehouse, 'itemA' => $itemA, 'itemB' => $itemB, 'order' => $order] = seedTwoLineReturnFixture();

    $exclusions = app(OmnichannelReturnLineExclusions::class);
    $excludeKey = $exclusions->lineKey('shopee', [
        'sku' => 'RET-LINE-B',
        'shopee_item_id' => 88003,
        'shopee_model_id' => 99003,
        'qty' => 1,
    ]);

    actingAs($user)
        ->post(route('omnichannel.returns.line-exclusions', $order), [
            'excluded_keys' => [$excludeKey],
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    expect($exclusions->excludedKeys($order))->toBe([$excludeKey]);

    post(route('omnichannel.returns.verify', $order))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $returnTxn = Transaction::query()->where('invoice', 'RT-SP-TWOLINE')->first();
    expect($returnTxn)->not->toBeNull();

    $details = TransactionDetail::query()->where('transaction_id', $returnTxn->id)->get();
    expect($details)->toHaveCount(1)
        ->and((int) $details->first()->item_id)->toBe((int) $itemA->id)
        ->and((float) $details->first()->quantity)->toBe(2.0)
        ->and((int) $returnTxn->total_items)->toBe(2);

    expect((int) WarehouseItem::query()->where('warehouse_id', $warehouse->id)->where('item_id', $itemA->id)->value('quantity'))
        ->toBe(12)
        ->and((int) WarehouseItem::query()->where('warehouse_id', $warehouse->id)->where('item_id', $itemB->id)->value('quantity'))
        ->toBe(10);
});

it('rejects excluding every line before verify', function () {
    $user = User::factory()->create(['id' => 1]);
    ['order' => $order] = seedTwoLineReturnFixture();

    $exclusions = app(OmnichannelReturnLineExclusions::class);
    $keyA = $exclusions->lineKey('shopee', [
        'sku' => 'RET-LINE-A',
        'shopee_item_id' => 88002,
        'shopee_model_id' => 99002,
        'qty' => 2,
    ]);
    $keyB = $exclusions->lineKey('shopee', [
        'sku' => 'RET-LINE-B',
        'shopee_item_id' => 88003,
        'shopee_model_id' => 99003,
        'qty' => 1,
    ]);

    actingAs($user)
        ->post(route('omnichannel.returns.line-exclusions', $order), [
            'excluded_keys' => [$keyA, $keyB],
        ])
        ->assertRedirect()
        ->assertSessionHas('error');
});

it('poster skips excluded lines without verify UI', function () {
    ['warehouse' => $warehouse, 'itemA' => $itemA, 'itemB' => $itemB, 'order' => $order] = seedTwoLineReturnFixture();

    config(['marketplace.post_return.require_physical_verify' => false]);

    $exclusions = app(OmnichannelReturnLineExclusions::class);
    $exclusions->saveExcludedKeys($order, [
        $exclusions->lineKey('shopee', [
            'sku' => 'RET-LINE-B',
            'shopee_item_id' => 88003,
            'shopee_model_id' => 99003,
            'qty' => 1,
        ]),
    ]);

    $result = app(OmnichannelReturnOrderPoster::class)->postOrder($order->fresh(), false);

    expect($result['posted'])->toBeTrue();

    $details = TransactionDetail::query()
        ->where('transaction_id', Transaction::query()->where('invoice', 'RT-SP-TWOLINE')->value('id'))
        ->get();

    expect($details)->toHaveCount(1)
        ->and((int) $details->first()->item_id)->toBe((int) $itemA->id);

    expect((int) WarehouseItem::query()->where('warehouse_id', $warehouse->id)->where('item_id', $itemB->id)->value('quantity'))
        ->toBe(10);
});