<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceWarehouseSync;
use App\Models\TiktokShopSync;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceOnOrderLedgerSync;
use App\Services\Marketplace\OmnichannelOnOrderMissingReservationRepair;
use App\Services\TikTokShop\TikTokShopOAuthService;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use App\Services\TikTokShop\TikTokShopWebhookSignatureVerifier;

/*
 * TikTok Shop and Tokopedia side of OmnichannelLostPushSafetyNetTest: the paid order recheck and the
 * missing reservation repair are the same code for both channels.
 */

/** TikTok's Get Order Detail answer, as the test sets it. One line item per unit, as TikTok sends it. */
class LostPushFakeTikTokApi extends TikTokShopOpenApiService
{
    public string $status = 'AWAITING_SHIPMENT';

    public string $platform = 'TIKTOK_SHOP';

    public int $calls = 0;

    public function getOrderDetail(
        string $orderId,
        ?string $shopCipher = null,
        ?string $shopRef = null,
        ?int $ariaWarehouseId = null,
    ): ?array {
        $this->calls++;

        $lines = [];
        for ($i = 0; $i < 2; $i++) {
            $lines[] = ['id' => 'A-'.$i, 'product_id' => 'P-A', 'sku_id' => 'S-A', 'seller_sku' => 'SKU-A', 'sale_price' => '50000'];
        }

        return ['code' => 0, 'data' => ['orders' => [[
            'id' => $orderId,
            'status' => $this->status,
            'commerce_platform' => $this->platform,
            'shipping_provider' => 'J&T Express',
            'line_items' => $lines,
        ]]]];
    }

    public function resolveShopCipherForOrderDetail(?string $shopCipher, ?string $shopRef, ?int $ariaWarehouseId = null): ?string
    {
        return 'CIPHER';
    }

    public function isMock(): bool
    {
        return true;
    }
}

beforeEach(function () {
    config([
        'tiktok_shop.app_key' => 'abcdef',
        'tiktok_shop.app_secret' => '123',
        'tiktok_shop.webhook.enabled' => true,
        'tiktok_shop.webhook.verify_signature' => true,
        'tiktok_shop.webhook.store_inbox' => true,
        'tiktok_shop.driver' => 'mock',
        'tiktok_shop.enrich_commerce_platform' => true,
        'marketplace.webhook.unified_storage' => true,
        'marketplace.on_order.enabled' => true,
    ]);

    $this->warehouse = Addrbook::factory()->warehouse()->create();
    $this->customer = Addrbook::factory()->customer()->create();
    TiktokShopSync::create([
        'shop_ref' => '9001',
        'shop_cipher' => 'CIPHER',
        'shop_name' => 'Test',
        'warehouse_id' => $this->warehouse->id,
    ]);
    seedNativeShopCustomerMapping(MarketplaceWarehouseSync::CHANNEL_TIKTOK, '9001', (int) $this->warehouse->id, (int) $this->customer->id);

    $this->a = Item::factory()->create(['code' => 'SKU-A', 'tiktok_shop_product_id' => 'P-A', 'tiktok_shop_sku_id' => 'S-A']);
    WarehouseItem::create(['warehouse_id' => $this->warehouse->id, 'item_id' => $this->a->id, 'quantity' => 10, 'on_order' => 0]);

    $this->api = new LostPushFakeTikTokApi(app(TikTokShopOAuthService::class));
    app()->instance(TikTokShopOpenApiService::class, $this->api);
});

/** The real order-status webhook: it carries no line items, Aria reads them with Get Order Detail. */
function lpTikTokPush(string $orderId, string $status): void
{
    test()->api->status = $status;
    $body = json_encode([
        'type' => 1,
        'tts_notification_id' => uniqid('n', true),
        'shop_id' => '9001',
        'timestamp' => now()->timestamp,
        'data' => ['order_id' => $orderId, 'order_status' => $status, 'update_time' => now()->timestamp],
    ], JSON_THROW_ON_ERROR);

    test()->call('POST', route('tiktok-shop.webhook'), [], [], [], [
        'HTTP_AUTHORIZATION' => app(TikTokShopWebhookSignatureVerifier::class)->sign($body),
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertOk();
}

function lpTikTokShelf(): string
{
    $row = WarehouseItem::query()
        ->where('warehouse_id', test()->warehouse->id)
        ->where('item_id', test()->a->id)
        ->firstOrFail();

    return sprintf('%s/%s', (float) $row->quantity + 0, (float) $row->on_order + 0);
}

it('gives the units back when a paid order was cancelled without a webhook', function (string $platform) {
    $this->api->platform = $platform;
    lpTikTokPush('LPTT'.$platform, 'AWAITING_SHIPMENT');

    $order = MarketplaceChannelOrder::query()->where('order_ref', 'LPTT'.$platform)->firstOrFail();
    expect($order->commerce_platform)->toBe($platform)
        ->and(lpTikTokShelf())->toBe('8/2');

    // The marketplace cancels; Aria never hears about it.
    $this->api->status = 'CANCELLED';
    $this->travel(25)->hours();

    $this->artisan('app:reconcile-omnichannel-buyer-cancel --limit=40')
        ->expectsOutputToContain('batal di marketplace, stok dikembalikan')
        ->assertSuccessful();

    expect($order->fresh()->order_status)->toBe('CANCELLED')
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', $order->order_ref)->count())->toBe(0)
        ->and(lpTikTokShelf())->toBe('10/0');
})->with(['TIKTOK_SHOP', 'TOKOPEDIA']);

it('keeps a paid order that still waits at the marketplace, and asks once', function () {
    lpTikTokPush('LPTTWAIT', 'AWAITING_SHIPMENT');
    $this->travel(25)->hours();

    $this->artisan('app:reconcile-omnichannel-buyer-cancel --limit=40')->assertSuccessful();
    $calls = $this->api->calls;
    $this->artisan('app:reconcile-omnichannel-buyer-cancel --limit=40')->assertSuccessful();

    expect($this->api->calls)->toBe($calls)
        ->and(MarketplaceChannelOrder::query()->where('order_ref', 'LPTTWAIT')->value('order_status'))->toBe('AWAITING_SHIPMENT')
        ->and(lpTikTokShelf())->toBe('8/2');
});

it('reserves an open order again when its reservation went missing', function () {
    lpTikTokPush('LPTTLOST', 'AWAITING_SHIPMENT');
    expect(lpTikTokShelf())->toBe('8/2');

    // The order holds nothing any more (as after a reserve step that never finished).
    MarketplaceOnOrderReservation::query()->where('order_ref', 'LPTTLOST')->get()->each->delete();
    app(MarketplaceOnOrderLedgerSync::class)->syncPair((int) $this->warehouse->id, (int) $this->a->id);
    expect(lpTikTokShelf())->toBe('10/0');

    $this->travel(OmnichannelOnOrderMissingReservationRepair::MIN_AGE_MINUTES + 1)->minutes();
    $this->artisan('omnichannel:enrich-channel-orders --limit=60')
        ->expectsOutputToContain('Held no stock: tiktok / LPTTLOST: reserved')
        ->assertSuccessful();

    expect(MarketplaceOnOrderReservation::query()->where('order_ref', 'LPTTLOST')->count())->toBe(1)
        ->and(lpTikTokShelf())->toBe('8/2');
});
