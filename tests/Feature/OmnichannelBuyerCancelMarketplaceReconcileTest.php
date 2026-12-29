<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\Setting;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelBuyerCancelMarketplaceReconcile;
use App\Services\Marketplace\OmnichannelBuyerCancellationResponseService;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use Illuminate\Support\Facades\Artisan;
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
            ->with($orderRef, 76610113, 'order_status')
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

    $this->mock(ShopeeAdminOpenApiService::class, function ($mock) use ($orderRef): void {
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