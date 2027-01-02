<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceMissedPushGap;
use App\Models\MarketplaceReconciledOrder;
use App\Models\Setting;
use App\Models\Shopeesync;
use App\Models\User;
use App\Services\Marketplace\ShopeeMissedPushReconcileService;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    $this->admin = User::factory()->create();

    config([
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'test-admin-partner-key',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
        'services.shopee_admin.primary_shop_id' => 100,
        'services.shopee_push.shadow_enabled' => false,
        'services.shopee_push.precreate_jubelio_queue' => false,
        'marketplace.webhook.unified_storage' => true,
        'marketplace.missed_push_reconcile.shopee.order_statuses' => ['PROCESSED'],
    ]);

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
        [
            'group' => 'shopee_admin',
            'name' => 'Shopee Admin OAuth',
            'value' => [
                'shop_id' => 100,
                'access_token' => 'access-main',
                'refresh_token' => 'refresh-main',
                'expires_at' => now()->addHours(2)->toIso8601String(),
                'shops' => [
                    '5555' => [
                        'shop_id' => 5555,
                        'access_token' => 'access-5555',
                        'refresh_token' => 'refresh-5555',
                        'expires_at' => now()->addHours(2)->toIso8601String(),
                    ],
                ],
            ],
        ]
    );
});

it('skips ingest when marketplace_channel_orders already has the order (anti-join)', function () {
    if (! Schema::hasTable('shopee_syncs') || ! Schema::hasTable('marketplace_missed_push_gaps')) {
        $this->markTestSkipped('shopee_syncs or marketplace_missed_push_gaps missing');
    }

    Shopeesync::factory()->create([
        'shop_id' => 5555,
        'warehouse_id' => 10,
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'KNOWN-ORDER-001',
        'shop_ref' => '5555',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_list*' => Http::response([
            'error' => '',
            'response' => [
                'more' => false,
                'order_list' => [
                    ['order_sn' => 'KNOWN-ORDER-001', 'order_status' => 'PROCESSED', 'update_time' => 1_700_000_000],
                    ['order_sn' => 'MISSING-ORDER-002', 'order_status' => 'PROCESSED', 'update_time' => 1_700_000_100, 'create_time' => 1_699_990_000],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => 'MISSING-ORDER-002',
                        'order_status' => 'PROCESSED',
                        'item_list' => [],
                    ],
                ],
            ],
        ]),
    ]);

    $result = app(ShopeeMissedPushReconcileService::class)->reconcile(5555, 7);

    expect($result['orders_seen'])->toBe(2)
        ->and($result['skipped'])->toBe(1)
        ->and($result['ingested'])->toBe(1);

    expect(MarketplaceChannelOrder::query()->where('order_ref', 'MISSING-ORDER-002')->exists())->toBeTrue();
    expect(MarketplaceMissedPushGap::query()->where('order_ref', 'MISSING-ORDER-002')->whereNotNull('ingested_at')->exists())->toBeTrue();
    expect(MarketplaceMissedPushGap::query()->where('order_ref', 'KNOWN-ORDER-001')->exists())->toBeFalse();

    if (! Schema::hasTable('marketplace_reconciled_orders')) {
        return;
    }

    $audit = MarketplaceReconciledOrder::query()->where('order_ref', 'MISSING-ORDER-002')->first();
    expect($audit)->not->toBeNull()
        ->and($audit->channel)->toBe('shopee')
        ->and($audit->platform_created_at)->not->toBeNull()
        ->and($audit->aria_order_first_received_at)->not->toBeNull()
        ->and($audit->ingest_via)->toBeIn(['cli', 'scheduled']);
});

it('runs reconcile manually without env feature flags', function () {
    if (! Schema::hasTable('shopee_syncs')) {
        $this->markTestSkipped('shopee_syncs missing');
    }

    Shopeesync::factory()->create(['shop_id' => 5555, 'warehouse_id' => 10]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_list*' => Http::response([
            'error' => '',
            'response' => ['more' => false, 'order_list' => []],
        ]),
    ]);

    $this->artisan('marketplace:reconcile-missed-orders --channel=shopee')
        ->assertSuccessful()
        ->expectsOutputToContain('[shopee]');
});

it('renders reconciled orders tab when audit rows exist', function () {
    if (! Schema::hasTable('marketplace_reconciled_orders')) {
        $this->markTestSkipped('marketplace_reconciled_orders missing');
    }

    MarketplaceReconciledOrder::query()->create([
        'channel' => 'shopee',
        'shop_ref' => '5555',
        'order_ref' => 'RECONCILED-001',
        'order_status_at_detect' => 'PROCESSED',
        'detected_at' => now()->subHour(),
        'ingested_at' => now(),
        'ingest_via' => MarketplaceReconciledOrder::INGEST_VIA_CLI,
    ]);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.missed-push.index', ['queue' => 'reconciled']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-missed-push-reconciled-table"', false)
        ->assertSee('RECONCILED-001', false);
});

it('renders missed push reconcile queue view', function () {
    if (! Schema::hasTable('marketplace_missed_push_gaps')) {
        $this->markTestSkipped('marketplace_missed_push_gaps missing');
    }

    MarketplaceMissedPushGap::query()->create([
        'channel' => 'shopee',
        'shop_ref' => '5555',
        'order_ref' => 'GAP-QUEUE-001',
        'order_status' => 'READY_TO_SHIP',
        'detected_at' => now(),
    ]);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.missed-push.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-missed-push-table"', false)
        ->assertSee('GAP-QUEUE-001', false);
});

it('redirects legacy orders missed push view to dedicated page', function () {
    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', ['view' => 'missed_push', 'channel' => 'shopee']))
        ->assertRedirect(route('omnichannel.missed-push.index', ['channel' => 'shopee']));
});

it('returns 403 on missed push page without permission', function () {
    if (! Schema::hasTable('marketplace_missed_push_gaps')) {
        $this->markTestSkipped('marketplace_missed_push_gaps missing');
    }

    $user = User::factory()->create();
    expect($user->is_superadmin)->toBeFalse();

    $this->actingAs($user)
        ->get(route('omnichannel.missed-push.index'))
        ->assertForbidden();
});
