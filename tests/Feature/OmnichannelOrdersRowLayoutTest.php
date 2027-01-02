<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus as Status;
use App\Services\Marketplace\OmnichannelMarkOrderFinishedService as Finish;
use App\Services\Marketplace\OmnichannelOrderFinishWarning as FinishWarning;
use App\Services\Marketplace\OmnichannelOrderRowNextStep as NextStep;
use App\Services\PermissionGenerator;

/**
 * ari, 2027-01-02: "can you come up with easier to read ui?", then picked "A, with a next-step button":
 * one line per order, one status, one problem, one main button, and the long text behind an arrow.
 *
 * Later that day: "add another button under the next step ... which basically skips everything, and mark the
 * order done, but create a warning dialog making sure either: 1. order is cancelled 2. sell and/or return
 * exists", and "all should have the same columns, except for error tab" (item count and amount as columns).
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

/** An order that left the gudang with an empty shelf: "Stok kurang" is all that stands between it and its SELL. */
function rowLayoutShortOrder(string $ref, array $overrides = []): MarketplaceChannelOrder
{
    WarehouseItem::query()->where('item_id', test()->item->id)->update(['quantity' => 0]);

    return rowLayoutOrder($ref, 'SHIPPED', $overrides);
}

function rowLayoutPage(array $query): string
{
    return test()->actingAs(test()->user)
        ->get(route('omnichannel.orders.index', $query))
        ->assertOk()
        ->getContent();
}

/**
 * What the page hands to its script: the rows with their flags, and the texts of the "Tandai selesai" warning.
 *
 * @return array<string, mixed>
 */
function rowLayoutPageConfig(string $html): array
{
    $open = "omnichannelOrdersPage(JSON.parse('";
    $start = strpos($html, $open);
    expect($start)->not->toBeFalse();
    $start += strlen($open);
    $literal = substr($html, $start, strpos($html, "'))", $start) - $start);

    return json_decode(json_decode('"'.$literal.'"'), true);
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
    $left = rowLayoutShortOrder('ROW-LEFT', ['marketplace_ordered_at' => '2026-12-27 10:11:12']);
    expect($left->error_status)->toBe(Status::ERROR_STOCK_SHORTAGE)
        ->and($left->workflow_status)->toBe(Status::IN_TRANSIT);

    $row = rowLayoutHtml(rowLayoutPage(['ops_bucket' => 'error']), $left);

    expect($row)
        // It left, so Aria and the marketplace name the same stage: the row says it once.
        ->toContain('data-testid="omnichannel-order-workflow-chip-'.$left->id.'">Dalam pengiriman</span>')
        ->not->toContain('data-testid="omnichannel-order-ops-chip-'.$left->id.'"')
        ->toContain('data-testid="omnichannel-order-error-chip-'.$left->id.'">Stok kurang</span>')
        ->toContain('data-testid="omnichannel-order-error-message-'.$left->id.'"')
        ->toContain('ROW-SKU')
        ->toContain('data-testid="omnichannel-order-next-step-button-'.$left->id.'">Cek stok</button>')
        // The short date in the row, the full times behind the arrow.
        ->toContain('27/12/2026')
        ->toContain('2026-12-27 10:11:12')
        ->toContain('Pertama diterima')
        ->toContain('data-testid="omnichannel-order-info-toggle-'.$left->id.'"')
        ->toContain('data-testid="omnichannel-order-expand-'.$left->id.'"')
        // "Tandai selesai" is on the row once: under the button the row leads with, not behind the arrow.
        ->and(substr_count($row, 'data-testid="omnichannel-order-finish-'.$left->id.'"'))->toBe(1)
        ->and(strpos($row, 'omnichannel-order-finish-'.$left->id))
        ->toBeGreaterThan(strpos($row, 'omnichannel-order-next-step-button-'.$left->id))
        ->toBeLessThan(strpos($row, 'data-testid="omnichannel-order-info-'.$left->id.'"'));
});

it('keeps a row that is still stored as Belum scan readable until the cron looks at it again', function () {
    // "Belum scan" is no longer written (ari, 2027-01-02: a SELL is only stopped by a cancel before the parcel
    // left). A row stored under the old rule keeps its chip and its button for the minutes until the sweep.
    $left = rowLayoutOrder('ROW-OLD-RULE', 'SHIPPED');
    MarketplaceChannelOrder::query()->whereKey($left->id)->update([
        'workflow_status' => Status::READY_TO_PROCESS,
        'error_status' => Status::ERROR_NOT_SCANNED,
        'error_message' => 'Sudah dikirim, SELL belum ada: AWB belum diunduh di Aria dan belum di-scan.',
    ]);

    $row = rowLayoutHtml(rowLayoutPage(['ops_bucket' => 'error']), $left);

    expect($row)
        // The marketplace is further than the stored "Siap proses": the row says where the order is, once.
        ->toContain('data-testid="omnichannel-order-ops-chip-'.$left->id.'">Dalam pengiriman</span>')
        ->not->toContain('data-testid="omnichannel-order-workflow-chip-'.$left->id.'"')
        ->toContain('Tahap di Aria: Siap proses')
        ->toContain('data-testid="omnichannel-order-error-chip-'.$left->id.'">Belum scan</span>')
        ->toContain('Sudah dikirim, SELL belum ada: AWB belum diunduh di Aria dan belum di-scan.')
        ->toContain('data-testid="omnichannel-order-next-step-button-'.$left->id.'">Sudah diserahkan kurir</button>')
        ->toContain("runRowAction('handoff'");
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
    $left = rowLayoutShortOrder('ROW-ERR', ['order_line_qty_total' => 2, 'order_payment_received' => 99000]);
    expect($left->error_status)->toBe(Status::ERROR_STOCK_SHORTAGE)
        ->and($fresh->fresh()->error_status)->toBeNull();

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
        ->toContain('data-testid="omnichannel-order-error-chip-'.$left->id.'">Stok kurang</span>')
        ->not->toContain('omnichannel-order-error-message-'.$left->id)
        ->toContain('data-testid="omnichannel-order-next-step-button-'.$left->id.'">Cek stok</button>')
        // "Tandai selesai" follows the problem into every tab, not only the Error tab.
        ->toContain('data-testid="omnichannel-order-finish-'.$left->id.'"')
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

it('words the Tandai selesai warning from what Aria knows: cancelled, or a SELL and/or return', function () {
    expect(FinishWarning::state(Finish::MODE_CLOSE, true, false, false))->toBe(FinishWarning::OK)
        ->and(FinishWarning::state(Finish::MODE_CLOSE, false, true, false))->toBe(FinishWarning::OK)
        // A return without a SELL Aria can find still counts: "sell and/or return exists".
        ->and(FinishWarning::state(Finish::MODE_WITHOUT_SELL, false, false, true))->toBe(FinishWarning::OK)
        // Not shipped and nothing recorded: the marketplace is asked, as the server does.
        ->and(FinishWarning::state(Finish::MODE_CHECK, false, false, false))->toBe(FinishWarning::ASK)
        ->and(FinishWarning::state(Finish::MODE_CHECK, false, true, false))->toBe(FinishWarning::OK)
        // It left and nothing is recorded: the strong warning, also when it was cancelled afterwards.
        ->and(FinishWarning::state(Finish::MODE_WITHOUT_SELL, false, false, false))->toBe(FinishWarning::WITHOUT_SELL)
        ->and(FinishWarning::state(Finish::MODE_WITHOUT_SELL, true, false, false))->toBe(FinishWarning::WITHOUT_SELL_CANCELLED);

    $texts = FinishWarning::texts();
    expect(array_keys($texts))
        ->toBe([FinishWarning::OK, FinishWarning::ASK, FinishWarning::WITHOUT_SELL, FinishWarning::WITHOUT_SELL_CANCELLED])
        ->and($texts[FinishWarning::OK]['danger'])->toBeFalse()
        ->and($texts[FinishWarning::ASK]['danger'])->toBeFalse()
        ->and($texts[FinishWarning::WITHOUT_SELL]['danger'])->toBeTrue()
        ->and($texts[FinishWarning::WITHOUT_SELL]['confirm'])->toBe('Tetap tutup tanpa SELL')
        ->and($texts[FinishWarning::WITHOUT_SELL_CANCELLED]['danger'])->toBeTrue();
});

it('gives the page one warning dialog and each row what the dialog shows', function () {
    $left = rowLayoutOrder('ROW-WARN-LEFT', 'SHIPPED');
    $waiting = rowLayoutOrder('ROW-WARN-WAIT', 'READY_TO_SHIP');
    $cancelled = rowLayoutOrder('ROW-WARN-CANCEL', 'CANCELLED');
    // A shipped order is in this tab only for a real block: all three carry the same one here.
    MarketplaceChannelOrder::query()->whereKey([$left->id, $waiting->id, $cancelled->id])->update([
        'error_status' => Status::ERROR_STOCK_SHORTAGE,
        'error_message' => 'Stok kurang: ROW-SKU (pesan 2, tersedia 1)',
    ]);

    $html = rowLayoutPage(['ops_bucket' => 'error']);
    $config = rowLayoutPageConfig($html);
    $rows = collect($config['pageRows'])->keyBy('order_ref');

    expect($html)
        ->toContain('data-testid="omnichannel-finish-dialog"')
        ->toContain('1. Order sudah batal')
        ->toContain('2. SELL dan/atau retur sudah ada')
        ->toContain('data-testid="omnichannel-finish-dialog-confirm"')
        ->and(substr_count($html, 'data-testid="omnichannel-finish-dialog"'))->toBe(1)
        ->and($config['finishWarningTexts'])->toBe(FinishWarning::texts())
        // Shipped, nothing recorded: closing it loses the sale.
        ->and($rows['ROW-WARN-LEFT'])->toMatchArray([
            'finish_mode' => Finish::MODE_WITHOUT_SELL, 'finish_warning' => FinishWarning::WITHOUT_SELL,
            'cancelled' => false, 'has_sell' => false, 'has_return' => false,
        ])
        // Not shipped: Aria asks the marketplace before it closes anything.
        ->and($rows['ROW-WARN-WAIT'])->toMatchArray([
            'finish_mode' => Finish::MODE_CHECK, 'finish_warning' => FinishWarning::ASK, 'cancelled' => false,
        ])
        // Cancelled: the first check holds, the order closes at once.
        ->and($rows['ROW-WARN-CANCEL'])->toMatchArray([
            'finish_mode' => Finish::MODE_CLOSE, 'finish_warning' => FinishWarning::OK, 'cancelled' => true,
        ]);

    // Every row of the tab has the button, and it opens the dialog instead of asking with a browser prompt.
    foreach ([$left, $waiting, $cancelled] as $order) {
        expect(rowLayoutHtml($html, $order))
            ->toContain('data-testid="omnichannel-order-finish-'.$order->id.'"')
            ->toContain("finishOneOrder('shopee', '".$order->order_ref."')");
    }
});

it('marks a posted return on the row for the warning and leaves the dialog out for users who may not close', function () {
    $returned = rowLayoutOrder('ROW-WARN-RETURN', 'SHIPPED');
    MarketplaceChannelOrder::query()->whereKey($returned->id)->update([
        'posted_return_transaction_id' => 987654,
        'error_status' => Status::ERROR_STOCK_SHORTAGE,
    ]);

    $rows = collect(rowLayoutPageConfig(rowLayoutPage(['ops_bucket' => 'error']))['pageRows'])->keyBy('order_ref');
    expect($rows['ROW-WARN-RETURN'])->toMatchArray(['has_return' => true, 'finish_warning' => FinishWarning::OK]);

    $viewer = User::factory()->create();
    $viewer->givePermissionTo('omnichannel-orders');
    $html = test()->actingAs($viewer)
        ->get(route('omnichannel.orders.index', ['ops_bucket' => 'error']))
        ->assertOk()
        ->getContent();
    expect($html)->not->toContain('data-testid="omnichannel-finish-dialog"')
        ->not->toContain('omnichannel-order-finish-'.$returned->id);
});
