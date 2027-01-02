<?php

use App\Jobs\PersistTikTokShopWebhookInboxJob;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowResolver;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus;
use App\Services\Marketplace\MarketplaceOnOrderLedgerSync;
use App\Services\Marketplace\OmnichannelAwbScanService;
use App\Services\Marketplace\OmnichannelBuyerCancellationResponseService;
use App\Services\PermissionGenerator;
use App\Services\TikTokShop\TikTokShopOAuthService;
use App\Services\TikTokShop\TikTokShopOpenApiService;

/** TikTok's answers to Get Order Detail and to Terima / Tolak, as the test sets them. */
class CancelRequestFakeTikTokApi extends TikTokShopOpenApiService
{
    public string $status = 'AWAITING_COLLECTION';

    public bool $requested = false;

    public bool $unreachable = false;

    public function getOrderDetail(
        string $orderId,
        ?string $shopCipher = null,
        ?string $shopRef = null,
        ?int $ariaWarehouseId = null,
    ): ?array {
        if ($this->unreachable) {
            throw new RuntimeException('TikTok unreachable');
        }

        return ['code' => 0, 'data' => ['orders' => [[
            'id' => $orderId,
            'status' => $this->status,
            'is_buyer_request_cancel' => $this->requested,
        ]]]];
    }

    public function resolveShopCipherForOrderDetail(?string $shopCipher, ?string $shopRef, ?int $ariaWarehouseId = null): ?string
    {
        return 'CIPHER';
    }

    public function approveBuyerCancellation(string $shopCipher, string $cancellationId): bool
    {
        $this->status = 'CANCELLED';
        $this->requested = false;

        return true;
    }

    public function rejectBuyerCancellation(string $shopCipher, string $cancellationId, string $rejectReason): bool
    {
        $this->requested = false;

        return true;
    }
}

/**
 * A buyer asks to cancel while the parcel is still in the gudang. The request must reach Request Batal with
 * Terima and Tolak whatever the SELL state, and the parcel must not be scanned out meanwhile.
 * Shelf starts at 10, the order is for 1. Pushes run through the real webhook job.
 */
beforeEach(function () {
    config([
        'marketplace.on_order.enabled' => true,
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
        'marketplace.post_return.enabled' => false,
        'marketplace.webhook.unified_storage' => true,
        'tiktok_shop.driver' => 'mock',
        'tiktok_shop.enrich_commerce_platform' => false,
    ]);
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    $this->admin = User::factory()->create();
    $this->user = User::factory()->create();
    $this->user->givePermissionTo('omnichannel-orders');

    $this->warehouse = Addrbook::factory()->warehouse()->create();
    $this->customer = Addrbook::factory()->customer()->create();
    $this->item = Item::factory()->create([
        'code' => 'CANCELREQ-SKU',
        'price' => 50000,
        'qty' => 10,
        'tiktok_shop_product_id' => 'PROD-1',
        'tiktok_shop_sku_id' => 'SKU-1',
    ]);
    WarehouseItem::create(['warehouse_id' => $this->warehouse->id, 'item_id' => $this->item->id, 'quantity' => 10, 'on_order' => 0]);
    seedNativeShopCustomerMapping(MarketplaceWarehouseSync::CHANNEL_TIKTOK, '9001', (int) $this->warehouse->id, (int) $this->customer->id);
});

function cancelReqPush(string $status): void
{
    test()->travel(1)->minutes();
    app()->call([new PersistTikTokShopWebhookInboxJob([
        'type' => 1,
        'tts_notification_id' => uniqid('n', true),
        'shop_id' => '9001',
        'timestamp' => now()->timestamp,
        'data' => ['order_id' => 'CANCELREQREF', 'order_status' => $status, 'update_time' => now()->timestamp],
    ]), 'handle']);
}

/** TikTok's cancellation webhook (type 11). It carries no order status, so Aria reads the order detail. */
function cancelReqCancellationWebhook(): void
{
    test()->travel(1)->minutes();
    app()->call([new PersistTikTokShopWebhookInboxJob([
        'type' => 11,
        'tts_notification_id' => uniqid('n', true),
        'shop_id' => '9001',
        'timestamp' => now()->timestamp,
        'data' => [
            'order_id' => 'CANCELREQREF',
            'cancellations_role' => 'BUYER',
            'cancel_id' => 'CANCEL-777',
            'create_time' => now()->timestamp,
        ],
    ]), 'handle']);
}

function cancelReqTikTok(): CancelRequestFakeTikTokApi
{
    if (! app()->bound('cancel-request-fake-tiktok')) {
        $fake = new CancelRequestFakeTikTokApi(app(TikTokShopOAuthService::class));
        app()->instance('cancel-request-fake-tiktok', $fake);
        app()->instance(TikTokShopOpenApiService::class, $fake);
    }

    return app('cancel-request-fake-tiktok');
}

/** The buyer asks to cancel at TikTok, and TikTok tells Aria with its cancellation webhook. */
function cancelReqBuyerAsks(): void
{
    cancelReqTikTok()->requested = true;
    cancelReqCancellationWebhook();
}

function cancelReqOrder(): MarketplaceChannelOrder
{
    return MarketplaceChannelOrder::query()->where('order_ref', 'CANCELREQREF')->firstOrFail();
}

/** Order arrived, its unit reserved, AWB printed. */
function cancelReqPrintedOrder(): void
{
    $test = test();
    cancelReqPush('AWAITING_SHIPMENT');
    MarketplaceOrderShadow::query()->updateOrCreate(
        ['channel' => 'tiktok', 'external_order_sn' => 'CANCELREQREF'],
        [
            'shop_id' => 9001,
            'channel_status' => 'AWAITING_SHIPMENT',
            'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
            'line_summary' => ['lines' => [[
                'sku' => 'CANCELREQ-SKU',
                'qty' => 1,
                'amount' => 50000,
                'tiktok_shop_product_id' => 'PROD-1',
                'tiktok_shop_sku_id' => 'SKU-1',
            ]]],
            'last_event_at' => now(),
        ],
    );
    cancelReqOrder()->forceFill(['aria_warehouse_id' => $test->warehouse->id, 'marketplace_ordered_at' => now()->subHour()])->save();
    MarketplaceOnOrderReservation::query()->create([
        'channel' => 'tiktok',
        'order_ref' => 'CANCELREQREF',
        'warehouse_id' => $test->warehouse->id,
        'item_id' => $test->item->id,
        'qty' => 1,
    ]);
    app(MarketplaceOnOrderLedgerSync::class)->syncPair((int) $test->warehouse->id, (int) $test->item->id);
    cancelReqPush('AWAITING_COLLECTION');
    cancelReqOrder()->forceFill(['awb_document_ready_at' => now(), 'awb_printed_at' => now()])->save();
}

function cancelReqScan(string $barcode = 'CANCELREQREF'): \Illuminate\Testing\TestResponse
{
    $test = test();

    return $test->actingAs($test->user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan', [
        'warehouse_id' => $test->warehouse->id,
        'barcodes' => [$barcode],
    ]);
}

/** @return array{0: float, 1: float, 2: int, 3: int} quantity, on_order, number of SELL, number of RETURN */
function cancelReqStock(): array
{
    $row = WarehouseItem::query()->where('item_id', test()->item->id)->firstOrFail();

    return [
        (float) $row->quantity,
        (float) $row->on_order,
        Transaction::query()->where('type', Transaction::TYPE_SELL)->count(),
        Transaction::query()->where('type', Transaction::TYPE_RETURN)->count(),
    ];
}

function cancelReqCron(): void
{
    test()->artisan('omnichannel:post-shipped-orders')->assertSuccessful();
}

function cancelReqTab(string $bucket): \Illuminate\Testing\TestResponse
{
    $test = test();

    return $test->actingAs($test->admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'ops_bucket' => $bucket]))
        ->assertOk();
}

function cancelReqBadge(string $bucket): int
{
    return (int) (app(MarketplaceChannelOrderOpsBucket::class)
        ->aggregateBucketCounts(MarketplaceChannelOrder::query())[$bucket] ?? 0);
}

it('lists a TikTok cancel request in Request Batal with Terima and Tolak, also after the SELL is posted', function (bool $sellPosted) {
    cancelReqPrintedOrder();
    if ($sellPosted) {
        cancelReqScan()->assertJsonCount(1, 'created');
        cancelReqCron();
        expect(cancelReqStock())->toBe([9.0, 0.0, 1, 0]);
    }

    cancelReqBuyerAsks();

    $order = cancelReqOrder();
    expect($order->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL)
        ->and($order->ops_bucket_code)->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL)
        ->and(app(OmnichannelBuyerCancellationResponseService::class)->qualifies($order))->toBeTrue()
        ->and(cancelReqBadge(MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL))->toBe(1)
        ->and(cancelReqBadge(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED))->toBe(0)
        ->and(cancelReqBadge(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP))->toBe(0);

    $tab = cancelReqTab('request_cancel')
        ->assertSee('CANCELREQREF', false)
        ->assertSee('data-testid="omnichannel-accept-buyer-cancel-'.$order->id.'"', false)
        ->assertSee('data-testid="omnichannel-reject-buyer-cancel-'.$order->id.'"', false);
    // The number on the Request Batal pill.
    expect($tab->viewData('workflowBadgeCounts')[MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL])->toBe(1);
    cancelReqTab('unprocessed')->assertDontSee('CANCELREQREF', false);
    cancelReqTab('ready_to_ship')->assertDontSee('CANCELREQREF', false);
})->with([
    'no SELL yet' => [false],
    'SELL posted' => [true],
]);

it('takes the request away again once TikTok says it is closed', function () {
    cancelReqPrintedOrder();
    cancelReqScan();
    cancelReqCron();
    cancelReqBuyerAsks();
    expect(cancelReqOrder()->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL);

    // Rejected in Seller Center, or withdrawn by the buyer: TikTok sends the cancellation webhook again.
    cancelReqTikTok()->requested = false;
    cancelReqCancellationWebhook();

    $order = cancelReqOrder();
    expect($order->workflow_status)->not->toBe(MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL)
        ->and($order->ops_bucket_code)->not->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL)
        ->and(app(OmnichannelBuyerCancellationResponseService::class)->qualifies($order))->toBeFalse()
        ->and(cancelReqStock())->toBe([9.0, 0.0, 1, 0]);
    cancelReqTab('request_cancel')->assertDontSee('CANCELREQREF', false);

    // A second request on the same order shows again.
    cancelReqBuyerAsks();
    expect(cancelReqOrder()->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL);
});

it('keeps the order as it is when TikTok cannot be read on the cancellation webhook', function () {
    cancelReqPrintedOrder();
    $before = cancelReqOrder()->workflow_status;

    cancelReqTikTok()->unreachable = true;
    cancelReqCancellationWebhook();

    expect(cancelReqOrder()->workflow_status)->toBe($before)
        ->and(cancelReqStock())->toBe([9.0, 1.0, 0, 0]);
});

it('gives the unit back with a RETURN when the request on a posted SELL is accepted', function () {
    cancelReqPrintedOrder();
    cancelReqScan();
    cancelReqCron();
    cancelReqBuyerAsks();

    $this->actingAs($this->admin)
        ->post(route('omnichannel.orders.accept-buyer-cancellation', ['channel' => 'tiktok', 'orderRef' => 'CANCELREQREF']))
        ->assertRedirect();

    $order = cancelReqOrder();
    expect(MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status))->toBe('CANCELLED')
        ->and($order->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::CANCELLED)
        ->and((int) $order->posted_return_transaction_id)->toBeGreaterThan(0)
        ->and(cancelReqStock())->toBe([10.0, 0.0, 1, 1]);
    cancelReqTab('request_cancel')->assertDontSee('CANCELREQREF', false);
});

it('keeps the SELL and the parcel in the flow when the request is rejected', function () {
    cancelReqPrintedOrder();
    cancelReqScan();
    cancelReqCron();
    cancelReqBuyerAsks();

    $this->actingAs($this->admin)
        ->post(route('omnichannel.orders.reject-buyer-cancellation', ['channel' => 'tiktok', 'orderRef' => 'CANCELREQREF']))
        ->assertRedirect();

    $order = cancelReqOrder();
    expect($order->workflow_status)->not->toBe(MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL)
        ->and(app(OmnichannelBuyerCancellationResponseService::class)->qualifies($order))->toBeFalse()
        ->and(cancelReqStock())->toBe([9.0, 0.0, 1, 0]);
});

it('refuses the scan while a TikTok request is open and accepts it once the request is gone', function () {
    cancelReqPrintedOrder();
    cancelReqBuyerAsks();

    cancelReqScan()
        ->assertJsonCount(0, 'created')
        ->assertJsonPath('skipped.0.reason', OmnichannelAwbScanService::REASON_CANCEL_REQUESTED);
    expect(cancelReqOrder()->awb_scanned_at)->toBeNull();

    // TikTok cannot be asked: the parcel stays.
    cancelReqTikTok()->unreachable = true;
    cancelReqScan()->assertJsonPath('skipped.0.reason', OmnichannelAwbScanService::REASON_CANCEL_REQUESTED);

    // The request was closed at TikTok and no webhook told Aria: the scan asks TikTok itself.
    cancelReqTikTok()->unreachable = false;
    cancelReqTikTok()->requested = false;
    cancelReqScan()->assertJsonCount(1, 'created');
    expect(cancelReqOrder()->awb_scanned_at)->not->toBeNull();
});

it('tells the packer the order is cancelled when TikTok accepted the request meanwhile', function () {
    cancelReqPrintedOrder();
    cancelReqBuyerAsks();

    cancelReqTikTok()->status = 'CANCELLED';
    cancelReqScan()
        ->assertJsonCount(0, 'created')
        ->assertJsonPath('skipped.0.reason', OmnichannelAwbScanService::REASON_CANCELLED);
    expect(cancelReqOrder()->awb_scanned_at)->toBeNull()
        ->and(cancelReqStock())->toBe([10.0, 0.0, 0, 0]);
});

it('ignores an old request flag once the TikTok parcel is on its way with a posted SELL', function () {
    cancelReqPrintedOrder();
    cancelReqScan();
    cancelReqCron();
    cancelReqBuyerAsks();
    cancelReqPush('IN_TRANSIT');

    $order = cancelReqOrder();
    expect($order->workflow_status)->not->toBe(MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL)
        ->and(app(OmnichannelBuyerCancellationResponseService::class)->qualifies($order))->toBeFalse();
    cancelReqTab('request_cancel')->assertDontSee('CANCELREQREF', false);
});

it('refuses the scan and "Lewati scan" on a Shopee order in IN_CANCEL', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => '261231CANCELREQ',
        'shop_ref' => '90001',
        'order_status' => 'IN_CANCEL',
        'aria_warehouse_id' => $this->warehouse->id,
        'awb_document_requested_at' => now()->subHours(2),
        'awb_printed_at' => now()->subHour(),
        'tracking_number' => 'SPX-CANCELREQ-1',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    cancelReqScan('SPX-CANCELREQ-1')
        ->assertJsonCount(0, 'created')
        ->assertJsonPath('skipped.0.reason', OmnichannelAwbScanService::REASON_CANCEL_REQUESTED);

    expect(fn () => app(OmnichannelAwbScanService::class)->markScannedWithoutBarcode($this->admin, $order->fresh()))
        ->toThrow(InvalidArgumentException::class, OmnichannelAwbScanService::REASON_CANCEL_REQUESTED);
    expect($order->fresh()->awb_scanned_at)->toBeNull();
});

it('shows a Shopee request in Request Batal with Terima and Tolak after the SELL is posted', function () {
    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-261231CANCELPOSTED',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $this->warehouse->id,
        'receiver_id' => $this->customer->id,
    ]);
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => '261231CANCELPOSTED',
        'shop_ref' => '90001',
        'order_status' => 'IN_CANCEL',
        'aria_warehouse_id' => $this->warehouse->id,
        'awb_document_requested_at' => now()->subHours(3),
        'awb_printed_at' => now()->subHours(2),
        'awb_scanned_at' => now()->subHour(),
        'expected_sell_invoice' => 'SP-261231CANCELPOSTED',
        'posted_transaction_id' => $sell->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);
    app(MarketplaceChannelOrderWorkflowResolver::class)->refreshOrder($order->fresh());

    $order->refresh();
    expect($order->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL)
        ->and($order->ops_bucket_code)->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL)
        ->and(app(OmnichannelBuyerCancellationResponseService::class)->qualifies($order))->toBeTrue()
        ->and(cancelReqBadge(MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL))->toBe(1);

    $tab = cancelReqTab('request_cancel')
        ->assertSee('261231CANCELPOSTED', false)
        ->assertSee('data-testid="omnichannel-accept-buyer-cancel-'.$order->id.'"', false);
    expect($tab->viewData('workflowBadgeCounts')[MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL])->toBe(1);
    cancelReqTab('shipping')->assertDontSee('261231CANCELPOSTED', false);
});
