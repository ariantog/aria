<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceWarehouseSync;
use App\Models\ShopeeFlexiShop;
use App\Models\Shopeesync;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelSettingStore;
use App\Services\Marketplace\ShopeeFlexiOnOrderListingSync;
use App\Services\Marketplace\ShopeeFlexiOnOrderFollowUp;
use App\Services\Marketplace\ShopeePushWebhookOnOrderApplicator;

beforeEach(function () {
    config(['marketplace.on_order.enabled' => true]);
});

function flexiOnOrderSetup(): array
{
    ShopeeFlexiShop::query()->create([
        'shop_id' => 9999,
        'invoice_prefix' => 'SPMY',
        'direct_order_ingest' => true,
    ]);

    $pickup = Addrbook::factory()->warehouse()->create(['name' => 'MY Pickup']);
    $staging = Addrbook::factory()->warehouse()->create(['name' => 'FLEXI Staging', 'arrangement_enabled' => true]);
    $item = Item::factory()->create([
        'code' => 'SKU-FLEXI-ON-S',
        'price' => 75000,
        'shopee_item_id' => 77060001,
        'shopee_model_id' => 77060002,
    ]);

    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_FLEXI_STAGING_WAREHOUSE_ID,
        (string) $staging->id,
    );

    foreach ([$pickup, $staging] as $wh) {
        WarehouseItem::create([
            'warehouse_id' => $wh->id,
            'warehouse_type' => $wh->type,
            'item_id' => $item->id,
            'quantity' => 20,
            'on_order' => 0,
        ]);
    }

    Shopeesync::create([
        'warehouse_id' => $pickup->id,
        'shop_id' => 9999,
        'shopee_location_id' => 'MY-WH',
        'shopee_warehouse_id' => 701,
        'shopee_warehouse_name' => 'MY',
    ]);

    return compact('pickup', 'staging', 'item');
}

it('reserves on_order for flexi shop and auto posts move to staging', function () {
    $setup = flexiOnOrderSetup();

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'FLEXI-ON-001',
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'updated_at' => now(),
    ]);

    app(ShopeePushWebhookOnOrderApplicator::class)->applyFromShopeeContext(
        9999,
        'FLEXI-ON-001',
        'PROCESSED',
        [
            'item_list' => [
                [
                    'model_sku' => 'SKU-FLEXI-ON-S',
                    'item_id' => 77060001,
                    'model_id' => 77060002,
                    'model_quantity_purchased' => 2,
                ],
            ],
        ],
        null,
        $setup['pickup']->id,
    );

    MarketplaceChannelOrder::query()
        ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
        ->where('order_ref', 'FLEXI-ON-001')
        ->update(['order_status' => 'COMPLETED']);

    app(ShopeeFlexiOnOrderFollowUp::class)->afterDomesticIndonesiaCompleted('FLEXI-ON-001');

    expect((float) WarehouseItem::query()
      ->where('warehouse_id', $setup['pickup']->id)
      ->where('item_id', $setup['item']->id)
      ->value('on_order'))->toBe(2.0)
      ->and(MarketplaceOnOrderReservation::count())->toBe(1);

    $move = Transaction::query()
        ->where('type', Transaction::TYPE_MOVE)
        ->where('invoice', 'FLEXI-STG-FLEXI-ON-001')
        ->first();

    expect($move)->not->toBeNull()
        ->and((int) $move->sender_id)->toBe($setup['pickup']->id)
        ->and((int) $move->receiver_id)->toBe($setup['staging']->id);

    $detail = TransactionDetail::query()
        ->where('transaction_id', $move->id)
        ->where('item_id', $setup['item']->id)
        ->first();

    expect($detail)->not->toBeNull()
        ->and((float) $detail->price)->toBe(75000.0)
        ->and((float) $detail->total)->toBe(150000.0)
        ->and((float) $move->total)->toBe(-150000.0);

    expect((float) WarehouseItem::query()
        ->where('warehouse_id', $setup['staging']->id)
        ->where('item_id', $setup['item']->id)
        ->value('quantity'))->toBe(22.0)
        ->and((float) WarehouseItem::query()
            ->where('warehouse_id', $setup['pickup']->id)
            ->where('item_id', $setup['item']->id)
            ->value('quantity'))->toBe(18.0);
});

it('excludes domestic shopee indonesia from flexi on order listing targets', function () {
    $setup = flexiOnOrderSetup();
    $tiktokWh = Addrbook::factory()->warehouse()->create();

    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $setup['pickup']->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '42',
        'platform_location_id' => 'ID-HUB',
        'platform_warehouse_id' => '1',
    ]);
    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $setup['pickup']->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '9999',
        'platform_location_id' => 'MY-HUB',
        'platform_warehouse_id' => '2',
    ]);
    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $setup['pickup']->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'tiktok-shop-1',
        'shop_cipher' => 'cipher',
        'platform_warehouse_id' => 'wh1',
    ]);

    /** @var ShopeeFlexiOnOrderListingSync $sync */
    $sync = app(ShopeeFlexiOnOrderListingSync::class);
    $targets = $sync->targetsExcludingShopeeIndonesia($setup['pickup']->id);
    $channels = collect($targets)->map(fn ($t) => strtolower((string) $t['channel']).':'.($t['shop_ref'] ?? ''))->all();

    expect($channels)->toContain('tiktok:tiktok-shop-1')
        ->and($channels)->toContain('shopee:9999')
        ->and($channels)->not->toContain('shopee:42');
});

it('does not auto move when SHOPEE_FLEXI_AUTO_STAGING_MOVE is false', function () {
    config(['marketplace.flexi.auto_staging_move' => false]);
    $setup = flexiOnOrderSetup();

    app(ShopeePushWebhookOnOrderApplicator::class)->applyFromShopeeContext(
        9999,
        'FLEXI-NO-MOVE',
        'PROCESSED',
        [
            'item_list' => [
                [
                    'model_sku' => 'SKU-FLEXI-ON-S',
                    'item_id' => 77060001,
                    'model_id' => 77060002,
                    'model_quantity_purchased' => 1,
                ],
            ],
        ],
        null,
        $setup['pickup']->id,
    );

    expect(Transaction::query()->where('type', Transaction::TYPE_MOVE)->count())->toBe(0)
        ->and((float) WarehouseItem::query()
            ->where('warehouse_id', $setup['pickup']->id)
            ->where('item_id', $setup['item']->id)
            ->value('on_order'))->toBe(1.0);
});