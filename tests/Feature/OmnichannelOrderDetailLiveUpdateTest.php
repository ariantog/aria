<?php

use App\Jobs\EnrichMarketplaceChannelOrderJob;
use App\Models\MarketplaceOrderShadow;
use App\Models\Omnichannel;
use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderDetailEnricher;
use App\Services\Marketplace\OmnichannelOrdersPageRefreshService;
use App\Services\Marketplace\ShopeeOrderShadowRecorder;
use App\Services\PermissionGenerator;
use Illuminate\Support\Facades\Bus;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    Permission::firstOrCreate(['name' => Omnichannel::getPermissions()['view'], 'guard_name' => 'web']);
    config(['marketplace.on_order.enabled' => false]);
});

it('shows Detail link for shopee and tiktok on expanded order panel', function () {
    $admin = User::factory()->create();

    $orderRef = '2612041VMKP8BN';
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '76610113',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'shop_id' => 76610113,
        'last_push_code' => 3,
        'last_event_at' => now(),
    ]);

    $html = $this->actingAs($admin)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->get(route('omnichannel.orders.show', ['channel' => 'shopee', 'orderRef' => $orderRef]))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('data-testid="omnichannel-order-detail-link"')
        ->and($html)->toContain('>Detail<')
        ->and($html)->not->toContain('Shadow compare');

    $tiktokRef = 'TIKTOK-DETAIL-LINK-1';
    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => $tiktokRef,
        'shop_ref' => 'shop-99',
        'order_status' => 'AWAITING_SHIPMENT',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $tiktokHtml = $this->actingAs($admin)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->get(route('omnichannel.orders.show', ['channel' => 'tiktok', 'orderRef' => $tiktokRef]))
        ->assertOk()
        ->getContent();

    expect($tiktokHtml)->toContain('data-testid="omnichannel-order-detail-link"')
        ->and($tiktokHtml)->toContain(route('omnichannel.tiktok.show', $tiktokRef));
});

it('shopee detail Update refreshes channel order and enqueues enrich when still incomplete', function () {
    Bus::fake([EnrichMarketplaceChannelOrderJob::class]);

    $user = User::factory()->create();
    $user->givePermissionTo(Omnichannel::getPermissions()['view']);

    $orderRef = '2612041VMKP8BN';
    $shopRef = '76610113';

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'shop_id' => (int) $shopRef,
        'last_push_code' => 3,
        'last_event_at' => now(),
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->mock(ShopeeOrderShadowRecorder::class, function ($mock) use ($shopRef, $orderRef): void {
        $mock->shouldReceive('recordFromPush')
            ->once()
            ->withArgs(fn ($shopId, $sn) => (int) $shopId === (int) $shopRef && $sn === $orderRef)
            ->andReturnUsing(function () use ($orderRef): MarketplaceOrderShadow {
                $shadow = MarketplaceOrderShadow::query()
                    ->where('external_order_sn', $orderRef)
                    ->firstOrFail();
                $shadow->channel_status = 'READY_TO_SHIP';
                $shadow->channel_payload = [
                    'response' => [
                        'order_list' => [
                            [
                                'order_sn' => $orderRef,
                                'order_status' => 'READY_TO_SHIP',
                                'item_list' => [],
                            ],
                        ],
                    ],
                ];
                $shadow->save();

                return $shadow->refresh();
            });
    });

    $this->mock(MarketplaceChannelOrderDetailEnricher::class, function ($mock) use ($order): void {
        $mock->shouldReceive('enrichOrder')
            ->once()
            ->withArgs(fn ($arg, $force) => $arg->id === $order->id && $force === true);
    });

    $this->actingAs($user)
        ->post(route('omnichannel.shopee.refresh', $orderRef))
        ->assertRedirect(route('omnichannel.shopee.show', $orderRef))
        ->assertSessionHas('success');

    $order->refresh();
    expect($order->order_status)->toBe('READY_TO_SHIP')
        ->and($order->detail_enriched_at)->toBeNull();

    Bus::assertDispatched(EnrichMarketplaceChannelOrderJob::class, function (EnrichMarketplaceChannelOrderJob $job) use ($orderRef): bool {
        return $job->channel === 'shopee' && $job->orderRef === $orderRef;
    });
});

it('shopee refresh succeeds when channel order exists without shadow row', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(Omnichannel::getPermissions()['view']);

    $orderRef = 'SHOPEE-CHANNEL-ONLY-REFRESH';
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '76610113',
        'order_status' => 'COMPLETED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->mock(OmnichannelOrdersPageRefreshService::class, function ($mock) use ($order): void {
        $mock->shouldReceive('refreshOneForUser')
            ->once()
            ->withArgs(fn ($arg) => $arg->id === $order->id)
            ->andReturn(['success', 'Detail order diperbarui.']);
    });

    $this->actingAs($user)
        ->post(route('omnichannel.shopee.refresh', $orderRef))
        ->assertRedirect(route('omnichannel.shopee.show', $orderRef))
        ->assertSessionHas('success');
});

it('renders Update button on shopee detail page', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(Omnichannel::getPermissions()['view']);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => 'UPDATE-BTN-1',
        'channel_status' => 'SHIPPED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_NATIVE_ONLY,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'shop_id' => 1,
        'last_push_code' => 3,
        'channel_payload' => ['response' => ['order_list' => [['order_sn' => 'UPDATE-BTN-1', 'order_status' => 'SHIPPED']]]],
        'last_event_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('omnichannel.shopee.show', 'UPDATE-BTN-1'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-order-detail-update"', false)
        ->assertSee('Ambil data terbaru', false)
        ->assertDontSee('Refresh dari Shopee', false);
});

it('tiktok detail page exposes Update and refreshes via live API path', function () {
    Bus::fake([EnrichMarketplaceChannelOrderJob::class]);

    $admin = User::factory()->create();

    $orderRef = 'TIKTOK-LIVE-UPDATE-1';
    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => $orderRef,
        'shop_ref' => '100',
        'order_status' => 'AWAITING_SHIPMENT',
        'aria_warehouse_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->mock(MarketplaceChannelOrderDetailEnricher::class, function ($mock) use ($order): void {
        $mock->shouldReceive('enrichOrder')
            ->once()
            ->withArgs(fn ($arg, $force) => $arg->id === $order->id && $force === true);
    });

    $this->actingAs($admin)
        ->get(route('omnichannel.tiktok.show', $orderRef))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-order-detail-update"', false)
        ->assertSee('Ambil data terbaru', false);

    $this->actingAs($admin)
        ->post(route('omnichannel.tiktok.update', $orderRef))
        ->assertRedirect(route('omnichannel.tiktok.show', $orderRef))
        ->assertSessionHas('success');

    $order->refresh();
    expect($order->detail_enriched_at)->toBeNull();

    Bus::assertDispatched(EnrichMarketplaceChannelOrderJob::class, function (EnrichMarketplaceChannelOrderJob $job) use ($orderRef): bool {
        return $job->channel === 'tiktok' && $job->orderRef === $orderRef;
    });
});

it('dispatches enrich job on async queue when order stays incomplete after update', function () {
    config(['queue.default' => 'database']);
    Bus::fake([EnrichMarketplaceChannelOrderJob::class]);

    $orderRef = 'ASYNC-ENQUEUE-1';
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '76610113',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => 0,
        'detail_enriched_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'channel_status' => 'READY_TO_SHIP',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'shop_id' => 76610113,
        'last_push_code' => 3,
        'last_event_at' => now(),
    ]);

    $this->mock(ShopeeOrderShadowRecorder::class, function ($mock): void {
        $mock->shouldReceive('recordFromPush')->andReturnUsing(
            fn ($shopId, $sn) => MarketplaceOrderShadow::query()->where('external_order_sn', $sn)->firstOrFail(),
        );
    });

    $this->mock(MarketplaceChannelOrderDetailEnricher::class, function ($mock) use ($order): void {
        $mock->shouldReceive('enrichOrder')
            ->once()
            ->withArgs(fn ($arg, $force) => $arg->id === $order->id && $force === true);
    });

    app(\App\Services\Marketplace\OmnichannelOrdersPageRefreshService::class)->refreshOne($order);

    Bus::assertDispatched(EnrichMarketplaceChannelOrderJob::class, function (EnrichMarketplaceChannelOrderJob $job) use ($orderRef): bool {
        return $job->channel === 'shopee' && $job->orderRef === $orderRef;
    });
});
