<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceOrderShadow;
use App\Models\Omnichannel;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelPostSellTestHarnessService;
use App\Services\PermissionGenerator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');

    config([
        'marketplace.post_sell.enabled' => false,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.batch_size' => 10,
        'marketplace.post_sell.channels' => ['shopee'],
    ]);
    Cache::forget(OmnichannelPostSellTestHarnessService::CACHE_KEY);
});

it('shows post sell harness on fulfillment settings tab', function () {
    $user = User::factory()->create(['id' => 1202]);
    $user->givePermissionTo(Omnichannel::getPermissions()['settings']);

    $this->actingAs($user)
        ->get(route('omnichannel.settings.index', ['tab' => 'fulfillment']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-post-sell-test-harness"', false)
        ->assertSee('data-testid="omnichannel-post-shipped-cron-last-run"', false)
        ->assertSee('data-testid="omnichannel-post-sell-cutover-checklist"', false)
        ->assertSee('OMNICHANNEL_POST_SELLS', false)
        ->assertSee(route('omnichannel.item-links.index'), false)
        ->assertSee(route('scheduled-tasks.index'), false);
});

it('forbids harness dry-run without settings-edit permission', function () {
    $user = User::factory()->create(['id' => 1203]);
    $user->givePermissionTo(Omnichannel::getPermissions()['settings']);

    $this->actingAs($user)
        ->post(route('omnichannel.settings.post-sell-dry-run'), ['limit' => 5])
        ->assertForbidden();
});

it('runs bounded shopee dry-run via settings and stores last run', function () {
    if (! Schema::hasTable('marketplace_channel_orders')) {
        $this->markTestSkipped('marketplace_channel_orders not migrated');
    }

    config(['marketplace.post_sell.enabled' => true]);

    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'HARNESS-SKU-1',
        'price' => 50000,
        'shopee_item_id' => 88011,
        'shopee_model_id' => 99011,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);
    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Harness',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        '9001',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    \App\Models\MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9001,
        'external_order_sn' => 'HARNESS241201',
        'channel_status' => 'SHIPPED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'HARNESS-SKU-1',
                    'qty' => 1,
                    'amount' => 50000,
                    'shopee_item_id' => 88011,
                    'shopee_model_id' => 99011,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'HARNESS241201',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),

    ]));

    $user = User::factory()->create(['id' => 1204]);
    $user->givePermissionTo([
        Omnichannel::getPermissions()['settings'],
        Omnichannel::getPermissions()['settings-edit'],
    ]);

    $beforeTxn = Transaction::query()->count();

    $response = $this->actingAs($user)
        ->post(route('omnichannel.settings.post-sell-dry-run'), ['limit' => 5]);

    $response->assertRedirect(route('omnichannel.settings.index', ['tab' => 'fulfillment']))
        ->assertSessionHas('success');

    expect(Transaction::query()->count())->toBe($beforeTxn);

    $last = Cache::get(OmnichannelPostSellTestHarnessService::CACHE_KEY);
    expect($last)->toBeArray()
        ->and($last['channel'] ?? null)->toBe('shopee')
        ->and($last['forced_dry_run'] ?? false)->toBeTrue()
        ->and((int) ($last['stats']['processed'] ?? 0))->toBeGreaterThanOrEqual(1);

    $this->actingAs($user)
        ->get(route('omnichannel.settings.index', ['tab' => 'fulfillment']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-post-sell-harness-last-run"', false);
});

it('rejects harness limit above max', function () {
    $user = User::factory()->create(['id' => 1205]);
    $user->givePermissionTo(Omnichannel::getPermissions()['settings-edit']);

    $this->actingAs($user)
        ->post(route('omnichannel.settings.post-sell-dry-run'), ['limit' => 99])
        ->assertSessionHasErrors('limit');
});
