<?php

use App\Jobs\PersistTikTokShopWebhookInboxJob;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceOrderReturn;
use App\Models\MarketplaceWarehouseSync;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelMarketplaceReturnWorkflow;
use App\Services\Marketplace\TikTokOrderReturnNotices;
use App\Services\PermissionGenerator;
use App\Services\TikTokShop\TikTokShopOAuthService;
use App\Services\TikTokShop\TikTokShopOpenApiService;

/** Get Order Detail for a returned order: still COMPLETED, nothing about the return status. */
class ReturnNoticesFakeTikTokApi extends TikTokShopOpenApiService
{
    public function getOrderDetail(
        string $orderId,
        ?string $shopCipher = null,
        ?string $shopRef = null,
        ?int $ariaWarehouseId = null,
    ): ?array {
        return ['code' => 0, 'data' => ['orders' => [[
            'id' => $orderId,
            'status' => 'COMPLETED',
            'line_items' => [[
                'seller_sku' => 'PATELLASUPPORT-02-BLACK',
                'product_id' => 'PROD-PATELLA',
                'sku_id' => 'SKU-PATELLA',
                'display_status' => 'COMPLETED',
                'sale_price' => '104880',
            ]],
        ]]]];
    }

    public function resolveShopCipherForOrderDetail(?string $shopCipher, ?string $shopRef, ?int $ariaWarehouseId = null): ?string
    {
        return 'CIPHER';
    }
}

const RETURN_NOTICE_ORDER = '587541035296589319';
const RETURN_NOTICE_RETURN = '4043393882956531207';

/**
 * A buyer returns a TikTok order after delivery. Case: order 587541035296589319 (sold 3 December, return
 * opened 7 December, refunded 9 December). TikTok kept the order COMPLETED and sent the webhook bodies
 * below, copied from production. The order must reach Returns "Menunggu verifikasi" from them, and the SELL
 * and the stock must stay as they are until Verify.
 */
beforeEach(function () {
    config([
        'marketplace.post_return.enabled' => true,
        'marketplace.post_return.dry_run' => false,
        'marketplace.post_return.require_physical_verify' => true,
        'marketplace.post_return.channels' => ['tiktok', 'tokopedia'],
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.channels' => ['tiktok'],
        'marketplace.post_sell.fetch_tiktok_lines_on_post' => false,
        'marketplace.webhook.unified_storage' => true,
        'tiktok_shop.driver' => 'mock',
        'tiktok_shop.enrich_commerce_platform' => false,
    ]);
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    $this->admin = User::factory()->create(['id' => 1]);

    $this->warehouse = Addrbook::factory()->warehouse()->create();
    $this->customer = Addrbook::factory()->customer()->create();
    $this->item = Item::factory()->create([
        'code' => 'PATELLASUPPORT-02-BLACK',
        'tiktok_shop_product_id' => 'PROD-PATELLA',
        'tiktok_shop_sku_id' => 'SKU-PATELLA',
        'price' => 104880,
    ]);
    WarehouseItem::create(['warehouse_id' => $this->warehouse->id, 'item_id' => $this->item->id, 'quantity' => 4, 'on_order' => 0]);

    // The order's invoice is expected with store 32327 today; its SELL was posted under store 18695.
    Jubeliosync::create([
        'warehouse_id' => $this->warehouse->id,
        'customer_id' => $this->customer->id,
        'jubelio_store_id' => 32327,
        'jubelio_store_name' => 'TikTok Online',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);
    seedNativeShopCustomerMapping(MarketplaceWarehouseSync::CHANNEL_TIKTOK, '9001', (int) $this->warehouse->id, (int) $this->customer->id);

    $this->sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'TT-'.RETURN_NOTICE_ORDER.'-18695',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $this->warehouse->id,
        'receiver_id' => $this->customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 104880),
    ]);

    $this->order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'commerce_platform' => 'TIKTOK_SHOP',
        'order_ref' => RETURN_NOTICE_ORDER,
        'shop_ref' => '9001',
        'order_status' => 'COMPLETED',
        'aria_warehouse_id' => $this->warehouse->id,
        'shipping_agent' => 'J&T Express',
        'tracking_number' => 'TSA-80004091206',
        'detail_enriched_at' => now()->subDays(20),
        'expected_sell_invoice' => 'TT-'.RETURN_NOTICE_ORDER.'-32327',
        'posted_transaction_id' => 0,
        'last_event_at' => now()->subDays(20),
        'first_received_at' => now()->subDays(25),
        'marketplace_ordered_at' => now()->subDays(25),
    ]);

    // The order's lines, as the SELL line prefetch stored them.
    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => RETURN_NOTICE_ORDER,
        'shop_ref' => '9001',
        'idempotency_key' => 'return-notice-lines',
        'received_at' => now()->subDays(25),
        'payload' => ['data' => [
            'order_id' => RETURN_NOTICE_ORDER,
            'line_items' => [[
                'seller_sku' => 'PATELLASUPPORT-02-BLACK',
                'quantity' => 1,
                'product_id' => 'PROD-PATELLA',
                'sku_id' => 'SKU-PATELLA',
            ]],
        ]],
    ]);

    app()->instance(TikTokShopOpenApiService::class, new ReturnNoticesFakeTikTokApi(app(TikTokShopOAuthService::class)));
});

/**
 * TikTok's type 12 webhook body as production received it.
 *
 * @return array<string, mixed>
 */
function returnNoticeBody(string $status, string $role, int $updateTime, string $type = 'RETURN_AND_REFUND'): array
{
    return [
        'type' => 12,
        'tts_notification_id' => uniqid('ret', true),
        'shop_id' => '9001',
        'timestamp' => $updateTime,
        'data' => [
            'order_id' => RETURN_NOTICE_ORDER,
            'return_id' => RETURN_NOTICE_RETURN,
            'return_role' => $role,
            'return_status' => $status,
            'return_type' => $type,
            'update_time' => $updateTime,
        ],
    ];
}

/**
 * The five type 12 notices of the case, in the order production received them. The last two carry the same
 * second, COMPLETE before SUCCESS.
 *
 * @return list<array<string, mixed>>
 */
function returnNoticeCaseBodies(): array
{
    return [
        returnNoticeBody('RETURN_OR_REFUND_REQUEST_PENDING', 'BUYER', 1796618059),
        returnNoticeBody('AWAITING_BUYER_SHIP', 'SELLER', 1796618060),
        returnNoticeBody('BUYER_SHIPPED_ITEM', 'BUYER', 1796637675),
        returnNoticeBody('RETURN_OR_REFUND_REQUEST_COMPLETE', 'SYSTEM', 1796807469),
        returnNoticeBody('RETURN_OR_REFUND_REQUEST_SUCCESS', 'SELLER', 1796807469),
    ];
}

/** @param  array<string, mixed>  $body */
function returnNoticeArrives(array $body): void
{
    app()->call([new PersistTikTokShopWebhookInboxJob($body), 'handle']);
}

/** The type 2 twin TikTok sends next to every return notice; Aria must not trip over it. */
function returnNoticeReverseTwinArrives(int $reverseStatus, int $updateTime): void
{
    returnNoticeArrives([
        'type' => 2,
        'tts_notification_id' => uniqid('rev', true),
        'shop_id' => '9001',
        'timestamp' => $updateTime,
        'data' => [
            'order_id' => RETURN_NOTICE_ORDER,
            'reverse_event_type' => 'ORDER_RETURN',
            'reverse_order_id' => RETURN_NOTICE_RETURN,
            'reverse_order_status' => $reverseStatus,
            'reverse_type' => 3,
            'reverse_user' => 1,
            'update_time' => $updateTime,
        ],
    ]);
}

function returnNoticeStoredReturn(): ?MarketplaceOrderReturn
{
    return MarketplaceOrderReturn::query()->where('return_ref', RETURN_NOTICE_RETURN)->first();
}

function returnNoticeStock(): float
{
    return (float) WarehouseItem::query()
        ->where('warehouse_id', test()->warehouse->id)
        ->where('item_id', test()->item->id)
        ->value('quantity');
}

/** @return list<int> ids of the orders in Returns, "Menunggu verifikasi" (the default tab) */
function returnNoticePendingIds(): array
{
    return app(OmnichannelMarketplaceReturnWorkflow::class)
        ->listQuery(['channel' => 'all', 'invoice' => '', 'order_ref' => null])
        ->pluck('id')
        ->all();
}

it('lists the order in Menunggu verifikasi as soon as the buyer opens a return', function () {
    expect(returnNoticePendingIds())->not->toContain($this->order->id);

    returnNoticeReverseTwinArrives(1, 1796618059);
    returnNoticeArrives(returnNoticeCaseBodies()[0]);

    $order = $this->order->fresh();
    expect(returnNoticePendingIds())->toContain($order->id)
        // The order itself is untouched: still completed, SELL and stock as they were.
        ->and($order->order_status)->toBe('COMPLETED')
        ->and(Transaction::query()->where('type', Transaction::TYPE_RETURN)->count())->toBe(0)
        ->and($this->sell->fresh())->not->toBeNull()
        ->and(returnNoticeStock())->toBe(4.0);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.returns.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-row-'.$order->id.'"', false)
        ->assertSee('Retur Tiktok: Pembeli minta retur, menunggu keputusan')
        ->assertSee('data-testid="omnichannel-returns-verify-'.$order->id.'"', false)
        // TikTok's own notice is the evidence: no "saya konfirmasi" override needed.
        ->assertDontSee('data-testid="omnichannel-returns-confirm-completed-'.$order->id.'"', false);
});

it('follows the return through to refunded and keeps the order listed until Verify', function () {
    foreach (returnNoticeCaseBodies() as $body) {
        returnNoticeArrives($body);
    }

    $return = returnNoticeStoredReturn();
    expect(MarketplaceOrderReturn::query()->count())->toBe(1)
        ->and($return->order_ref)->toBe(RETURN_NOTICE_ORDER)
        ->and($return->return_type)->toBe('RETURN_AND_REFUND')
        // Same second as SUCCESS, which arrived later: the further status stays.
        ->and($return->return_status)->toBe('RETURN_OR_REFUND_REQUEST_COMPLETE')
        ->and($return->marketplace_updated_at->getTimestamp())->toBe(1796807469)
        ->and(returnNoticePendingIds())->toContain($this->order->id)
        ->and(returnNoticeStock())->toBe(4.0);
});

it('ends at the same status when the notices arrive out of order', function () {
    foreach (array_reverse(returnNoticeCaseBodies()) as $body) {
        returnNoticeArrives($body);
    }

    expect(returnNoticeStoredReturn()->return_status)->toBe('RETURN_OR_REFUND_REQUEST_COMPLETE');
});

it('takes the order off the list when TikTok reports the return cancelled or rejected', function (string $closedStatus) {
    returnNoticeArrives(returnNoticeCaseBodies()[0]);
    returnNoticeArrives(returnNoticeCaseBodies()[1]);
    expect(returnNoticePendingIds())->toContain($this->order->id);

    returnNoticeArrives(returnNoticeBody($closedStatus, 'BUYER', 1796700000));

    expect(returnNoticePendingIds())->not->toContain($this->order->id)
        ->and(app(OmnichannelMarketplaceReturnWorkflow::class)->hasReturnSignal($this->order->fresh()))->toBeFalse();

    // Searching the order still shows what TikTok said.
    $this->actingAs($this->admin)
        ->get(route('omnichannel.returns.index', ['order_ref' => RETURN_NOTICE_ORDER]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-marketplace-return-'.$this->order->id.'"', false);
})->with(['RETURN_OR_REFUND_REQUEST_CANCEL', 'REFUND_OR_RETURN_REQUEST_REJECT']);

it('does not list a refund where the buyer keeps the goods', function () {
    returnNoticeArrives(returnNoticeBody('RETURN_OR_REFUND_REQUEST_COMPLETE', 'SYSTEM', 1796807469, 'REFUND'));

    expect(returnNoticeStoredReturn()->return_type)->toBe('REFUND')
        ->and(returnNoticePendingIds())->not->toContain($this->order->id)
        ->and(app(OmnichannelMarketplaceReturnWorkflow::class)->hasReturnSignal($this->order->fresh()))->toBeFalse();
});

it('posts the RETURN at Verify against the SELL that has another store number', function () {
    foreach (returnNoticeCaseBodies() as $body) {
        returnNoticeArrives($body);
    }

    $this->actingAs($this->admin)
        ->post(route('omnichannel.returns.verify', $this->order))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order = $this->order->fresh();
    $return = Transaction::query()->find((int) $order->posted_return_transaction_id);
    expect($order->return_verified_at)->not->toBeNull()
        ->and($return)->not->toBeNull()
        ->and((int) $return->type)->toBe(Transaction::TYPE_RETURN)
        ->and($return->invoice)->toBe('RT-TT-'.RETURN_NOTICE_ORDER.'-18695')
        ->and(returnNoticeStock())->toBe(5.0)
        ->and(returnNoticePendingIds())->not->toContain($order->id);
});

it('lets a skipped return be reopened with Batalkan skip', function () {
    foreach (returnNoticeCaseBodies() as $body) {
        returnNoticeArrives($body);
    }
    // Production, 16 December: someone clicked Skip while the parcel was still on its way.
    $this->order->forceFill(['return_dismissed_at' => now()->subDays(17), 'return_dismissed_by' => $this->admin->id])->save();
    expect(returnNoticePendingIds())->not->toContain($this->order->id);

    $this->actingAs($this->admin)
        ->from(route('omnichannel.returns.index'))
        ->post(route('omnichannel.returns.verify', $this->order))
        ->assertSessionHas('error', 'Return sudah di-skip.');

    $this->actingAs($this->admin)
        ->get(route('omnichannel.returns.index', ['order_ref' => RETURN_NOTICE_ORDER]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-undismiss-'.$this->order->id.'"', false);

    $this->actingAs($this->admin)
        ->post(route('omnichannel.returns.undismiss', $this->order))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order = $this->order->fresh();
    expect($order->return_dismissed_at)->toBeNull()
        ->and((int) $order->return_dismissed_by)->toBe(0)
        ->and(returnNoticePendingIds())->toContain($order->id)
        ->and(returnNoticeStock())->toBe(4.0);

    $this->actingAs($this->admin)
        ->post(route('omnichannel.returns.verify', $order))
        ->assertSessionHas('success');
    expect(returnNoticeStock())->toBe(5.0);
});

it('does not reopen a return that is already posted', function () {
    $this->order->forceFill(['posted_return_transaction_id' => 999, 'return_dismissed_at' => now()])->save();

    $this->actingAs($this->admin)
        ->from(route('omnichannel.returns.index'))
        ->post(route('omnichannel.returns.undismiss', $this->order))
        ->assertSessionHas('error', 'Return sudah diposting.');

    expect($this->order->fresh()->return_dismissed_at)->not->toBeNull();
});

/** Notices that arrived before this table existed: stored as webhook events only. */
function returnNoticeStoredBeforeDeploy(): void
{
    foreach (returnNoticeCaseBodies() as $i => $body) {
        MarketplaceWebhookEvent::query()->create([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            'order_ref' => RETURN_NOTICE_ORDER,
            'shop_ref' => '9001',
            'event_type' => '12',
            'idempotency_key' => 'return-notice-old-'.$i,
            'received_at' => now()->subDays(24)->addMinutes($i),
            'signature_ok' => true,
            'payload' => $body,
        ]);
    }
}

it('lists stored returns with omnichannel:tiktok-returns and stores them with --execute', function () {
    returnNoticeStoredBeforeDeploy();
    expect(returnNoticePendingIds())->not->toContain($this->order->id);

    $this->artisan('omnichannel:tiktok-returns')
        ->expectsOutputToContain('DRY RUN (belum disimpan) — retur: 1 · masuk Menunggu verifikasi: 1')
        ->assertSuccessful();
    expect(MarketplaceOrderReturn::query()->count())->toBe(0);

    $this->artisan('omnichannel:tiktok-returns', ['--execute' => true])
        ->expectsOutputToContain('EXECUTE (retur disimpan) — retur: 1 · masuk Menunggu verifikasi: 1')
        ->assertSuccessful();

    expect(returnNoticeStoredReturn()->return_status)->toBe('RETURN_OR_REFUND_REQUEST_COMPLETE')
        ->and(returnNoticePendingIds())->toContain($this->order->id)
        ->and(returnNoticeStock())->toBe(4.0);

    // A second run changes nothing.
    $this->artisan('omnichannel:tiktok-returns', ['--execute' => true])->assertSuccessful();
    expect(MarketplaceOrderReturn::query()->count())->toBe(1);
});

it('tells a skipped order apart in omnichannel:tiktok-returns', function () {
    returnNoticeStoredBeforeDeploy();
    $this->order->forceFill(['return_dismissed_at' => now()->subDays(17)])->save();

    $this->artisan('omnichannel:tiktok-returns', ['--order' => [RETURN_NOTICE_ORDER]])
        ->expectsOutputToContain('di-skip: 1')
        ->assertSuccessful();
});

it('reads the stored return notices again on Ambil data terbaru', function () {
    returnNoticeStoredBeforeDeploy();

    $this->actingAs($this->admin)
        ->post(route('omnichannel.tiktok.update', ['orderRef' => RETURN_NOTICE_ORDER]))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(returnNoticeStoredReturn()?->return_status)->toBe('RETURN_OR_REFUND_REQUEST_COMPLETE')
        ->and($this->order->fresh()->order_status)->toBe('COMPLETED')
        ->and(returnNoticePendingIds())->toContain($this->order->id);
});

it('shows the return on the order detail page', function () {
    returnNoticeArrives(returnNoticeCaseBodies()[0]);
    returnNoticeArrives(returnNoticeCaseBodies()[1]);
    returnNoticeArrives(returnNoticeCaseBodies()[2]);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.tiktok.show', ['orderRef' => RETURN_NOTICE_ORDER]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-order-marketplace-return"', false)
        ->assertSee('Barang sudah dikirim pembeli')
        ->assertSee('Menunggu verifikasi barang diterima')
        ->assertSee('data-testid="omnichannel-order-marketplace-return-link"', false);
});

it('ignores a return notice it cannot read', function () {
    $notices = app(TikTokOrderReturnNotices::class);

    expect($notices->recordFromWebhookPayload(['type' => 12, 'data' => ['order_id' => RETURN_NOTICE_ORDER]]))->toBeNull()
        ->and($notices->recordFromWebhookPayload(['type' => 1, 'data' => ['order_id' => RETURN_NOTICE_ORDER, 'return_id' => 'X']]))->toBeNull()
        ->and(MarketplaceOrderReturn::query()->count())->toBe(0);
});
