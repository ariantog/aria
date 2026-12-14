<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceWarehouseSync;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelMarketplaceReturnWorkflow;
use App\Services\Marketplace\OmnichannelPostReturnEligibility;
use App\Services\Marketplace\OmnichannelReturnOrderPoster;
use App\Services\Marketplace\OmnichannelReturnVerifyPostFollowUp;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;

beforeEach(function () {
    config([
        'marketplace.post_return.enabled' => true,
        'marketplace.post_return.dry_run' => false,
        'marketplace.post_return.require_physical_verify' => true,
        'marketplace.post_return.max_age_days' => 60,
        'marketplace.post_return.channels' => ['tiktok', 'tokopedia'],
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.channels' => ['tiktok'],
        'marketplace.post_sell.fetch_tiktok_lines_on_post' => false,
    ]);
});

function seedTikTokCancelReturnVerifyFixture(
    string $sellInvoice,
    bool $useSuffixedCanonicalMapping = true,
): array {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    $item = Item::factory()->create([
        'code' => 'TT-RET-VERIFY-SKU',
        'tiktok_shop_product_id' => 'PROD-CANCEL-1',
        'tiktok_shop_sku_id' => 'SKU-CANCEL-1',
        'price' => 75000,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 8,
        'on_order' => 0,
    ]);

    if ($useSuffixedCanonicalMapping) {
        Jubeliosync::create([
            'warehouse_id' => $warehouse->id,
            'customer_id' => $customer->id,
            'jubelio_store_id' => 32327,
            'jubelio_store_name' => 'TikTok Online',
            'jubelio_location_id' => 8,
            'jubelio_location_name' => 'Online',
            'bin_id' => 0,
        ]);
    }

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        'commerce_platform' => '',
        'shop_ref' => '7495540735365777507',
        'shop_cipher' => '7495540735365777507',
        'shop_name' => 'TikTok Test',
        'platform_location_id' => '',
        'platform_warehouse_id' => 'WH-1',
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
    ]);

    $orderRef = '587512117488747520';

    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $sellInvoice,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 150000),
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'commerce_platform' => 'TIKTOK_SHOP',
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'order_status' => 'CANCEL',
        'aria_warehouse_id' => $warehouse->id,
        'expected_sell_invoice' => 'TT-'.$orderRef.'-32327',
        'posted_transaction_id' => $sell->id,
        'posted_at' => now()->subDays(3),
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(5),
        'marketplace_ordered_at' => now()->subDays(10),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'idempotency_key' => 'tt-return-verify-lines',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'line_items' => [[
                    'seller_sku' => 'TT-RET-VERIFY-SKU',
                    'quantity' => 2,
                    'product_id' => 'PROD-CANCEL-1',
                    'sku_id' => 'SKU-CANCEL-1',
                ]],
            ],
        ],
    ]);

    return compact('warehouse', 'customer', 'item', 'order', 'sell', 'orderRef');
}

it('return eligibility finds linked sell via posted_transaction_id when canonical suffix differs', function () {
    $orderRef = '587512117488747520';
    ['order' => $order] = seedTikTokCancelReturnVerifyFixture(
        sellInvoice: 'TT-'.$orderRef,
        useSuffixedCanonicalMapping: true,
    );

    $eligibility = app(OmnichannelPostReturnEligibility::class);

    expect($eligibility->resolveSellInvoice($order))->toBe('TT-'.$orderRef.'-32327')
        ->and($eligibility->resolveLinkedSellInvoice($order))->toBe('TT-'.$orderRef)
        ->and($eligibility->rejectReason($order->fresh()))->toBe('Belum diverifikasi penerimaan fisik.');
});

it('verify posts RETURN for tiktok cancel when sell invoice uses store suffix needle', function () {
    $user = User::factory()->create(['id' => 1]);
    ['order' => $order, 'orderRef' => $orderRef, 'sell' => $sell, 'warehouse' => $warehouse, 'item' => $item] = seedTikTokCancelReturnVerifyFixture(
        sellInvoice: 'TT-587512117488747520-32327',
    );

    $eligibility = app(OmnichannelPostReturnEligibility::class);
    expect($eligibility->rejectReason($order->fresh()))->toBe('Belum diverifikasi penerimaan fisik.');

    actingAs($user)
        ->post(route('omnichannel.returns.verify', $order))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    expect($order->return_verified_at)->not->toBeNull()
        ->and((int) $order->posted_return_transaction_id)->toBeGreaterThan(0)
        ->and(Transaction::query()->where('invoice', 'RT-TT-'.$orderRef.'-32327')->exists())->toBeTrue();

    $stock = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->value('quantity');
    expect((float) $stock)->toBe(10.0);
});

it('verified tab without posted return shows same verify button and one click posts stock', function () {
    $user = User::factory()->create(['id' => 1]);
    ['order' => $order, 'orderRef' => $orderRef, 'warehouse' => $warehouse, 'item' => $item, 'sell' => $sell] = seedTikTokCancelReturnVerifyFixture(
        sellInvoice: 'TT-587512117488747520-32327',
    );

    $order->forceFill([
        'return_verified_at' => now(),
        'return_verified_by' => $user->id,
    ])->save();

    actingAs($user)
        ->get(route('omnichannel.returns.index', ['status' => 'verified', 'invoice' => $orderRef]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-verify-'.$order->id.'"', false)
        ->assertDontSee('data-testid="omnichannel-returns-post-'.$order->id.'"', false)
        ->assertSee('data-testid="omnichannel-returns-order-ref-link-'.$order->id.'"', false)
        ->assertSee('data-testid="omnichannel-returns-sell-invoice-link-'.$order->id.'"', false)
        ->assertSee(route('transactions.show', $sell->id), false);

    actingAs($user)
        ->post(route('omnichannel.returns.verify', $order))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    expect((int) $order->posted_return_transaction_id)->toBeGreaterThan(0)
        ->and($order->return_verified_at)->not->toBeNull();

    $stock = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->value('quantity');
    expect((float) $stock)->toBe(10.0);
});

it('pending verification tab still shows verify only not post return', function () {
    $user = User::factory()->create(['id' => 1]);
    ['order' => $order, 'orderRef' => $orderRef] = seedTikTokCancelReturnVerifyFixture(
        sellInvoice: 'TT-587512117488747520-32327',
    );

    actingAs($user)
        ->get(route('omnichannel.returns.index', ['status' => 'pending_verification', 'invoice' => $orderRef]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-verify-'.$order->id.'"', false)
        ->assertDontSee('data-testid="omnichannel-returns-post-'.$order->id.'"', false);
});

it('afterVerify posts RETURN when bare sell exists but canonical invoice has jubelio suffix', function () {
    ['order' => $order, 'orderRef' => $orderRef] = seedTikTokCancelReturnVerifyFixture(
        sellInvoice: 'TT-587512117488747520',
    );

    $order->forceFill([
        'return_verified_at' => now(),
        'return_verified_by' => 1,
    ])->save();

    $order = $order->fresh();
    $eligibility = app(OmnichannelPostReturnEligibility::class);
    expect($eligibility->rejectReason($order))->toBeNull();

    $result = app(OmnichannelReturnVerifyPostFollowUp::class)->afterVerify($order->fresh());

    expect($result['posted'])->toBeTrue()
        ->and($result['post_error'])->toBeNull()
        ->and(Transaction::query()->where('invoice', 'RT-TT-'.$orderRef)->exists())->toBeTrue();
});

function seedTikTokCompletedOpsConfirmReturnFixture(): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    $item = Item::factory()->create([
        'code' => 'TT-COMPLETED-OPS-SKU',
        'tiktok_shop_product_id' => 'PROD-COMPLETED-1',
        'tiktok_shop_sku_id' => 'SKU-COMPLETED-1',
        'price' => 99000,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 3,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 32327,
        'jubelio_store_name' => 'TikTok Online',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        'commerce_platform' => '',
        'shop_ref' => '7495540735365777507',
        'shop_cipher' => '7495540735365777507',
        'shop_name' => 'TikTok Test',
        'platform_location_id' => '',
        'platform_warehouse_id' => 'WH-1',
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
    ]);

    $orderRef = '587576896772736800';

    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'TT-'.$orderRef.'-32327',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 198000),
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'commerce_platform' => 'TIKTOK_SHOP',
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'order_status' => 'COMPLETED',
        'aria_warehouse_id' => $warehouse->id,
        'expected_sell_invoice' => 'TT-'.$orderRef.'-32327',
        'posted_transaction_id' => $sell->id,
        'posted_at' => now()->subDays(2),
        'return_verified_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(3),
        'marketplace_ordered_at' => now()->subDays(5),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'idempotency_key' => 'tt-completed-ops-lines',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'COMPLETED',
                'line_items' => [[
                    'seller_sku' => 'TT-COMPLETED-OPS-SKU',
                    'quantity' => 2,
                    'product_id' => 'PROD-COMPLETED-1',
                    'sku_id' => 'SKU-COMPLETED-1',
                    'display_status' => 'COMPLETED',
                ]],
            ],
        ],
    ]);

    return compact('warehouse', 'customer', 'item', 'order', 'sell', 'orderRef');
}

it('verify with completed ops confirm posts RETURN when return gate absent', function () {
    $user = User::factory()->create(['id' => 1]);
    ['order' => $order, 'orderRef' => $orderRef, 'warehouse' => $warehouse, 'item' => $item] = seedTikTokCompletedOpsConfirmReturnFixture();

    $eligibility = app(OmnichannelPostReturnEligibility::class);
    expect($eligibility->passesReturnGate($order))->toBeFalse()
        ->and($eligibility->rejectReason($order->fresh()))->toBe('Order belum memenuhi gate return/cancelled.');

    $poster = app(OmnichannelReturnOrderPoster::class);
    expect($poster->postOrder($order->fresh(), false)['error'])->toBe('Order belum memenuhi gate return/cancelled.');

    actingAs($user)
        ->post(route('omnichannel.returns.verify', $order), ['confirm_completed_return' => '1'])
        ->assertRedirect()
        ->assertSessionHas('success')
        ->assertSessionHasNoErrors();

    $order->refresh();
    expect($order->return_verified_at)->not->toBeNull()
        ->and($order->return_verify_note)->toBe(OmnichannelMarketplaceReturnWorkflow::COMPLETED_TIKTOK_OPS_VERIFY_NOTE_PREFIX)
        ->and((int) $order->posted_return_transaction_id)->toBeGreaterThan(0)
        ->and(Transaction::query()->where('invoice', 'RT-TT-'.$orderRef.'-32327')->exists())->toBeTrue();

    $stock = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->value('quantity');
    expect((float) $stock)->toBe(5.0);
});

it('stamps completed ops marker and posts RETURN when already verified without marker', function () {
    $user = User::factory()->create(['id' => 1]);
    ['order' => $order, 'orderRef' => $orderRef, 'warehouse' => $warehouse, 'item' => $item] = seedTikTokCompletedOpsConfirmReturnFixture();

    $order->forceFill([
        'return_verified_at' => now()->subDay(),
        'return_verified_by' => $user->id,
        'return_verify_note' => 'Verified sebelum prefix ops confirm',
    ])->save();

    $eligibility = app(OmnichannelPostReturnEligibility::class);
    expect($eligibility->rejectReason($order->fresh()))->toBe('Order belum memenuhi gate return/cancelled.');

    actingAs($user)
        ->post(route('omnichannel.returns.verify', $order), ['confirm_completed_return' => '1'])
        ->assertRedirect()
        ->assertSessionHas('success')
        ->assertSessionHasNoErrors();

    $order->refresh();
    expect($order->return_verify_note)->toBe(OmnichannelMarketplaceReturnWorkflow::COMPLETED_TIKTOK_OPS_VERIFY_NOTE_PREFIX)
        ->and((int) $order->posted_return_transaction_id)->toBeGreaterThan(0)
        ->and(Transaction::query()->where('invoice', 'RT-TT-'.$orderRef.'-32327')->exists())->toBeTrue();

    $stock = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->value('quantity');
    expect((float) $stock)->toBe(5.0);
});

it('verified completed ops override can re-post RETURN from verified tab', function () {
    $user = User::factory()->create(['id' => 1]);
    ['order' => $order, 'orderRef' => $orderRef, 'warehouse' => $warehouse, 'item' => $item] = seedTikTokCompletedOpsConfirmReturnFixture();

    $order->forceFill([
        'return_verified_at' => now(),
        'return_verified_by' => $user->id,
        'return_verify_note' => OmnichannelMarketplaceReturnWorkflow::COMPLETED_TIKTOK_OPS_VERIFY_NOTE_PREFIX,
    ])->save();

    expect(app(OmnichannelPostReturnEligibility::class)->rejectReason($order->fresh()))->toBeNull();

    actingAs($user)
        ->post(route('omnichannel.returns.post', $order))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    expect((int) $order->posted_return_transaction_id)->toBeGreaterThan(0);

    $stock = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->value('quantity');
    expect((float) $stock)->toBe(5.0);
});