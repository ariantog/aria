<?php

use App\Jobs\PersistTikTokShopWebhookInboxJob;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus;
use App\Services\Marketplace\OmnichannelPostSellLinePrefetcher;
use App\Services\PermissionGenerator;
use App\Services\TikTokShop\TikTokShopOAuthService;
use App\Services\TikTokShop\TikTokShopOpenApiService;

/** TikTok's Get Order Detail as the live API answers it: the order status is named `status`. */
class RefreshLiveStatusFakeTikTokApi extends TikTokShopOpenApiService
{
    public string $status = 'IN_TRANSIT';

    public string $statusKey = 'status';

    public function getOrderDetail(
        string $orderId,
        ?string $shopCipher = null,
        ?string $shopRef = null,
        ?int $ariaWarehouseId = null,
    ): ?array {
        return ['code' => 0, 'data' => ['orders' => [[
            'id' => $orderId,
            $this->statusKey => $this->status,
            'line_items' => [[
                'seller_sku' => 'LIVESTATUS-SKU',
                'product_id' => 'PROD-1',
                'sku_id' => 'SKU-1',
                'display_status' => $this->status,
                'sale_price' => '50000',
            ]],
        ]]]];
    }

    public function resolveShopCipherForOrderDetail(?string $shopCipher, ?string $shopRef, ?int $ariaWarehouseId = null): ?string
    {
        return 'CIPHER';
    }
}

/**
 * "Ambil data terbaru" on a TikTok order that was never printed in Aria (no Minta AWB, no Unduh). Case:
 * order 587541035296589319, COMPLETED at TikTok on 9 December, its SELL line prefetch stored on 3 December
 * while IN_TRANSIT. The refresh must show what TikTok says now, never the status saved with the prefetch.
 */
beforeEach(function () {
    config([
        'marketplace.on_order.enabled' => true,
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
        'marketplace.webhook.unified_storage' => true,
        'tiktok_shop.driver' => 'mock',
        'tiktok_shop.enrich_commerce_platform' => false,
    ]);
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    $this->admin = User::factory()->create();

    $this->warehouse = Addrbook::factory()->warehouse()->create();
    $this->customer = Addrbook::factory()->customer()->create();
    $this->item = Item::factory()->create([
        'code' => 'LIVESTATUS-SKU',
        'price' => 50000,
        'qty' => 10,
        'tiktok_shop_product_id' => 'PROD-1',
        'tiktok_shop_sku_id' => 'SKU-1',
    ]);
    WarehouseItem::create(['warehouse_id' => $this->warehouse->id, 'item_id' => $this->item->id, 'quantity' => 10, 'on_order' => 0]);
    seedNativeShopCustomerMapping(MarketplaceWarehouseSync::CHANNEL_TIKTOK, '9001', (int) $this->warehouse->id, (int) $this->customer->id);

    $this->tiktok = new RefreshLiveStatusFakeTikTokApi(app(TikTokShopOAuthService::class));
    app()->instance(TikTokShopOpenApiService::class, $this->tiktok);
});

function liveStatusPush(string $status): void
{
    test()->tiktok->status = $status;
    test()->travel(1)->minutes();
    app()->call([new PersistTikTokShopWebhookInboxJob([
        'type' => 1,
        'tts_notification_id' => uniqid('n', true),
        'shop_id' => '9001',
        'timestamp' => now()->timestamp,
        'data' => ['order_id' => 'LIVESTATUSREF', 'order_status' => $status, 'update_time' => now()->timestamp],
    ]), 'handle']);
}

function liveStatusOrder(): MarketplaceChannelOrder
{
    return MarketplaceChannelOrder::query()->where('order_ref', 'LIVESTATUSREF')->firstOrFail();
}

/** Order arrives and ships without any AWB step in Aria; the cron prefetches its SELL lines while IN_TRANSIT. */
function liveStatusShippedOutsideAria(bool $complete = true): void
{
    liveStatusPush('AWAITING_SHIPMENT');
    liveStatusOrder()->forceFill(['aria_warehouse_id' => test()->warehouse->id, 'marketplace_ordered_at' => now()->subHour()])->save();
    liveStatusPush('IN_TRANSIT');
    expect(app(OmnichannelPostSellLinePrefetcher::class)->prefetchOrder(liveStatusOrder())['warmed'])->toBeTrue();
    if ($complete) {
        // Nothing left to enrich, so a later push is stored as it comes.
        liveStatusOrder()->forceFill([
            'commerce_platform' => 'TIKTOK_SHOP',
            'shipping_agent' => 'J&T Express',
            'tracking_number' => 'TSA-80004091206',
            'detail_enriched_at' => now(),
        ])->save();
    }

    expect(MarketplaceOrderShadow::forOrder('tiktok', 'LIVESTATUSREF')?->channel_status)->toBe('IN_TRANSIT');
}

function liveStatusRefresh(): void
{
    test()->actingAs(test()->admin)
        ->post(route('omnichannel.tiktok.update', ['orderRef' => 'LIVESTATUSREF']))
        ->assertRedirect()
        ->assertSessionHas('success');
}

it('keeps a completed TikTok order completed on Ambil data terbaru', function () {
    liveStatusShippedOutsideAria();
    liveStatusPush('COMPLETED');
    expect(liveStatusOrder()->order_status)->toBe('COMPLETED');

    liveStatusRefresh();
    liveStatusRefresh();

    $order = liveStatusOrder();
    expect($order->order_status)->toBe('COMPLETED')
        // A completed order gets no AWB stamps from the refresh.
        ->and($order->awb_document_requested_at)->toBeNull()
        ->and($order->awb_document_ready_at)->toBeNull();
});

it('takes the status TikTok answers with on Ambil data terbaru', function (string $statusKey) {
    $this->tiktok->statusKey = $statusKey;
    liveStatusShippedOutsideAria();
    // The COMPLETED push never reached Aria: the order row still says IN_TRANSIT.
    $this->tiktok->status = 'COMPLETED';

    liveStatusRefresh();

    $order = liveStatusOrder();
    expect($order->order_status)->toBe('COMPLETED')
        ->and($order->awb_document_ready_at)->toBeNull();
})->with(['status', 'order_status']);

it('repairs an order that an earlier refresh had set back and stamped', function () {
    liveStatusShippedOutsideAria();
    // What two clicks left behind before the fix: the prefetch-day status plus AWB stamps.
    liveStatusOrder()->forceFill(['awb_document_requested_at' => now(), 'awb_document_ready_at' => now()])->save();
    $this->tiktok->status = 'COMPLETED';

    liveStatusRefresh();

    expect(liveStatusOrder()->order_status)->toBe('COMPLETED');
});

it('keeps the pushed status when the order still needs enriching', function () {
    liveStatusShippedOutsideAria(complete: false);

    liveStatusPush('COMPLETED');

    expect(liveStatusOrder()->order_status)->toBe('COMPLETED');
});

/**
 * ari, 2027-01-02: orders 587454985465398280 and 587405823690508244 (Tokopedia, 26 and 29 November) stayed
 * UNPAID with "Stok kurang", TikTok had cancelled them and the cancel push never arrived.
 */
it('closes an old unpaid order that TikTok cancelled, on Ambil data terbaru', function (int $stock) {
    WarehouseItem::query()->where('item_id', $this->item->id)->update(['quantity' => $stock]);
    liveStatusPush('UNPAID');
    liveStatusOrder()->forceFill(['aria_warehouse_id' => $this->warehouse->id, 'commerce_platform' => 'TOKOPEDIA'])->save();
    liveStatusPush('UNPAID');
    liveStatusOrder()->forceFill([
        'marketplace_ordered_at' => now()->subDays(34), 'first_received_at' => now()->subDays(34), 'last_event_at' => now()->subDays(34),
    ])->save();
    $reserved = MarketplaceOnOrderReservation::query()->where('order_ref', 'LIVESTATUSREF')->count();
    $errorTab = fn (): array => collect($this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', ['ops_bucket' => 'error']))
        ->assertOk()->viewData('rows')->items())->pluck('order_ref')->all();
    expect($reserved)->toBe(1)
        ->and($errorTab())->toBe($stock > 0 ? [] : ['LIVESTATUSREF']);

    $this->tiktok->status = 'CANCELLED';
    $this->actingAs($this->admin)
        ->post(route('omnichannel.tokopedia.update', ['orderRef' => 'LIVESTATUSREF']))
        ->assertSessionHas('success');

    $order = liveStatusOrder();
    $row = WarehouseItem::query()->where('item_id', $this->item->id)->sole();
    expect($order->order_status)->toBe('CANCELLED')
        ->and($order->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::CANCELLED)
        ->and($order->error_status)->toBeNull()
        ->and($errorTab())->toBe([])
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', 'LIVESTATUSREF')->count())->toBe(0)
        ->and([(float) $row->quantity, (float) $row->on_order])->toBe([(float) $stock, 0.0]);
})->with(['short on stock' => 0, 'stock reserved' => 10]);
