<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceOrderShadow;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelMarketplaceReturnWorkflow;
use App\Services\Marketplace\OmnichannelPostReturnEligibility;
use App\Services\Marketplace\OmnichannelReturnPartialPrefillService;
use App\Services\Marketplace\OmnichannelReturnVerifyPostFollowUp;
use App\Services\PermissionGenerator;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    config([
        'marketplace.post_return.enabled' => true,
        'marketplace.post_return.dry_run' => false,
        'marketplace.post_return.require_physical_verify' => true,
        'marketplace.post_return.channels' => ['shopee'],
        'marketplace.post_sell.max_age_days' => 30,
    ]);
});

/**
 * @return array{warehouse: Addrbook, customer: Addrbook, item: Item, sell: Transaction, order: \App\Models\MarketplaceChannelOrder}
 */
function seedOldReturnWindowFixture(string $orderRef = '261117GVMEV7M0'): array
{
    $orderedAt = now()->subDays(45)->startOfDay();
    $lastEvent = now()->subDays(40)->startOfDay();

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'OLD-RET-SKU',
        'price' => 75000,
        'shopee_item_id' => 44110001,
        'shopee_model_id' => 44110002,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 8,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee CITOS',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        '9010',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $sellInvoice = 'SP-'.$orderRef;
    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $sellInvoice,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 75000),
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9010',
        'order_status' => 'TO_RETURN',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => $sell->id,
        'posted_at' => $orderedAt->copy()->addDays(3),
        'marketplace_ordered_at' => $orderedAt,
        'first_received_at' => $orderedAt,
        'last_event_at' => $lastEvent,
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9010,
        'external_order_sn' => $orderRef,
        'channel_status' => 'TO_RETURN',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'OLD-RET-SKU',
                    'qty' => 1,
                    'amount' => 75000,
                    'shopee_item_id' => 44110001,
                    'shopee_model_id' => 44110002,
                ],
            ],
        ],
        'last_event_at' => $lastEvent,
    ]);

    return compact('warehouse', 'customer', 'item', 'sell', 'order');
}

it('lists return rows older than 30 days on pending verification tab', function () {
    ['order' => $order] = seedOldReturnWindowFixture();

    $workflow = app(OmnichannelMarketplaceReturnWorkflow::class);

    expect($workflow->hasReturnSignal($order))->toBeTrue()
        ->and($workflow->listQuery(['status' => 'pending_verification', 'channel' => 'all'])
            ->where('id', $order->id)
            ->exists())->toBeTrue();
});

it('does not reject post eligibility for old return orders', function () {
    ['order' => $order] = seedOldReturnWindowFixture();

    $reject = app(OmnichannelPostReturnEligibility::class)->rejectReason($order);

    expect($reject)->not->toBe('Order di luar rolling window.')
        ->and($reject)->toBe('Belum diverifikasi penerimaan fisik.');
});

it('opens partial prefill for orders with both timestamps older than 30 days', function () {
    ['order' => $order] = seedOldReturnWindowFixture();

    $partial = app(OmnichannelReturnPartialPrefillService::class);

    expect($partial->canOffer($order))->toBeTrue();

    $built = $partial->build($order);
    expect($built['success'])->toBeTrue()
        ->and($built['prefill']['invoice'] ?? '')->toBe('RT-SP-261117GVMEV7M0');
});

it('verify posts RETURN for orders older than 30 days', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(['omnichannel-orders']);

    ['warehouse' => $warehouse, 'item' => $item, 'order' => $order] = seedOldReturnWindowFixture();

    app(OmnichannelMarketplaceReturnWorkflow::class)->verify($order, $user, null, false);

    $followUp = app(OmnichannelReturnVerifyPostFollowUp::class)->afterVerify($order->fresh());

    expect($followUp['posted'])->toBeTrue()
        ->and($followUp['post_error'])->toBeNull();

    $order->refresh();
    expect((int) $order->posted_return_transaction_id)->toBeGreaterThan(0)
        ->and((float) WarehouseItem::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('item_id', $item->id)
            ->value('quantity'))->toBe(9.0);
});

it('returns index shows old order without rolling window reject hint', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(['omnichannel-orders']);

    ['order' => $order] = seedOldReturnWindowFixture();

    actingAs($user)
        ->get(route('omnichannel.returns.index', ['status' => 'pending_verification']))
        ->assertOk()
        ->assertSee('261117GVMEV7M0', false)
        ->assertDontSee('Order di luar rolling window.');
});
