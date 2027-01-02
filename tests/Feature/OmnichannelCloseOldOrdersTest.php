<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\Transaction;
use App\Models\WarehouseItem;
use App\Services\TikTokShop\TikTokShopOAuthService;
use App\Services\TikTokShop\TikTokShopOpenApiService;

// TEMPORARY: goes away together with OmnichannelCloseOldOrdersCommand, after ari has run it on production.

class CloseOldFakeTikTokApi extends TikTokShopOpenApiService
{
    /** @var array<string, string> an order without a status gets no answer */
    public array $statuses = [];

    public function getOrderDetail(string $orderId, ?string $shopCipher = null, ?string $shopRef = null, ?int $ariaWarehouseId = null): ?array
    {
        return isset($this->statuses[$orderId])
            ? ['code' => 0, 'data' => ['orders' => [['id' => $orderId, 'status' => $this->statuses[$orderId], 'line_items' => []]]]]
            : null;
    }
}

beforeEach(function () {
    config(['marketplace.on_order.enabled' => true, 'marketplace.post_sell.enabled' => true, 'tiktok_shop.driver' => 'mock']);
    $this->warehouse = Addrbook::factory()->warehouse()->create();
    $this->item = Item::factory()->create();
    WarehouseItem::create(['warehouse_id' => $this->warehouse->id, 'item_id' => $this->item->id, 'quantity' => 100, 'on_order' => 0]);
    $this->tiktok = new CloseOldFakeTikTokApi(app(TikTokShopOAuthService::class));
    app()->instance(TikTokShopOpenApiService::class, $this->tiktok);
});

/** An order with one reserved unit. */
function oldOrder(string $ref, ?string $ariaStatus, ?string $marketplaceStatus, array $columns = []): void
{
    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok', 'commerce_platform' => 'TOKOPEDIA', 'order_ref' => $ref, 'order_status' => $ariaStatus,
        'aria_warehouse_id' => test()->warehouse->id, 'detail_enriched_at' => '2026-11-30 23:00:00',
        'marketplace_ordered_at' => '2026-11-30 23:59:59', 'first_received_at' => '2026-11-30 23:59:59', 'last_event_at' => '2026-11-30 23:59:59',
    ]);
    $order->forceFill($columns)->saveQuietly();
    MarketplaceOnOrderReservation::query()->create([
        'channel' => 'tiktok', 'order_ref' => $ref, 'warehouse_id' => test()->warehouse->id, 'item_id' => test()->item->id, 'qty' => 1,
    ]);
    if ($marketplaceStatus !== null) {
        test()->tiktok->statuses[$ref] = $marketplaceStatus;
    }
}

/** @return list<string> */
function oldReserved(): array
{
    return MarketplaceOnOrderReservation::query()->orderBy('order_ref')->pluck('order_ref')->all();
}

it('closes what is left from before December without a sale, and nothing else', function () {
    oldOrder('1-STUCK', 'UNPAID', 'UNPAID');
    oldOrder('2-EMPTY', null, 'AWAITING_SHIPMENT');
    oldOrder('3-GONE', 'UNPAID', 'CANCELLED');
    oldOrder('4-SILENT', 'UNPAID', null);
    oldOrder('5-LEFT', null, 'DELIVERED');
    oldOrder('6-SCANNED', 'AWAITING_SHIPMENT', 'AWAITING_SHIPMENT', ['awb_scanned_at' => '2026-11-30 12:00:00']);
    $sell = Transaction::factory()->create(['type' => Transaction::TYPE_SELL, 'invoice' => 'TP-7-SOLD']);
    oldOrder('7-SOLD', 'AWAITING_SHIPMENT', 'AWAITING_SHIPMENT', ['posted_transaction_id' => $sell->id]);
    oldOrder('8-DECEMBER', 'UNPAID', 'CANCELLED', ['marketplace_ordered_at' => '2026-12-01 00:00:00']);
    $rows = fn (): array => MarketplaceChannelOrder::query()->orderBy('id')->get()->map->getAttributes()->all();
    $before = $rows();

    $this->artisan('omnichannel:close-old-orders')
        ->expectsOutputToContain('7 order: 1 batal, 2 ditutup, 2 perlu dicek orang, 1 tidak dijawab, 1 lain, 0 gagal.')
        ->expectsOutputToContain('Belum ada yang diubah')
        ->assertSuccessful();
    expect($rows())->toBe($before)->and(oldReserved())->toHaveCount(8);

    $this->artisan('omnichannel:close-old-orders --execute')
        ->expectsOutputToContain('7 order: 1 batal, 2 ditutup, 2 perlu dicek orang, 1 tidak dijawab, 1 lain, 0 gagal.')
        ->assertSuccessful();
    $closed = fn (): array => MarketplaceChannelOrder::query()->whereNotNull('ops_manually_finished_at')->orderBy('order_ref')->pluck('order_ref')->all();
    expect($closed())->toBe(['1-STUCK', '2-EMPTY'])
        ->and(MarketplaceChannelOrder::query()->where('order_ref', '1-STUCK')->sole()->only(['ops_bucket_code', 'error_status', 'ops_manually_finished_note']))
        ->toBe(['ops_bucket_code' => 'completed', 'error_status' => null, 'ops_manually_finished_note' => 'Ditutup otomatis: order sebelum Desember 2026 tanpa SELL / RETURN.'])
        ->and(MarketplaceChannelOrder::query()->where('order_ref', '3-GONE')->value('ops_bucket_code'))->toBe('cancelled')
        ->and(oldReserved())->toBe(['4-SILENT', '5-LEFT', '6-SCANNED', '7-SOLD', '8-DECEMBER'])
        ->and((float) WarehouseItem::query()->sole()->quantity)->toBe(95.0);

    $this->artisan('omnichannel:close-old-orders --execute --include-unanswered')->assertSuccessful();
    expect($closed())->toBe(['1-STUCK', '2-EMPTY', '4-SILENT'])
        ->and(oldReserved())->toBe(['5-LEFT', '6-SCANNED', '7-SOLD', '8-DECEMBER'])
        ->and(MarketplaceChannelOrder::query()->where('order_ref', '8-DECEMBER')->value('order_status'))->toBe('UNPAID');
});
