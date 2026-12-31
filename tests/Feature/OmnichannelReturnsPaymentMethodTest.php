<?php

use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderListTotalsPersist;
use App\Services\Marketplace\MarketplaceChannelOrderPaymentMethodResolver;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\PermissionGenerator;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
});

it('shows payment method column on marketplace returns list', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'order_payment_method')) {
        test()->markTestSkipped('order_payment_method column not migrated.');
    }

    $user = User::factory()->create(['id' => User::SUPERADMIN_ID]);

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'RET-PAY-METHOD-1',
        'shop_ref' => '9001',
        'order_status' => 'TO_RETURN',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
        'order_payment_method' => 'ShopeePay',
    ]);

    $this->actingAs($user)
        ->get(route('omnichannel.returns.index', ['invoice' => 'RET-PAY-METHOD-1']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-payment-method-header"', false)
        ->assertSee('Metode pembayaran', false)
        ->assertSee('data-testid="omnichannel-returns-payment-method-', false)
        ->assertSee('ShopeePay', false);
});

it('resolves payment method from shopee and tiktok order shapes', function () {
    $resolver = app(MarketplaceChannelOrderPaymentMethodResolver::class);

    expect($resolver->fromShopeeOrderRow(['payment_method' => 'Credit Card']))->toBe('Credit Card')
        ->and($resolver->fromShopeeOrderRow(['payment_info' => ['payment_method' => 'Bank Transfer']]))->toBe('Bank Transfer')
        ->and($resolver->fromShopeeOrderRow(['cod' => true]))->toBe('COD')
        ->and($resolver->fromWebhookData(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, [
            'payment_method' => 'COD',
        ]))->toBe('COD');

    expect($resolver->fromTikTokOrderRow(['payment_method_name' => 'ShopeePay']))->toBe('ShopeePay')
        ->and($resolver->fromTikTokOrderRow(['payment' => ['payment_method' => 'Wallet']]))->toBe('Wallet')
        ->and($resolver->fromTikTokOrderRow(['payment_method_name' => '5']))->toBe('COD');
});

it('persists payment method from shopee detail row during list totals persist', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'order_payment_method')) {
        test()->markTestSkipped('order_payment_method column not migrated.');
    }

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'LIST-PERSIST-PM-S',
        'shop_ref' => '1',
        'order_status' => 'TO_RETURN',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    app(MarketplaceChannelOrderListTotalsPersist::class)->persistFromShopeeOrderRow($order, [
        'total_amount' => 50000,
        'payment_method' => 'COD',
        'item_list' => [
            ['item_sku' => 'SKU-A', 'model_quantity_purchased' => 1],
        ],
    ]);

    $order->refresh();
    expect($order->order_payment_method)->toBe('COD');
});