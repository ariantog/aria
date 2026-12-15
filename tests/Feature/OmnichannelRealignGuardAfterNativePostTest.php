<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceSellPostGuard;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOnOrderStaleReservationRelease;
use App\Services\Marketplace\OmnichannelOrderPostFixActions;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    config([
        'marketplace.on_order.enabled' => true,
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee'],
    ]);
});

function realignGuardOrdersUser(): User
{
    Permission::findOrCreate('omnichannel-orders', 'web');
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    return $user;
}

/**
 * @return array{
 *     order: \App\Models\MarketplaceChannelOrder,
 *     item: Item,
 *     oldWarehouse: Addrbook,
 *     newWarehouse: Addrbook,
 *     orderRef: string,
 * }
 */
function nativePostedWithStalePickupReservationFixture(string $orderRef = 'SHOPEE-NATIVE-STALE-REALIGN'): array
{
    $oldWarehouse = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $newWarehouse = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);
    $customer = Addrbook::factory()->customer()->create();

    Jubeliosync::create([
        'warehouse_id' => $newWarehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'CITOS',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        '76610261',
        (int) $newWarehouse->id,
        (int) $customer->id,
    );

    $item = Item::factory()->create(['code' => 'NATIVE-STALE-REALIGN-SKU']);
    WarehouseItem::create([
        'warehouse_id' => $oldWarehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 1,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $newWarehouse->id,
        'item_id' => $item->id,
        'quantity' => 4,
        'on_order' => 2,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $oldWarehouse->id,
        'item_id' => $item->id,
        'qty' => 1,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '76610261',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $newWarehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ]);

    $invoice = app(OmnichannelPostSellEligibility::class)->resolveInvoice($order);

    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $invoice,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $newWarehouse->id,
        'receiver_id' => $customer->id,
    ]);

    $order->forceFill(['posted_transaction_id' => $txn->id])->saveQuietly();

    expect(app(MarketplaceSellPostGuard::class)->nativeAlreadyPosted($order->fresh()))->toBeTrue()
        ->and(app(OmnichannelOnOrderStaleReservationRelease::class)->orderHasStaleReservations($order->fresh()))
        ->toBeTrue();

    return compact('order', 'item', 'oldWarehouse', 'newWarehouse', 'orderRef');
}

it('blocks realign pickup POST when native sell already posted', function () {
    ['order' => $order, 'oldWarehouse' => $oldWarehouse, 'orderRef' => $orderRef] =
        nativePostedWithStalePickupReservationFixture();

    $user = realignGuardOrdersUser();

    $this->actingAs($user)
        ->post(route('omnichannel.orders.realign-pickup-on-order', [
            'channel' => 'shopee',
            'orderRef' => $orderRef,
        ]))
        ->assertRedirect()
        ->assertSessionHas('warning');

    expect(
        MarketplaceOnOrderReservation::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderRef)
            ->where('warehouse_id', $oldWarehouse->id)
            ->exists(),
    )->toBeTrue();
});

it('offers stale reservation release instead of realign when txn sudah ada', function () {
    ['order' => $order, 'orderRef' => $orderRef] = nativePostedWithStalePickupReservationFixture();

    $user = realignGuardOrdersUser();
    $blockReason = 'Native post diblokir: Transaction sudah ada (SELL #666341).';

    $fixActions = app(OmnichannelOrderPostFixActions::class)->forOrder(
        $order->fresh(),
        $blockReason,
        [],
        $user,
    );

    $release = collect($fixActions)->firstWhere('id', 'release-stale-on-order-reservations');
    expect($release)->not->toBeNull()
        ->and($release['method'] ?? null)->toBe('post')
        ->and($release['label'])->toBe('Hapus reservasi usang (order ini)')
        ->and(collect($fixActions)->firstWhere('id', 'realign-pickup-on-order'))->toBeNull();

    $this->actingAs($user)
        ->get(route('omnichannel.orders.show', ['channel' => 'shopee', 'orderRef' => $orderRef]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-post-fix-release-stale-on-order-reservations"', false)
        ->assertDontSee('data-testid="omnichannel-post-fix-realign-pickup-on-order"', false);
});

it('hides realign fix action when native posted even if block reason is empty', function () {
    ['order' => $order] = nativePostedWithStalePickupReservationFixture('SHOPEE-NATIVE-STALE-EMPTY-BLOCK');

    $user = realignGuardOrdersUser();

    $fixActions = app(OmnichannelOrderPostFixActions::class)->forOrder(
        $order->fresh(),
        null,
        [],
        $user,
    );

    expect(collect($fixActions)->firstWhere('id', 'realign-pickup-on-order'))->toBeNull();
});