<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubelioorder;
use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Jubelio\JubelioOrderSyncStatus;
use App\Services\Marketplace\MarketplaceSellPostGuard;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.fallback_jubelio_customer' => true,
    ]);
});

function ghostCaseFixture(string $orderRef = '26120305M91J2E'): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'GHOST-SKU',
        'price' => 50000,
        'shopee_item_id' => 880099,
        'shopee_model_id' => 990099,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9001,
        'external_order_sn' => $orderRef,
        'channel_status' => 'SHIPPED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'GHOST-SKU',
                    'qty' => 1,
                    'shopee_item_id' => 880099,
                    'shopee_model_id' => 990099,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 1,
    ]);

    return compact('warehouse', 'customer', 'item', 'order');
}

function omnichannelToolsUser(): User
{
    Permission::findOrCreate('omnichannel-orders', 'web');
    Permission::findOrCreate('omnichannel-tools', 'web');
    $user = User::factory()->create();
    $user->givePermissionTo(['omnichannel-orders', 'omnichannel-tools']);

    return $user;
}

it('does not finish jubelio sell as SUCCESS when no aria transaction exists', function () {
    $invoice = 'SP-GHOST-NO-TXN';
    $jubelio = Jubelioorder::query()->create([
        'jubelio_order_id' => 'ghost-no-txn',
        'invoice' => $invoice,
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
        'error_type' => 0,
        'run_count' => 0,
        'source' => 1,
    ]);

    $guard = app(MarketplaceSellPostGuard::class);
    $result = $guard->finishJubelioSellOnExistingInvoice($jubelio, 1, 1, $invoice);

    $jubelio->refresh();

    expect($result['success'])->toBeTrue()
        ->and($result['transaction_id'])->toBeNull()
        ->and((int) $jubelio->status)->toBe(2)
        ->and((int) $jubelio->error_type)->toBe(JubelioOrderSyncStatus::ERROR_SKIPPED)
        ->and((string) $jubelio->error)->toContain(JubelioOrderSyncStatus::MESSAGE_NATIVE_SELL_DEFERRED);
});

it('detects ghost success rows and ignores them for invoiceTaken', function () {
    $invoice = 'SP-GHOST-TAKEN';
    $jubelio = Jubelioorder::query()->create([
        'jubelio_order_id' => 'ghost-taken',
        'invoice' => $invoice,
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 2,
        'error_type' => JubelioOrderSyncStatus::SUCCESS,
        'error' => 'Transaksi sudah ada.',
        'run_count' => 0,
        'source' => 1,
    ]);

    $guard = app(MarketplaceSellPostGuard::class);

    expect($guard->isGhostJubelioSellSuccess($jubelio))->toBeTrue()
        ->and($guard->invoiceTaken($invoice))->toBeFalse();

    $guard->resetGhostJubelioSellSuccess($jubelio);
    $jubelio->refresh();

    expect((int) $jubelio->status)->toBe(0)
        ->and($jubelio->error)->toBeNull();
});

it('resets ghost jubelio queue from omnichannel maintainer route', function () {
    ['order' => $order] = ghostCaseFixture('GHOST-RESET-ROUTE');
    $user = omnichannelToolsUser();
    $guard = app(MarketplaceSellPostGuard::class);
    $invoice = app(\App\Services\Marketplace\OmnichannelPostSellEligibility::class)->resolveInvoice($order);

    Jubelioorder::query()->create([
        'jubelio_order_id' => 'ghost-reset-route',
        'invoice' => $invoice,
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 2,
        'error_type' => JubelioOrderSyncStatus::SUCCESS,
        'error' => 'Transaksi sudah ada.',
        'run_count' => 0,
        'source' => 1,
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.reset-jubelio-ghost-queue', [
            'channel' => 'shopee',
            'orderRef' => $order->order_ref,
        ]))
        ->assertRedirect()
        ->assertSessionHas('success');

    $ghost = $guard->findGhostJubelioSellForInvoice($invoice);
    expect($ghost)->toBeNull();

    app(OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order->fresh());
    $reason = $order->fresh()->post_sell_block_reason;
    expect($reason === null || ! str_contains((string) $reason, 'Transaction sudah ada'))->toBeTrue();
});