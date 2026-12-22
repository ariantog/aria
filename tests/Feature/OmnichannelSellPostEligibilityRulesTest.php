<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderAwbDocumentState;
use App\Services\Marketplace\MarketplaceChannelOrderAwbPrintGuard;
use App\Services\Marketplace\MarketplaceChannelOrderPostSellFlags;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOrderSellPostListState;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher;
use App\Services\Marketplace\OmnichannelReadyToShipClearService;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
    ]);

    foreach ([
        'database/migrations/2026_12_03_120000_add_post_sell_flags_to_marketplace_channel_orders.php',
        'database/migrations/2026_12_03_140000_add_ops_bucket_and_kpi_flags_to_marketplace_channel_orders.php',
        'database/migrations/2026_12_03_160000_add_post_sell_block_reason_to_marketplace_channel_orders.php',
        'database/migrations/2026_12_05_200000_add_ready_to_ship_cleared_columns_to_marketplace_channel_orders.php',
        'database/migrations/2026_11_24_220000_add_awb_document_ready_columns_to_marketplace_channel_orders.php',
    ] as $migration) {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            Artisan::call('migrate', ['--force' => true]);
        }
        Artisan::call('migrate', ['--path' => $migration, '--force' => true]);
    }
});

function sellPostEligibilityFixture(string $orderRef, string $channel, string $status, array $extra = []): MarketplaceChannelOrder
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'ELIG-'.$orderRef,
        'price' => 50000,
        'shopee_item_id' => 88091,
        'shopee_model_id' => 99091,
        'tiktok_shop_product_id' => 'prod-'.$orderRef,
        'tiktok_shop_sku_id' => 'sku-'.$orderRef,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    \App\Models\Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        $channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE
            ? \App\Models\MarketplaceWarehouseSync::CHANNEL_SHOPEE
            : \App\Models\MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        '9001',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $now = now();

    $order = createMarketplaceChannelOrder(array_merge([
        'channel' => $channel,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => $status,
        'aria_warehouse_id' => $warehouse->id,
        'expected_sell_invoice' => 'INV-'.$orderRef,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ], $extra));

    if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
        MarketplaceOrderShadow::query()->updateOrCreate(
            [
                'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
                'external_order_sn' => $orderRef,
            ],
            [
                'shop_id' => 9001,
                'channel_status' => $status,
                'line_summary' => [
                    'lines' => [[
                        'sku' => 'ELIG-'.$orderRef,
                        'qty' => 1,
                        'amount' => 50000,
                        'shopee_item_id' => 88091,
                        'shopee_model_id' => 99091,
                    ]],
                ],
                'last_event_at' => $now,
            ],
        );
    }

    return $order->fresh();
}

function assertSellPostNotEligible(MarketplaceChannelOrder $order): void
{
    $flags = app(MarketplaceChannelOrderPostSellFlags::class)->computeForOrder($order);
    $listState = app(OmnichannelOrderSellPostListState::class)->resolve($order);

    expect($flags['post_sell_kpi_eligible'])->toBeFalse("expected not kpi-eligible for {$order->order_ref}")
        ->and($listState['state'])->not->toBe(OmnichannelOrderSellPostListState::STATE_ELIGIBLE);
}

function assertSellPostEligible(MarketplaceChannelOrder $order): void
{
    $flags = app(MarketplaceChannelOrderPostSellFlags::class)->computeForOrder($order);
    $listState = app(OmnichannelOrderSellPostListState::class)->resolve($order);

    expect($flags['post_sell_kpi_eligible'])->toBeTrue("expected kpi-eligible for {$order->order_ref}")
        ->and($listState['state'])->toBe(OmnichannelOrderSellPostListState::STATE_ELIGIBLE);
}

it('does not mark shopee instant pre-ship order eligible after awb download only', function () {
    $order = sellPostEligibilityFixture(
        'INST-SHOPEE-AWB',
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'READY_TO_SHIP',
        [
            'shipping_agent' => 'Shopee Instant',
            'awb_document_requested_at' => now(),
            'awb_document_ready_at' => now(),
        ],
    );

    assertSellPostNotEligible($order);

    $user = User::factory()->create();
    app(MarketplaceChannelOrderAwbPrintGuard::class)->recordSuccessfulPrints(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        [$order->order_ref],
        $user,
    );

    app(OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order->fresh());

    assertSellPostNotEligible($order->fresh());
    expect(app(OmnichannelPostSellEligibility::class)->isEligibleForPosting($order->fresh()))->toBeFalse();

    $cron = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);
    expect($cron['posted'])->toBeFalse()
        ->and($cron['skipped'])->toBeTrue();
});

it('does not mark tiktok instant pre-ship order eligible after awb download only', function () {
    $order = sellPostEligibilityFixture(
        'INST-TT-AWB',
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'AWAITING_COLLECTION',
        [
            'shipping_agent' => 'GoSend Instant',
            'awb_document_requested_at' => now(),
            'awb_document_ready_at' => now(),
        ],
    );

    assertSellPostNotEligible($order);

    $user = User::factory()->create();
    app(MarketplaceChannelOrderAwbPrintGuard::class)->recordSuccessfulPrints(
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        [$order->order_ref],
        $user,
    );
    app(OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order->fresh());

    assertSellPostNotEligible($order->fresh());
});

it('marks order eligible after sudah diserahkan kurir on pre-ship status', function () {
    $user = User::factory()->create();
    $order = sellPostEligibilityFixture(
        'HANDOFF-ELIG',
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'READY_TO_SHIP',
        [
            'shipping_agent' => 'Shopee Instant',
            'awb_document_ready_at' => now(),
            'awb_printed_at' => now(),
        ],
    );

    assertSellPostNotEligible($order);

    app(OmnichannelReadyToShipClearService::class)->clear($user, $order->fresh());

    assertSellPostEligible($order->fresh());
});

it('marks order eligible after real courier pickup status from marketplace', function () {
    $order = sellPostEligibilityFixture(
        'PICKUP-SHIPPED',
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'SHIPPED',
        ['shipping_agent' => 'JNE Express'],
    );

    assertSellPostEligible($order);
});

it('allows minta awb on premature shipped row without awb and handoff path still works', function () {
    $opsUser = User::factory()->create();
    $order = sellPostEligibilityFixture(
        'PREMATURE-PICKUP',
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'SHIPPED',
        ['shipping_agent' => 'GoSend Instant'],
    );

    assertSellPostEligible($order);

    $partition = app(MarketplaceChannelOrderAwbPrintGuard::class)->partitionOrdersForAwbPrint(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        [$order->order_ref],
        $opsUser,
    );
    expect($partition['allowed'])->toContain($order->order_ref);

    app(MarketplaceChannelOrderAwbDocumentState::class)->markDocumentRequested(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        [$order->order_ref],
    );
    app(MarketplaceChannelOrderAwbDocumentState::class)->markDocumentReady(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        [$order->order_ref],
    );

    $order2 = sellPostEligibilityFixture(
        'HANDOFF-PREMATURE',
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'SHIPPED',
        ['shipping_agent' => 'GoSend Instant'],
    );

    app(OmnichannelReadyToShipClearService::class)->clear($opsUser, $order2->fresh());
    assertSellPostEligible($order2->fresh());
});

it('still allows manual instant post from detail when awb printed before pickup', function () {
    $order = sellPostEligibilityFixture(
        'MANUAL-INST-OVERRIDE',
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'PROCESSED',
        [
            'shipping_agent' => 'Shopee Instant',
            'awb_printed_at' => now(),
        ],
    );

    $eligibility = app(OmnichannelPostSellEligibility::class);
    expect($eligibility->isEligibleForPosting($order))->toBeFalse()
        ->and($eligibility->canOfferManualPost($order))->toBeTrue();

    $cron = app(OmnichannelShippedOrderPoster::class)->postOrder($order, false);
    expect($cron['skipped'])->toBeTrue();

    $manual = app(OmnichannelShippedOrderPoster::class)->postOrder(
        $order,
        false,
        returnVerifySellBackfill: false,
        allowInstantPreShipManualOverride: true,
    );
    expect($manual['skipped'])->toBeFalse()
        ->and($manual['error'] ?? null)->not->toBe(OmnichannelPostSellEligibility::REJECT_SHIPPED_GATE);
});