<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\Omnichannel;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderAwbDocumentState;
use App\Services\Marketplace\MarketplaceChannelOrderAwbPrintGuard;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceChannelOrderPostSellFlags;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowResolver;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOrderSellPostListState;
use App\Services\Marketplace\OmnichannelOrdersPageRefreshService;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher;
use App\Services\Marketplace\OmnichannelReadyToShipClearService;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;
use App\Services\PermissionGenerator;
use App\Services\TikTokShop\TikTokShopOAuthService;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');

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
        'database/migrations/2026_12_24_160000_add_workflow_status_columns_to_marketplace_channel_orders.php',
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

    if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
        MarketplaceOnOrderReservation::query()->create([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            'order_ref' => $orderRef,
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'qty' => 1,
        ]);
    }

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

// ari, 2027-01-02: "sell should not be blocked, unless if it's cancelled before leaving the warehouse".
it('marks order eligible from marketplace shipped alone, without scan or handoff', function (string $channel, string $status, array $extra) {
    $order = sellPostEligibilityFixture('PICKUP-'.$status, $channel, $status, $extra);

    assertSellPostEligible($order);
    // The fixture adds the order lines after the order: store the flags again, as the cron sweep does.
    app(OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order);
    expect($order->fresh()->workflow_status)->not->toBe(MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS)
        ->and($order->fresh()->error_status)->toBeNull()
        ->and((bool) $order->fresh()->post_sell_kpi_eligible)->toBeTrue();
})->with([
    'shopee shipped' => [MarketplaceWebhookRecorder::CHANNEL_SHOPEE, 'SHIPPED', ['shipping_agent' => 'JNE Express']],
    'shopee completed' => [MarketplaceWebhookRecorder::CHANNEL_SHOPEE, 'COMPLETED', []],
    'tiktok in transit' => [MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'IN_TRANSIT', []],
    'tokopedia delivered' => [MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'DELIVERED', ['commerce_platform' => 'TOKOPEDIA']],
]);

it('does not mark order eligible before it left: no scan, no handoff, not shipped at the marketplace', function (string $channel, string $status, array $extra) {
    $order = sellPostEligibilityFixture('WAITING-'.$status, $channel, $status, $extra);

    assertSellPostNotEligible($order);
})->with([
    'shopee label downloaded' => [MarketplaceWebhookRecorder::CHANNEL_SHOPEE, 'READY_TO_SHIP', ['awb_document_ready_at' => now(), 'awb_printed_at' => now()]],
    'shopee arranged' => [MarketplaceWebhookRecorder::CHANNEL_SHOPEE, 'PROCESSED', ['awb_document_ready_at' => now()]],
    'tiktok waiting for courier' => [MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'AWAITING_COLLECTION', ['awb_printed_at' => now()]],
]);

it('marks a scanned shopee order eligible without Unduh AWB in Aria', function () {
    $order = sellPostEligibilityFixture(
        'SCAN-NO-UNDUH',
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'READY_TO_SHIP',
        ['awb_document_ready_at' => now(), 'awb_scanned_at' => now()],
    );

    assertSellPostEligible($order);
    app(OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order);
    expect($order->fresh()->awb_printed_at)->toBeNull()
        ->and($order->fresh()->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::READY_TO_SHIP)
        ->and($order->fresh()->error_status)->toBeNull()
        ->and((bool) $order->fresh()->post_sell_kpi_eligible)->toBeTrue();
});

it('allows minta awb on a shipped row without awb, and the handoff path still works', function () {
    $opsUser = User::factory()->create();
    $order = sellPostEligibilityFixture(
        'PREMATURE-PICKUP',
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'SHIPPED',
        ['shipping_agent' => 'GoSend Instant'],
    );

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

it('unique case 1a: manual refresh sync downgrades premature shipped shopee when awb untouched', function () {
    $orderRef = 'UC1A-SHOPEE-DOWN';
    $order = sellPostEligibilityFixture($orderRef, MarketplaceWebhookRecorder::CHANNEL_SHOPEE, 'SHIPPED');

    MarketplaceOrderShadow::query()
        ->where('external_order_sn', $orderRef)
        ->update([
            'channel_status' => 'READY_TO_SHIP',
            'channel_payload' => [
                'response' => [
                    'order_list' => [
                        [
                            'order_sn' => $orderRef,
                            'order_status' => 'READY_TO_SHIP',
                        ],
                    ],
                ],
            ],
        ]);

    app(OmnichannelOrdersPageRefreshService::class)->syncPlatformOrderStatusFromStoredDetail($order->fresh());

    expect($order->fresh()->order_status)->toBe('READY_TO_SHIP');
});

it('unique case 1a: manual refresh sync downgrades premature in_transit tiktok when awb untouched', function () {
    $orderRef = 'UC1A-TT-DOWN';
    $order = sellPostEligibilityFixture($orderRef, MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'IN_TRANSIT');

    // TikTok's live Get Order Detail says the courier has not collected the parcel yet. A TikTok shadow
    // row is not a status source (it only keeps the status of the day the SELL lines were prefetched).
    config(['tiktok_shop.driver' => 'mock']);
    app()->instance(TikTokShopOpenApiService::class, new class(app(TikTokShopOAuthService::class)) extends TikTokShopOpenApiService
    {
        public function getOrderDetail(
            string $orderId,
            ?string $shopCipher = null,
            ?string $shopRef = null,
            ?int $ariaWarehouseId = null,
        ): ?array {
            return ['code' => 0, 'data' => ['orders' => [['id' => $orderId, 'status' => 'AWAITING_COLLECTION']]]];
        }

        public function resolveShopCipherForOrderDetail(?string $shopCipher, ?string $shopRef, ?int $ariaWarehouseId = null): ?string
        {
            return 'CIPHER';
        }
    });

    app(OmnichannelOrdersPageRefreshService::class)->refreshOne($order->fresh());

    expect($order->fresh()->order_status)->toBe('AWAITING_COLLECTION');
});

it('unique case 1a: order detail shows minta awb and handoff for premature pickup without awb', function (
    string $urlChannel,
    string $storageChannel,
    string $orderRef,
    string $status,
    array $extra,
) {
    $user = User::factory()->create();
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    sellPostEligibilityFixture($orderRef, $storageChannel, $status, $extra);

    $showRoute = match ($urlChannel) {
        'shopee' => route('omnichannel.shopee.show', $orderRef),
        'tiktok' => route('omnichannel.tiktok.show', $orderRef),
        'tokopedia' => route('omnichannel.tokopedia.show', $orderRef),
        default => null,
    };

    $html = $this->actingAs($user)->get($showRoute)->assertOk()->getContent();

    expect($html)->toContain('data-testid="omnichannel-order-detail-awb-request"')
        ->and($html)->toContain('data-testid="omnichannel-order-detail-update"')
        ->and($html)->toContain('data-testid="omnichannel-order-clear-ready-to-ship"')
        ->and($html)->toContain('Minta AWB');
})->with([
    'shopee' => [
        'shopee',
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'UC1A-SHOPEE-UI',
        'SHIPPED',
        [],
    ],
    'tiktok' => [
        'tiktok',
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'UC1A-TT-UI',
        'IN_TRANSIT',
        [],
    ],
    'tokopedia' => [
        'tokopedia',
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'UC1A-TP-UI',
        'IN_TRANSIT',
        ['commerce_platform' => 'TOKOPEDIA'],
    ],
]);

it('unique case 1a: detail unduh awb after live pre-pickup status does not make instant order eligible', function () {
    $user = User::factory()->create();
    $orderRef = 'UC1A-UNDUH-NOELIG';
    $order = sellPostEligibilityFixture($orderRef, MarketplaceWebhookRecorder::CHANNEL_SHOPEE, 'READY_TO_SHIP', [
        'shipping_agent' => 'Shopee Instant',
        'ops_bucket_code' => MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP,
        'awb_document_requested_at' => now(),
        'awb_document_ready_at' => now(),
    ]);

    assertSellPostNotEligible($order);

    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $html = $this->actingAs($user)
        ->get(route('omnichannel.shopee.show', $orderRef))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('data-testid="omnichannel-order-detail-awb-download"');

    app(MarketplaceChannelOrderAwbPrintGuard::class)->recordSuccessfulPrints(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        [$orderRef],
        $user,
    );
    app(OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order->fresh());

    assertSellPostNotEligible($order->fresh());
});

it('unique case 1b: sudah diserahkan kurir on detail makes unprocessed premature pickup eligible', function (
    string $urlChannel,
    string $storageChannel,
    string $orderRef,
    string $status,
    array $extra,
) {
    $user = User::factory()->create();
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $order = sellPostEligibilityFixture($orderRef, $storageChannel, $status, array_merge([
        'shipping_agent' => 'GoSend Instant',
        'ops_bucket_code' => MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT,
    ], $extra));

    expect($order->ready_to_ship_cleared_at)->toBeNull();

    $this->actingAs($user)
        ->post(route('omnichannel.orders.clear-ready-to-ship', [
            'channel' => $urlChannel,
            'orderRef' => $orderRef,
        ]))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    expect($order->ready_to_ship_cleared_at)->not->toBeNull();

    assertSellPostEligible($order);
})->with([
    'shopee' => [
        'shopee',
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'UC1B-SHOPEE',
        'SHIPPED',
        [],
    ],
    'tiktok' => [
        'tiktok',
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'UC1B-TT',
        'IN_TRANSIT',
        [],
    ],
    'tokopedia' => [
        'tokopedia',
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'UC1B-TP',
        'IN_TRANSIT',
        ['commerce_platform' => 'TOKOPEDIA'],
    ],
]);

it('marks order eligible in siap kirim after awb print and mobile scan while marketplace still pre-ship', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at')) {
        $this->markTestSkipped('awb_scanned_at column missing');
    }

    $order = sellPostEligibilityFixture(
        'SCAN-PRESHIP',
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'READY_TO_SHIP',
        ['awb_printed_at' => now(), 'awb_scanned_at' => now()],
    );

    app(OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order->fresh());

    expect(app(MarketplaceChannelOrderWorkflowResolver::class)->resolveWorkflowStatus($order->fresh()))
        ->toBe(MarketplaceChannelOrderWorkflowStatus::READY_TO_SHIP);
    assertSellPostEligible($order->fresh());
});

it('moves workflow out of siap kirim after native sell is posted', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'workflow_status')) {
        $this->markTestSkipped('workflow_status column missing');
    }

    $order = sellPostEligibilityFixture(
        'POST-MOVE-WF',
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'READY_TO_SHIP',
        [
            'awb_printed_at' => now(),
            'awb_scanned_at' => now(),
            'posted_transaction_id' => 0,
        ],
    );

    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'invoice' => $order->expected_sell_invoice,
    ]);
    $order->update(['posted_transaction_id' => $txn->id, 'native_marketplace_posted' => true]);
    app(OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order->fresh());

    expect($order->fresh()->workflow_status)
        ->toBe(MarketplaceChannelOrderWorkflowStatus::IN_TRANSIT);
});

it('classifies historical shipped outside window as in transit not siap proses', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'workflow_status')) {
        $this->markTestSkipped('workflow_status column missing');
    }

    $order = sellPostEligibilityFixture(
        'HIST-SHIPPED',
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'SHIPPED',
        [
            'marketplace_ordered_at' => now()->subDays(60),
            'last_event_at' => now()->subDays(60),
            'first_received_at' => now()->subDays(60),
        ],
    );

    app(OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order->fresh());

    expect($order->fresh()->workflow_status)
        ->toBe(MarketplaceChannelOrderWorkflowStatus::IN_TRANSIT);
});
