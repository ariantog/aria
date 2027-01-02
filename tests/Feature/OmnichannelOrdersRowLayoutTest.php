<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus as Status;
use App\Services\Marketplace\OmnichannelOrderRowNextStep as NextStep;
use App\Services\PermissionGenerator;

/**
 * ari, 2027-01-02: "can you come up with easier to read ui?", then picked "A, with a next-step button":
 * one line per order, one status, one problem, one main button, and the long text behind an arrow.
 */
beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    config([
        'marketplace.on_order.enabled' => true,
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
    ]);
    $this->user = User::factory()->create(['id' => User::SUPERADMIN_ID]);
    $this->warehouse = Addrbook::factory()->warehouse()->create();
    $this->customer = Addrbook::factory()->customer()->create();
    $this->item = Item::factory()->create([
        'code' => 'ROW-SKU', 'price' => 50000, 'shopee_item_id' => 21, 'shopee_model_id' => 22,
    ]);
    WarehouseItem::create(['warehouse_id' => $this->warehouse->id, 'item_id' => $this->item->id, 'quantity' => 50, 'on_order' => 0]);
    seedNativeShopCustomerMapping('shopee', '100', (int) $this->warehouse->id, (int) $this->customer->id);
});

function rowLayoutOrder(string $ref, string $status, array $overrides = []): MarketplaceChannelOrder
{
    MarketplaceOrderShadow::create([
        'channel' => 'shopee',
        'shop_id' => 100,
        'external_order_sn' => $ref,
        'channel_status' => $status,
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => ['lines' => [[
            'sku' => 'ROW-SKU', 'qty' => 1, 'amount' => 50000, 'shopee_item_id' => 21, 'shopee_model_id' => 22,
        ]]],
        'last_event_at' => now(),
    ]);

    return createMarketplaceChannelOrder(array_merge([
        'channel' => 'shopee',
        'shop_ref' => '100',
        'order_ref' => $ref,
        'order_status' => $status,
        'aria_warehouse_id' => test()->warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ], $overrides));
}

function rowLayoutPage(array $query): string
{
    return test()->actingAs(test()->user)
        ->get(route('omnichannel.orders.index', $query))
        ->assertOk()
        ->getContent();
}

/** The HTML of one order: its row and the strip that opens under it. */
function rowLayoutHtml(string $html, MarketplaceChannelOrder $order): string
{
    $start = strpos($html, 'data-testid="omnichannel-order-row-'.$order->id.'"');
    expect($start)->not->toBeFalse();
    $end = strpos($html, 'data-testid="omnichannel-order-row-', $start + 10);

    return substr($html, $start, ($end === false ? strlen($html) : $end) - $start);
}

it('names the next step for each problem, with actions the page already has', function () {
    expect(NextStep::for(Status::ERROR_NOT_SCANNED, true, true, true))
        ->toBe(['action' => NextStep::HANDOFF, 'label' => 'Sudah diserahkan kurir', 'primary' => true])
        ->and(NextStep::for(Status::ERROR_NOT_DOWNLOADED, true, false, false)['action'])->toBe(NextStep::HANDOFF)
        ->and(NextStep::for(Status::ERROR_AWB_FAILED, false, true, true)['label'])->toBe('Minta AWB lagi')
        ->and(NextStep::for(Status::ERROR_UNLINKED_ITEM, true, true, true))
        ->toBe(['action' => NextStep::DETAIL, 'label' => 'Link SKU', 'primary' => false])
        ->and(NextStep::for(Status::ERROR_STOCK_SHORTAGE, false, false, false)['label'])->toBe('Cek stok')
        // Cancelled after it left: the sale is typed in by hand on the order's detail, never by a handoff.
        ->and(NextStep::for(Status::ERROR_SELL_MISSING, true, true, true)['action'])->toBe(NextStep::DETAIL)
        // The handoff is refused for this order: only closing is left to offer.
        ->and(NextStep::for(Status::ERROR_NOT_SCANNED, false, true, true)['action'])->toBe(NextStep::FINISH)
        ->and(NextStep::for(Status::ERROR_NOT_SCANNED, false, true, false))->toBeNull()
        // No problem: a button only where the row has its own "Tandai selesai" (old open orders).
        ->and(NextStep::for(null, true, true, false))->toBeNull()
        ->and(NextStep::for(null, true, true, true)['action'])->toBe(NextStep::FINISH);
});

it('shows one status, one problem and one main button on a row of the Error tab', function () {
    $left = rowLayoutOrder('ROW-LEFT', 'SHIPPED', ['marketplace_ordered_at' => '2026-12-27 10:11:12']);
    expect($left->error_status)->toBe(Status::ERROR_NOT_SCANNED)
        ->and($left->workflow_status)->toBe(Status::READY_TO_PROCESS);

    $row = rowLayoutHtml(rowLayoutPage(['ops_bucket' => 'error']), $left);

    expect($row)
        // The marketplace is further than Aria's own "Siap proses": the row says where the order is, once.
        ->toContain('data-testid="omnichannel-order-ops-chip-'.$left->id.'">Dalam pengiriman</span>')
        ->not->toContain('data-testid="omnichannel-order-workflow-chip-'.$left->id.'"')
        ->toContain('Tahap di Aria: Siap proses')
        ->toContain('data-testid="omnichannel-order-error-chip-'.$left->id.'">Belum scan</span>')
        ->toContain('Sudah dikirim, SELL belum ada: AWB belum diunduh di Aria dan belum di-scan.')
        ->toContain('data-testid="omnichannel-order-next-step-button-'.$left->id.'">Sudah diserahkan kurir</button>')
        ->toContain("runRowAction('handoff'")
        // The short date in the row, the full times behind the arrow.
        ->toContain('27/12/2026')
        ->toContain('2026-12-27 10:11:12')
        ->toContain('Pertama diterima')
        ->toContain('data-testid="omnichannel-order-info-toggle-'.$left->id.'"')
        ->toContain('data-testid="omnichannel-order-expand-'.$left->id.'"')
        // "Tandai selesai" stays one click away, but it is not the button the row leads with.
        ->and(substr_count($row, 'data-testid="omnichannel-order-finish-'.$left->id.'"'))->toBe(1)
        ->and(strpos($row, 'omnichannel-order-finish-'.$left->id))
        ->toBeGreaterThan(strpos($row, 'data-testid="omnichannel-order-info-'.$left->id.'"'));
});

it('offers Minta AWB lagi on a failed AWB and leads with Tandai selesai when nothing else helps', function () {
    $failed = rowLayoutOrder('ROW-AWB', 'READY_TO_SHIP');
    MarketplaceChannelOrder::query()->whereKey($failed->id)->update([
        'error_status' => Status::ERROR_AWB_FAILED,
        'error_message' => 'Minta AWB gagal: batas waktu.',
    ]);
    // The handoff is refused for an order with a SELL recorded, so the row has no better step than closing.
    $sold = rowLayoutOrder('ROW-SOLD', 'SHIPPED');
    MarketplaceChannelOrder::query()->whereKey($sold->id)->update([
        'error_status' => Status::ERROR_NOT_SCANNED,
        'native_marketplace_posted' => true,
    ]);

    $html = rowLayoutPage(['ops_bucket' => 'error']);
    $failedRow = rowLayoutHtml($html, $failed);
    $soldRow = rowLayoutHtml($html, $sold);

    expect($failedRow)
        ->toContain('data-testid="omnichannel-order-next-step-button-'.$failed->id.'">Minta AWB lagi</button>')
        ->toContain("runRowAction('request_awb'")
        ->and($soldRow)->not->toContain('omnichannel-order-next-step-button-'.$sold->id)
        ->and(strpos($soldRow, 'omnichannel-order-finish-'.$sold->id))
        ->toBeLessThan(strpos($soldRow, 'data-testid="omnichannel-order-info-'.$sold->id.'"'));
});

it('keeps a row without a problem quiet: no Masalah column, no button, a plain SELL label', function () {
    $fresh = rowLayoutOrder('ROW-FRESH', 'PROCESSED');
    expect($fresh->error_status)->toBeNull();

    $html = rowLayoutPage(['order_ref' => 'ROW-FRESH']);
    $row = rowLayoutHtml($html, $fresh);

    expect($html)->not->toContain('>Masalah</th>')
        ->toContain('>Langkah berikutnya</th>')
        ->and($row)
        ->toContain('data-testid="omnichannel-order-workflow-chip-'.$fresh->id.'">Siap proses</span>')
        ->not->toContain('omnichannel-order-next-step-button-')
        ->not->toContain('omnichannel-order-finish-')
        // "Blocked: Order belum memenuhi gate shipped…" was on every new order; the reason is behind the arrow now.
        ->toContain('data-testid="omnichannel-order-sell-state-blocked-'.$fresh->id.'"')
        ->toContain('>Belum ada</span>')
        ->not->toContain('>Blocked<');
});

it('has the same columns in every tab, and only the Error tab swaps the two numbers for Masalah', function () {
    $fresh = rowLayoutOrder('ROW-NUMBERS', 'PROCESSED', ['order_line_qty_total' => 3, 'order_payment_received' => 128750]);
    $left = rowLayoutOrder('ROW-ERR', 'SHIPPED', ['order_line_qty_total' => 2, 'order_payment_received' => 99000]);
    expect($left->error_status)->toBe(Status::ERROR_NOT_SCANNED);

    $columns = function (string $html): array {
        $head = substr($html, strpos($html, 'data-testid="omnichannel-orders-table"'));
        preg_match_all('/<th[^>]*>(.*?)<\/th>/s', substr($head, 0, strpos($head, '</thead>')), $cells);

        return array_values(array_filter(array_map(fn ($cell) => trim(preg_replace('/\s+/', ' ', strip_tags($cell))), $cells[1])));
    };

    // A page without any problem and a page with one: the same columns, in the same order.
    $quiet = rowLayoutPage(['order_ref' => 'ROW-NUMBERS']);
    $withProblem = rowLayoutPage(['order_ref' => 'ROW-ERR']);
    expect($columns($quiet))
        ->toBe(['Order', 'Status', 'Qty barang', 'Bayar pembeli', 'AWB / Kurir', 'SELL', 'Gudang', 'Langkah berikutnya'])
        ->and($columns($withProblem))->toBe($columns($quiet))
        ->and(rowLayoutHtml($quiet, $fresh))
        ->toContain('data-testid="omnichannel-order-line-qty-'.$fresh->id.'"')
        ->toContain('Rp 128,750')
        // As a column, not also as a line under the order number.
        ->not->toContain('3 barang');

    // Outside the Error tab the problem is a chip under the status; the button still names the next step.
    $row = rowLayoutHtml($withProblem, $left);
    expect($row)
        ->toContain('data-testid="omnichannel-order-error-chip-'.$left->id.'">Belum scan</span>')
        ->not->toContain('omnichannel-order-error-message-'.$left->id)
        ->toContain('data-testid="omnichannel-order-next-step-button-'.$left->id.'">Sudah diserahkan kurir</button>')
        ->toContain('Rp 99,000');

    $error = rowLayoutPage(['ops_bucket' => 'error']);
    expect($columns($error))
        ->toBe(['Order', 'Status', 'Masalah', 'AWB / Kurir', 'SELL', 'Gudang', 'Langkah berikutnya'])
        ->and(rowLayoutHtml($error, $left))
        ->toContain('data-testid="omnichannel-order-error-message-'.$left->id.'"')
        // The two numbers stay on the row, under the order number.
        ->toContain('2 barang')
        ->toContain('Rp 99,000');
});
