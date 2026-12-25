<?php

use App\Models\Addrbook;
use App\Models\Jubelioorder;
use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Jubelio\JubelioOrderSyncStatus;
use App\Services\Marketplace\MarketplaceSellPostGuard;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelPostSellBlockEvaluator;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
        'marketplace.post_sell.fallback_jubelio_customer' => true,
    ]);
});

it('does not treat stale posted_transaction_id as native already posted', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $orderRef = 'STALE-POSTED-ID-1';

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 99999999,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $guard = app(MarketplaceSellPostGuard::class);

    expect($guard->nativeAlreadyPosted($order))->toBeFalse()
        ->and($guard->verifiedPostedSellTransactionId($order))->toBeNull();
});

it('clears stale posted_transaction_id but keeps posted_at on flags refresh', function () {
    ['order' => $order] = stalePostedFixture();
    $postedAt = now()->subHour();
    $order->forceFill(['posted_at' => $postedAt])->saveQuietly();

    expect(app(MarketplaceSellPostGuard::class)->clearStalePostedTransactionId($order))->toBeTrue();

    $order->refresh();

    expect((int) $order->posted_transaction_id)->toBe(0)
        ->and($order->posted_at)->not->toBeNull();
});

it('refresh post sell endpoint does not persist transaction sudah ada when txn was deleted', function () {
    ['order' => $order] = stalePostedFixture('STALE-REFRESH-ROUTE');

    Permission::findOrCreate('omnichannel-orders', 'web');
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $order->forceFill([
        'post_sell_block_reason' => 'Transaction sudah ada.',
        'post_sell_kpi_error' => true,
    ])->saveQuietly();

    $this->actingAs($user)
        ->post(route('omnichannel.orders.refresh-post-sell-status', [
            'channel' => 'shopee',
            'orderRef' => $order->order_ref,
        ]))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();

    expect((int) $order->posted_transaction_id)->toBe(0)
        ->and($order->post_sell_block_reason)->not->toBe('Transaction sudah ada.');
});

it('ghost jubelio success still does not block native post eligibility', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $orderRef = 'GHOST-NO-BLOCK-2';

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $invoice = app(OmnichannelPostSellEligibility::class)->resolveInvoice($order);

    Jubelioorder::create([
        'jubelio_order_id' => 'ghost-no-block-2',
        'source' => 2,
        'invoice' => $invoice,
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 2,
        'error_type' => JubelioOrderSyncStatus::SUCCESS,
        'error' => 'Transaksi sudah ada.',
    ]);

    $guard = app(MarketplaceSellPostGuard::class);

    expect($guard->invoiceTaken($invoice))->toBeFalse()
        ->and(app(OmnichannelPostSellEligibility::class)->rejectReason($order->fresh()))
        ->not->toBe('Transaction sudah ada.');

    app(OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order->fresh());
    $reason = app(OmnichannelPostSellBlockEvaluator::class)->primaryBlockReason($order->fresh());

    expect($reason === null || ! str_contains((string) $reason, 'Transaction sudah ada'))->toBeTrue();
});

it('verifies posted_transaction_id against sell invoice candidates', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $orderRef = 'VERIFIED-POST-1';
    $invoice = 'SP-'.$orderRef;

    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $invoice,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => $txn->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    expect(app(MarketplaceSellPostGuard::class)->nativeAlreadyPosted($order))->toBeTrue();
});

/**
 * @return array{order: MarketplaceChannelOrder}
 */
function stalePostedFixture(string $orderRef = 'STALE-POSTED-FLAGS'): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    MarketplaceChannelOrder::query()->whereKey($order->id)->update(['posted_transaction_id' => 88888888]);
    $order->refresh();

    return compact('order');
}
