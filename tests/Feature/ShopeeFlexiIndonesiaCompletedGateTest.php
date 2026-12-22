<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\ShopeeFlexiShop;
use App\Models\Shopeesync;
use App\Models\Transaction;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelSettingStore;
use App\Services\Marketplace\ShopeeFlexiAwbStagingMoveCoordinator;
use App\Services\Marketplace\ShopeeFlexiEscrowSellPoster;
use App\Services\Marketplace\ShopeeFlexiIndonesiaCompletedGate;

beforeEach(function () {
    config(['marketplace.on_order.enabled' => true]);
});

function flexiGateDomesticOrder(string $orderRef, string $status, int $domesticShopId = 100): void
{
    MarketplaceChannelOrder::query()->updateOrCreate(
        [
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'order_ref' => $orderRef,
        ],
        [
            'shop_ref' => (string) $domesticShopId,
            'order_status' => $status,
            'last_event_at' => now(),
            'first_received_at' => now(),
            'updated_at' => now(),
        ],
    );
}

function flexiGateOnOrderSetup(): array
{
    ShopeeFlexiShop::query()->create([
        'shop_id' => 9999,
        'invoice_prefix' => 'SPMY',
        'direct_order_ingest' => true,
    ]);

    $pickup = Addrbook::factory()->warehouse()->create(['name' => 'MY Pickup Gate']);
    $staging = Addrbook::factory()->warehouse()->create(['name' => 'FLEXI Staging Gate', 'arrangement_enabled' => true]);
    $item = Item::factory()->create([
        'code' => 'SKU-FLEXI-GATE',
        'price' => 50000,
        'shopee_item_id' => 88010001,
        'shopee_model_id' => 88010002,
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
            'quantity' => 15,
            'on_order' => 0,
        ]);
    }

    Shopeesync::create([
        'warehouse_id' => $pickup->id,
        'shop_id' => 9999,
        'shopee_location_id' => 'MY-GATE',
        'shopee_warehouse_id' => 801,
        'shopee_warehouse_name' => 'MY',
    ]);

    return compact('pickup', 'staging', 'item');
}

it('posts flexi staging move on minta awb without indonesia domestic completed', function () {
    $setup = flexiGateOnOrderSetup();

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'GATE-FLEXI-001',
        'shop_ref' => '9999',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $setup['pickup']->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9999,
        'external_order_sn' => 'GATE-FLEXI-001',
        'channel_status' => 'PROCESSED',
        'compare_status' => 'pending',
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'SKU-FLEXI-GATE',
                    'qty' => 1,
                    'amount' => 50000,
                    'shopee_item_id' => 88010001,
                    'shopee_model_id' => 88010002,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    app(ShopeeFlexiAwbStagingMoveCoordinator::class)->afterAwbPrepareSucceeded(9999, 'GATE-FLEXI-001');

    $move = Transaction::query()
        ->where('type', Transaction::TYPE_MOVE)
        ->where('invoice', 'FLEXI-STG-GATE-FLEXI-001')
        ->first();

    expect($move)->not->toBeNull()
        ->and(app(ShopeeFlexiIndonesiaCompletedGate::class)->allowsFlexiPosting('GATE-FLEXI-001'))->toBeFalse();
});

it('skips escrow auto sell when indonesia domestic is not completed', function () {
    config(['marketplace.flexi.auto_post_escrow_sell' => true]);
    flexiGateDomesticOrder('GATE-ESCROW-01', 'SHIPPED');

    $poster = app(ShopeeFlexiEscrowSellPoster::class);
    $result = $poster->postIfEligible(9999, 'GATE-ESCROW-01');

    expect($result['posted'])->toBeFalse()
        ->and($result['skipped'])->toBeTrue()
        ->and($result['error'])->toContain('Indonesia domestic');
});

it('logs skip reason when export completes before indonesia domestic', function () {
    flexiGateDomesticOrder('GATE-EARLY-MY', 'SHIPPED');
    config(['marketplace.flexi.auto_post_escrow_sell' => true]);

    $result = app(ShopeeFlexiEscrowSellPoster::class)->postIfEligible(9999, 'GATE-EARLY-MY');

    expect($result['posted'])->toBeFalse()
        ->and($result['error'])->toContain('Indonesia domestic');
});
