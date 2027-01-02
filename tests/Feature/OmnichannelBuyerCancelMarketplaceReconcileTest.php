<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\ScheduledTask;
use App\Models\Setting;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelBuyerCancellationResponseService;
use App\Services\Marketplace\OmnichannelBuyerCancelMarketplaceReconcile;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    config(['marketplace.on_order.enabled' => true]);
});

it('reconciles shopee in_cancel to cancelled and releases on_order when api returns cancelled', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'workflow_status')) {
        test()->markTestSkipped('workflow_status missing');
    }

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
        [
            'group' => 'shopee_admin',
            'name' => 'Shopee Admin OAuth',
            'value' => [
                'shop_id' => 76610113,
                'access_token' => 'access-main',
                'refresh_token' => 'refresh-main',
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ],
        ],
    );

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create();
    $orderRef = 'SHOPEE-RECON-CANCEL-1';

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 20,
        'on_order' => 3,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 3,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '76610113',
        'order_status' => 'IN_CANCEL',
        'workflow_status' => MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL,
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->mock(ShopeeAdminOpenApiService::class, function ($mock) use ($orderRef): void {
        $mock->shouldReceive('isConfigured')->andReturn(true);
        $mock->shouldReceive('getOrderDetail')
            ->with($orderRef, 76610113, 'order_status,pickup_done_time')
            ->andReturn([
                'response' => [
                    'order_list' => [
                        ['order_status' => 'CANCELLED'],
                    ],
                ],
            ]);
    });

    $reconciled = app(OmnichannelBuyerCancelMarketplaceReconcile::class)->reconcileOrder($order->fresh());

    expect($reconciled)->toBeTrue();

    $order->refresh();
    expect(MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status))->toBe('CANCELLED')
        ->and($order->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::CANCELLED)
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', $orderRef)->count())->toBe(0)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(0.0)
        ->and(app(OmnichannelBuyerCancellationResponseService::class)->qualifies($order))->toBeFalse();
});

it('reconcile command processes in_cancel backlog candidates', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'workflow_status')) {
        test()->markTestSkipped('workflow_status missing');
    }

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
        [
            'group' => 'shopee_admin',
            'name' => 'Shopee Admin OAuth',
            'value' => [
                'shop_id' => 99,
                'access_token' => 'access-main',
                'refresh_token' => 'refresh-main',
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ],
        ],
    );

    $orderRef = 'SHOPEE-RECON-CRON-1';
    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '99',
        'order_status' => 'IN_CANCEL',
        'workflow_status' => MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL,
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->mock(ShopeeAdminOpenApiService::class, function ($mock): void {
        $mock->shouldReceive('isConfigured')->andReturn(true);
        $mock->shouldReceive('getOrderDetail')
            ->andReturn([
                'response' => [
                    'order_list' => [
                        ['order_status' => 'CANCELLED'],
                    ],
                ],
            ]);
    });

    Artisan::call('app:reconcile-omnichannel-buyer-cancel', ['--limit' => 10]);

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->first();
    expect($order)->not->toBeNull()
        ->and($order->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::CANCELLED);
});

/**
 * One Shopee order in Request Batal with 2 units reserved, and Shopee answering over (fake) HTTP.
 *
 * @return array{0: MarketplaceChannelOrder, 1: WarehouseItem}
 */
function requestBatalOrderWithShopeeStatus(string $orderRef, string $liveStatus, array $cancelAnswer = []): array
{
    config([
        'services.shopee_admin.partner_id' => 2053195,
        'services.shopee_admin.partner_key' => 'test-key',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
    ]);

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
        [
            'group' => 'shopee_admin',
            'name' => 'Shopee Admin OAuth',
            'value' => [
                'shop_id' => 76610113,
                'access_token' => 'access-main',
                'refresh_token' => 'refresh-main',
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ],
        ],
    );

    Http::fake([
        '*/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => ['order_list' => [['order_sn' => $orderRef, 'order_status' => $liveStatus]]],
        ]),
        '*/api/v2/order/handle_buyer_cancellation*' => Http::response($cancelAnswer),
        '*' => Http::response([], 404),
    ]);

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create();
    $stock = WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '76610113',
        'aria_warehouse_id' => $warehouse->id,
        'order_status' => 'IN_CANCEL',
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    return [$order->fresh(), $stock];
}

function requestBatalTabUrl(): string
{
    return route('omnichannel.orders.index', ['view' => 'orders', 'ops_bucket' => 'request_cancel']);
}

it('clears an order Shopee already cancelled when the user answers the request', function (string $route) {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    $admin = User::factory()->create();
    [$order, $stock] = requestBatalOrderWithShopeeStatus('SHOPEE-ALREADY-CANCELLED', 'CANCELLED', [
        'error' => 'order.order_status_invalid',
        'message' => 'Order status is invalid.',
    ]);
    expect((float) $stock->fresh()->quantity)->toBe(8.0);

    $this->actingAs($admin)->get(requestBatalTabUrl())->assertOk()->assertSee('SHOPEE-ALREADY-CANCELLED', false);

    $this->actingAs($admin)
        ->from(requestBatalTabUrl())
        ->post(route($route, ['channel' => 'shopee', 'orderRef' => $order->order_ref]))
        ->assertRedirect(requestBatalTabUrl())
        ->assertSessionMissing('error')
        ->assertSessionHas('success', fn (string $message) => str_contains($message, 'sudah dibatalkan di marketplace'));

    $order->refresh();
    expect($order->order_status)->toBe('CANCELLED')
        ->and($order->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::CANCELLED)
        ->and($order->ops_bucket_code)->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_CANCELLED)
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', $order->order_ref)->count())->toBe(0)
        ->and((float) $stock->fresh()->quantity)->toBe(10.0)
        ->and((float) $stock->fresh()->on_order)->toBe(0.0);

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'handle_buyer_cancellation'));

    $this->actingAs($admin)->get(requestBatalTabUrl())->assertOk()->assertDontSee('SHOPEE-ALREADY-CANCELLED', false);
})->with([
    'terima' => 'omnichannel.orders.accept-buyer-cancellation',
    'tolak' => 'omnichannel.orders.reject-buyer-cancellation',
]);

it('takes an order out of request batal when the buyer request is no longer active at Shopee', function () {
    [$order, $stock] = requestBatalOrderWithShopeeStatus('SHOPEE-REQUEST-WITHDRAWN', 'READY_TO_SHIP');

    $notice = app(OmnichannelBuyerCancellationResponseService::class)->accept(User::factory()->create(), $order);

    expect($notice)->toContain('sudah tidak aktif')->toContain('READY_TO_SHIP')
        ->and($order->fresh()->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS)
        ->and((float) $stock->fresh()->quantity)->toBe(8.0);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'handle_buyer_cancellation'));
});

it('sends the answer while the request is active and shows the reason when Shopee refuses it', function () {
    [$order, $stock] = requestBatalOrderWithShopeeStatus('SHOPEE-REFUSED', 'IN_CANCEL', [
        'error' => 'order.cancel_not_allowed',
        'message' => 'Logistics already arranged.',
    ]);

    expect(fn () => app(OmnichannelBuyerCancellationResponseService::class)->accept(User::factory()->create(), $order))
        ->toThrow(InvalidArgumentException::class, 'order.cancel_not_allowed — Logistics already arranged.');

    Http::assertSent(fn ($request) => str_contains($request->url(), 'handle_buyer_cancellation')
        && $request['operation'] === 'ACCEPT');
    expect($order->fresh()->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL)
        ->and((float) $stock->fresh()->quantity)->toBe(8.0);
});

it('keeps the order when Shopee cannot be reached', function () {
    [$order] = requestBatalOrderWithShopeeStatus('SHOPEE-UNREACHABLE', 'CANCELLED');
    $this->mock(ShopeeAdminOpenApiService::class, function ($mock): void {
        $mock->shouldReceive('isConfigured')->andReturn(true);
        $mock->shouldReceive('getOrderDetail')->andThrow(new ConnectionException('timeout'));
    });

    expect(app(OmnichannelBuyerCancelMarketplaceReconcile::class)->reconcileOrder($order))->toBeFalse()
        ->and($order->fresh()->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL);
});

it('reconcile command reaches every candidate, not only the first chunk', function () {
    // The oldest ids have the newest events, so sorting by last_event_at and paging by id disagree.
    foreach (range(1, 25) as $i) {
        createMarketplaceChannelOrder([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'order_ref' => 'SHOPEE-RECON-MANY-'.$i,
            'shop_ref' => '99',
            'order_status' => 'IN_CANCEL',
            'posted_transaction_id' => 0,
            'last_event_at' => now()->subMinutes($i % 2 === 0 ? $i : 100 - $i),
            'first_received_at' => now(),
        ]);
    }
    $this->mock(ShopeeAdminOpenApiService::class, function ($mock): void {
        $mock->shouldReceive('isConfigured')->andReturn(true);
        $mock->shouldReceive('getOrderDetail')
            ->andReturn(['response' => ['order_list' => [['order_status' => 'CANCELLED']]]]);
    });

    Artisan::call('app:reconcile-omnichannel-buyer-cancel', ['--limit' => 40]);

    expect(MarketplaceChannelOrder::query()->where('order_status', 'IN_CANCEL')->count())->toBe(0);
});

it('registers the reconcile cron once and keeps the operator choice', function () {
    $command = 'app:reconcile-omnichannel-buyer-cancel --limit=40';
    ScheduledTask::query()->where('command', $command)->delete();
    $migration = require database_path('migrations/2026_12_31_140000_register_omnichannel_buyer_cancel_reconcile_scheduled_task.php');

    $migration->up();
    $task = ScheduledTask::query()->where('command', $command)->firstOrFail();
    expect((bool) $task->active)->toBeTrue()->and($task->frequency)->toBe('everyThirtyMinutes');

    $task->update(['active' => false]);
    $migration->up();
    expect(ScheduledTask::query()->where('command', $command)->count())->toBe(1)
        ->and((bool) $task->fresh()->active)->toBeFalse();
});
