<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderPendingLine;
use App\Models\MarketplaceOrderShadow;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus as Status;
use App\Services\Marketplace\OmnichannelChannelOrderManualSellPrefillService;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher;
use App\Services\Marketplace\OmnichannelReadyToShipClearService;
use App\Services\Marketplace\OmnichannelSellTransactionDate;
use App\Services\PermissionGenerator;
use Illuminate\Support\Carbon;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;

/**
 * ari, 2027-01-02: "if the order is not marked as completed, either returned, cancelled, or sold, then aria
 * cron should still try to create the sell transaction". Until then an order older than 30 days
 * (`marketplace.post_sell.max_age_days`) was never posted and sat in the Error tab as "Lewat 30 hari".
 */
beforeEach(function () {
    // 10 February: December is closed for entry (BookClosingService), January is not.
    $this->travelTo(Carbon::parse('2027-02-10 10:00:00'));

    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    config([
        'marketplace.on_order.enabled' => true,
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
        'marketplace.post_return.enabled' => true,
        'marketplace.post_return.dry_run' => false,
        'marketplace.post_return.require_physical_verify' => true,
        'marketplace.post_return.channels' => ['shopee', 'tiktok'],
    ]);
    $this->user = User::factory()->create(['id' => User::SUPERADMIN_ID]);
    $this->warehouse = Addrbook::factory()->warehouse()->create();
    $this->customer = Addrbook::factory()->customer()->create();
    $this->item = Item::factory()->create([
        'code' => 'AGE-SKU', 'price' => 50000, 'shopee_item_id' => 21, 'shopee_model_id' => 22,
        'tiktok_shop_product_id' => 'P-AGE', 'tiktok_shop_sku_id' => 'S-AGE',
    ]);
    WarehouseItem::create(['warehouse_id' => $this->warehouse->id, 'item_id' => $this->item->id, 'quantity' => 50, 'on_order' => 0]);
    foreach (['shopee', 'tiktok'] as $channel) {
        seedNativeShopCustomerMapping($channel, '100', (int) $this->warehouse->id, (int) $this->customer->id);
    }
});

/** An order placed on $orderedAt with one AGE-SKU; its last push came the day after. */
function agedOrder(string $ref, string $orderedAt, string $status, array $overrides = []): MarketplaceChannelOrder
{
    $ordered = Carbon::parse($orderedAt.' 12:00:00');

    MarketplaceOrderShadow::create([
        'channel' => $overrides['channel'] ?? 'shopee',
        'shop_id' => 100,
        'external_order_sn' => $ref,
        'channel_status' => $status,
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => ['lines' => [[
            'sku' => 'AGE-SKU', 'qty' => 1, 'amount' => 50000, 'shopee_item_id' => 21, 'shopee_model_id' => 22,
            'tiktok_shop_product_id' => 'P-AGE', 'tiktok_shop_sku_id' => 'S-AGE',
        ]]],
        'last_event_at' => $ordered->copy()->addDay(),
    ]);

    return createMarketplaceChannelOrder(array_merge([
        'channel' => 'shopee',
        'shop_ref' => '100',
        'order_ref' => $ref,
        'order_status' => $status,
        'aria_warehouse_id' => test()->warehouse->id,
        'marketplace_ordered_at' => $ordered,
        'first_received_at' => $ordered,
        'last_event_at' => $ordered->copy()->addDay(),
    ], $overrides));
}

function agedOrderSell(string $ref): ?Transaction
{
    $id = (int) MarketplaceChannelOrder::query()->where('order_ref', $ref)->value('posted_transaction_id');

    return $id > 0 ? Transaction::query()->find($id) : null;
}

function agedStock(): float
{
    return (float) WarehouseItem::query()
        ->where('warehouse_id', test()->warehouse->id)
        ->where('item_id', test()->item->id)
        ->value('quantity');
}

it('posts an order in Siap Kirim however old it is', function () {
    agedOrder('JAN-36-DAYS', '2027-01-05', 'COMPLETED', ['ready_to_ship_cleared_at' => now()]);
    agedOrder('DEC-52-DAYS', '2026-12-20', 'SHIPPED', ['awb_printed_at' => now(), 'awb_scanned_at' => now()]);
    agedOrder('DEC-TIKTOK', '2026-12-01', 'DELIVERED', ['channel' => 'tiktok', 'awb_scanned_at' => now()]);

    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();

    expect(agedOrderSell('JAN-36-DAYS'))->not->toBeNull()
        ->and(agedOrderSell('DEC-52-DAYS'))->not->toBeNull()
        ->and(agedOrderSell('DEC-TIKTOK'))->not->toBeNull()
        ->and(agedStock())->toBe(47.0)
        ->and(MarketplaceChannelOrder::query()->whereNotNull('error_status')->count())->toBe(0);
});

it('dates a late sale by the order, and by today once the order month is closed', function () {
    agedOrder('JAN-36-DAYS', '2027-01-05', 'COMPLETED', ['ready_to_ship_cleared_at' => now()]);
    agedOrder('DEC-52-DAYS', '2026-12-20', 'COMPLETED', ['ready_to_ship_cleared_at' => now()]);

    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();

    $january = agedOrderSell('JAN-36-DAYS');
    $december = agedOrderSell('DEC-52-DAYS');

    // January is last month: still open, so the sale keeps the order's date.
    expect($january->date->toDateString())->toBe('2027-01-05')
        ->and($january->notes)->toBe('generated by omnichannel post-shipped-orders')
        // December is closed, as it is for a sale typed in by hand: the sale is dated today and says why.
        ->and($december->date->toDateString())->toBe('2027-02-10')
        ->and($december->notes)->toContain('order 2026-12-20')
        ->and(app(OmnichannelSellTransactionDate::class)->forOrder(
            MarketplaceChannelOrder::query()->where('order_ref', 'DEC-52-DAYS')->sole(),
        ))->toBe(['date' => '2027-02-10', 'order_date' => '2026-12-20']);
});

it('still waits for scan or Sudah diserahkan kurir on an old order, then posts it', function () {
    $order = agedOrder('OLD-NOSCAN', '2026-12-20', 'COMPLETED');

    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();

    // The Siap Kirim rule is unchanged (ari, 2026-12-31): marketplace "completed" alone posts nothing.
    expect(agedOrderSell('OLD-NOSCAN'))->toBeNull()
        ->and($order->fresh()->error_status)->toBe(Status::ERROR_NOT_SCANNED)
        ->and($order->fresh()->error_message)->toContain('Klik Sudah diserahkan kurir');

    app(OmnichannelReadyToShipClearService::class)->clear($this->user, $order->fresh());
    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();

    expect(agedOrderSell('OLD-NOSCAN'))->not->toBeNull()
        ->and($order->fresh()->error_status)->toBeNull()
        ->and(agedStock())->toBe(49.0);
});

it('never posts an old order that is sold, closed or cancelled already', function () {
    // TikTok 587541035296589319: its sale carries the Jubelio store number of another shop.
    agedOrder('587541035296589319', '2026-12-03', 'COMPLETED', ['channel' => 'tiktok', 'awb_scanned_at' => now()]);
    Transaction::factory()->create(['type' => Transaction::TYPE_SELL, 'invoice' => 'TT-587541035296589319-18695']);

    // Typed in by hand under the invoice the Error tab names.
    $typed = agedOrder('TYPED', '2026-12-04', 'COMPLETED', ['ready_to_ship_cleared_at' => now()]);
    Transaction::factory()->create(['type' => Transaction::TYPE_SELL, 'invoice' => $typed->expected_sell_invoice]);

    // Posted by Jubelio before the cutover, bare prefix.
    agedOrder('JUBELIO', '2026-12-05', 'COMPLETED', ['ready_to_ship_cleared_at' => now()]);
    Transaction::factory()->create(['type' => Transaction::TYPE_SELL, 'invoice' => 'SP-JUBELIO']);

    agedOrder('CLOSED', '2026-12-06', 'COMPLETED', ['ready_to_ship_cleared_at' => now(), 'ops_manually_finished_at' => now()]);
    agedOrder('CANCELLED', '2026-12-07', 'CANCELLED');

    $sells = Transaction::query()->where('type', Transaction::TYPE_SELL)->count();
    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();
    $this->artisan('omnichannel:post-shipped-orders', ['--drain' => true])->assertSuccessful();

    expect(Transaction::query()->where('type', Transaction::TYPE_SELL)->count())->toBe($sells)
        ->and(agedStock())->toBe(50.0)
        ->and(MarketplaceChannelOrder::query()->where('post_sell_kpi_eligible', true)->count())->toBe(0)
        ->and(MarketplaceChannelOrder::query()->whereNotNull('error_status')->count())->toBe(0);
});

it('posts an old order as soon as its stock problem is solved', function () {
    WarehouseItem::query()->where('item_id', $this->item->id)->update(['quantity' => 0]);
    $order = agedOrder('OLD-NOSTOCK', '2026-12-20', 'COMPLETED', ['ready_to_ship_cleared_at' => now()]);

    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();
    expect(agedOrderSell('OLD-NOSTOCK'))->toBeNull()
        ->and($order->fresh()->error_status)->toBe(Status::ERROR_STOCK_SHORTAGE);

    // Stock arrives; nobody saves the order. The cron's own check sees it, the next tick posts.
    WarehouseItem::applyDelta($this->warehouse->id, $this->item->id, 3);
    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();
    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();

    expect(agedOrderSell('OLD-NOSTOCK'))->not->toBeNull()
        ->and($order->fresh()->error_status)->toBeNull()
        ->and(agedStock())->toBe(2.0);
});

it('checks an old order again at once when its SKU is linked', function () {
    $this->item->forceFill(['shopee_item_id' => 0, 'shopee_model_id' => 0])->save();
    $order = agedOrder('OLD-UNLINKED', '2026-12-20', 'COMPLETED', ['ready_to_ship_cleared_at' => now()]);
    MarketplaceOnOrderPendingLine::query()->create([
        'channel' => 'shopee', 'order_ref' => 'OLD-UNLINKED', 'aria_warehouse_id' => $this->warehouse->id,
        'seller_sku' => 'AGE-SKU', 'qty' => 1, 'shopee_item_id' => 21, 'shopee_model_id' => 22,
    ]);
    app(OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order->fresh());
    expect($order->fresh()->error_status)->toBe(Status::ERROR_UNLINKED_ITEM);

    $this->item->forceFill(['shopee_item_id' => 21, 'shopee_model_id' => 22])->save();
    app(OmnichannelPostSellOrderFlagsRefresher::class)
        ->refreshOrdersAffectedByItemLinkChange($this->item->fresh(), ['shopee_item_id', 'shopee_model_id']);

    expect($order->fresh()->error_status)->toBeNull()
        ->and((bool) $order->fresh()->post_sell_kpi_eligible)->toBeTrue();
});

it('offers the post button and the manual sale form for an old order', function () {
    $order = agedOrder('OLD-BUTTON', '2026-12-20', 'COMPLETED', ['ready_to_ship_cleared_at' => now()]);
    $eligibility = app(OmnichannelPostSellEligibility::class);
    $prefill = app(OmnichannelChannelOrderManualSellPrefillService::class);

    expect($eligibility->rejectReason($order))->toBeNull()
        ->and($eligibility->canOfferManualPost($order))->toBeTrue()
        ->and($prefill->offerState($order, $this->user, 'shopee', 'OLD-BUTTON')['url'])->not->toBeNull();

    // The form refuses a December date, so it opens with today's.
    $built = $prefill->build($order);
    expect($built['success'])->toBeTrue()
        ->and($built['prefill']['date'])->toBe('2027-02-10')
        ->and($built['prefill']['note'])->toContain('order 2026-12-20');
});

it('posts the missing sale of an old returned order at Verify', function () {
    $order = agedOrder('OLD-RETURN', '2026-12-20', 'TO_RETURN');
    $sellInvoice = app(OmnichannelPostSellEligibility::class)->resolveInvoice($order);

    actingAs($this->user);
    post(route('omnichannel.returns.verify', $order))->assertRedirect()->assertSessionHas('success');

    expect(Transaction::query()->where('invoice', $sellInvoice)->where('type', Transaction::TYPE_SELL)->exists())->toBeTrue()
        ->and(Transaction::query()->where('invoice', 'RT-'.$sellInvoice)->exists())->toBeTrue()
        ->and(agedStock())->toBe(50.0);
});
