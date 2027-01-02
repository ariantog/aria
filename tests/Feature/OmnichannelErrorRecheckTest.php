<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus as Status;
use App\Services\Marketplace\MarketplaceOrderErrorSweep;
use App\Services\PermissionGenerator;
use App\Support\MemoizedSchemaBuilder;
use Illuminate\Support\Facades\DB;

/**
 * ari, 2027-01-02, with over 300 orders in the Error tab that were no error any more (status Selesai, SELL
 * column "Eligible", chip still "Belum scan"): "i need: 1. a tool that actually checks those errors, find
 * the actual non-error orders that are wrongly posted as error and corrects it(either taking out from
 * error tab, or change the status, or both) 2. prevent this from happening again".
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
        'code' => 'RECHECK-SKU', 'price' => 50000, 'shopee_item_id' => 21, 'shopee_model_id' => 22,
    ]);
    WarehouseItem::create(['warehouse_id' => $this->warehouse->id, 'item_id' => $this->item->id, 'quantity' => 500, 'on_order' => 0]);
    seedNativeShopCustomerMapping('shopee', '100', (int) $this->warehouse->id, (int) $this->customer->id);
});

function recheckOrder(string $ref, string $status, array $overrides = []): MarketplaceChannelOrder
{
    MarketplaceOrderShadow::create([
        'channel' => 'shopee',
        'shop_id' => 100,
        'external_order_sn' => $ref,
        'channel_status' => $status,
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => ['lines' => [[
            'sku' => 'RECHECK-SKU', 'qty' => 1, 'amount' => 50000, 'shopee_item_id' => 21, 'shopee_model_id' => 22,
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

/** A row as production stored it before 2027-01-02: shipped or completed, in the Error tab, not the cron's turn. */
function recheckOldLabel(string $ref, string $status, string $error): MarketplaceChannelOrder
{
    $order = recheckOrder($ref, $status);
    recheckStoreOldLabel($order, $error);

    return $order;
}

function recheckStoreOldLabel(MarketplaceChannelOrder $order, string $error): void
{
    MarketplaceChannelOrder::query()->whereKey($order->id)->update([
        'workflow_status' => Status::READY_TO_PROCESS,
        'error_status' => $error,
        'error_message' => 'Sudah dikirim, SELL belum ada: AWB belum diunduh di Aria dan belum di-scan.',
        'post_sell_shipped' => false,
        'post_sell_kpi_eligible' => false,
        'post_sell_kpi_error' => false,
        'post_sell_block_reason' => null,
    ]);
}

/** An order that is a real error: its marketplace location has no Aria gudang. */
function recheckRealError(string $ref): MarketplaceChannelOrder
{
    return recheckOrder($ref, 'SHIPPED', ['aria_warehouse_id' => 0, 'detail_enriched_at' => now()]);
}

/** @return list<string> order refs in the Error tab, sorted */
function recheckErrorTabRefs(): array
{
    $response = test()->actingAs(test()->user)
        ->get(route('omnichannel.orders.index', ['ops_bucket' => 'error']))
        ->assertOk();

    return collect($response->viewData('rows')->items())->pluck('order_ref')->sort()->values()->all();
}

/** @return list<string> order refs that still carry a reason no rule writes any more, sorted */
function recheckRefsWithOldLabel(): array
{
    return MarketplaceChannelOrder::query()
        ->whereIn('error_status', MarketplaceOrderErrorSweep::RETIRED_REASONS)
        ->orderBy('order_ref')
        ->pluck('order_ref')
        ->all();
}

it('takes every old "Belum scan" and "Belum unduh AWB" out in the first cron run, however many there are and however little time', function () {
    $refs = [];
    foreach (range(1, 8) as $n) {
        $refs[] = recheckOldLabel("OLD-{$n}", $n % 2 === 0 ? 'COMPLETED' : 'SHIPPED', match ($n % 3) {
            0 => Status::ERROR_NOT_SCANNED,
            1 => Status::ERROR_NOT_DOWNLOADED,
            default => Status::ERROR_SELL_MISSING,
        })->order_ref;
    }
    recheckRealError('REAL');
    expect(recheckErrorTabRefs())->toHaveCount(9);

    // One order and no time: the labels go anyway, in one statement, before the one-by-one check.
    $stats = app(MarketplaceOrderErrorSweep::class)->tick(limit: 1, seconds: 0);

    expect(recheckRefsWithOldLabel())->toBe([])
        ->and(recheckErrorTabRefs())->toBe(['REAL'])
        ->and($stats['changed'])->toBeGreaterThanOrEqual(8);

    // The runs after it bring the rest of each row up to date, and the cron posts the sales.
    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();
    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();
    sort($refs);
    expect(MarketplaceChannelOrder::query()->where('posted_transaction_id', '>', 0)->orderBy('order_ref')->pluck('order_ref')->all())->toBe($refs)
        ->and(Transaction::query()->where('type', Transaction::TYPE_SELL)->count())->toBe(8)
        ->and(recheckErrorTabRefs())->toBe(['REAL']);
});

it('drops an old label again when something writes it after the deploy', function () {
    $order = recheckOldLabel('LATE-WRITER', 'SHIPPED', Status::ERROR_NOT_SCANNED);
    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();
    expect(recheckRefsWithOldLabel())->toBe([]);

    // A queue worker that was not restarted still runs the rules from before the deploy.
    MarketplaceChannelOrder::query()->whereKey($order->id)->update([
        'error_status' => Status::ERROR_NOT_SCANNED,
        'error_message' => 'Sudah dikirim, SELL belum ada: AWB belum di-scan.',
    ]);
    expect(recheckErrorTabRefs())->toBe(['LATE-WRITER']);

    $this->artisan('omnichannel:post-shipped-orders')
        ->expectsOutputToContain('Tab Error:')
        ->assertSuccessful();
    expect(recheckRefsWithOldLabel())->toBe([])
        ->and(recheckErrorTabRefs())->toBe([]);
});

it('looks at the whole Error tab in one cron run, not at 100 orders', function () {
    // An error that was true once and that nothing took away: the order itself was never saved again.
    MemoizedSchemaBuilder::during(function (): void {
        foreach (range(1, 130) as $n) {
            recheckOrder("SOLVED-{$n}", 'PROCESSED');
        }
    });
    MarketplaceChannelOrder::query()->update([
        'error_status' => Status::ERROR_STOCK_SHORTAGE,
        'error_message' => 'Stok tidak cukup di gudang.',
    ]);
    recheckRealError('REAL');
    expect(MarketplaceChannelOrder::query()->whereNotNull('error_status')->count())->toBe(131);

    $stats = app(MarketplaceOrderErrorSweep::class)->tick();

    expect($stats['checked'])->toBe(131)
        ->and($stats['changed'])->toBeGreaterThanOrEqual(130)
        ->and(recheckErrorTabRefs())->toBe(['REAL']);
});

it('asks the database which tables and columns exist once per run, not for every order', function () {
    foreach (range(1, 6) as $n) {
        recheckOldLabel("OLD-{$n}", 'COMPLETED', Status::ERROR_NOT_SCANNED);
    }
    // On MySQL each of these is a query of its own. Before, one completed order took several hundred of them.
    $schemaQuestions = 0;
    DB::listen(function ($query) use (&$schemaQuestions): void {
        if (preg_match('/sqlite_master|pragma|information_schema/i', $query->sql) === 1) {
            $schemaQuestions++;
        }
    });

    app(MarketplaceOrderErrorSweep::class)->tick();

    expect(recheckRefsWithOldLabel())->toBe([])
        ->and($schemaQuestions)->toBeLessThan(150);
});

it('has a "Cek ulang error" button on the Error tab that takes out what is no error and keeps what is', function () {
    recheckOldLabel('OLD-SELESAI', 'COMPLETED', Status::ERROR_NOT_SCANNED);
    recheckOldLabel('OLD-DIKIRIM', 'SHIPPED', Status::ERROR_NOT_DOWNLOADED);
    $solved = recheckOrder('SOLVED', 'PROCESSED');
    MarketplaceChannelOrder::query()->whereKey($solved->id)->update([
        'error_status' => Status::ERROR_STOCK_SHORTAGE,
        'error_message' => 'Stok tidak cukup di gudang.',
    ]);
    recheckRealError('REAL');
    $tab = route('omnichannel.orders.index', ['ops_bucket' => 'error']);

    $this->actingAs($this->user)->get($tab)
        ->assertOk()
        ->assertSee('data-testid="omnichannel-recheck-errors-button"', false)
        ->assertSee('Cek ulang error');
    $this->actingAs($this->user)->get(route('omnichannel.orders.index', ['ops_bucket' => 'unprocessed']))
        ->assertOk()
        ->assertDontSee('omnichannel-recheck-errors-button');

    $this->actingAs($this->user)->from($tab)
        ->post(route('omnichannel.orders.recheck-errors'))
        ->assertRedirect($tab)
        ->assertSessionHas('success', fn (string $message): bool => str_contains(
            $message,
            'Cek ulang error: 4 order dicek, 3 keluar dari tab Error, 1 masih error.',
        ) && ! str_contains($message, 'belum sempat'));

    expect(recheckErrorTabRefs())->toBe(['REAL'])
        ->and(MarketplaceChannelOrder::query()->where('order_ref', 'REAL')->value('error_status'))->toBe(Status::ERROR_NO_WAREHOUSE)
        // The rows are right in full, so the cron takes them at its next run. The button itself posts nothing.
        ->and(MarketplaceChannelOrder::query()->where('post_sell_kpi_eligible', true)->orderBy('order_ref')->pluck('order_ref')->all())
        ->toBe(['OLD-DIKIRIM', 'OLD-SELESAI'])
        ->and(Transaction::query()->where('type', Transaction::TYPE_SELL)->count())->toBe(0)
        ->and((int) WarehouseItem::query()->where('item_id', $this->item->id)->value('quantity'))->toBe(500);
});

it('says how many orders a click did not reach, and the next click goes on with those', function () {
    recheckOldLabel('OLD', 'SHIPPED', Status::ERROR_NOT_SCANNED);
    foreach (['SOLVED-1', 'SOLVED-2'] as $ref) {
        recheckOrder($ref, 'PROCESSED');
    }
    MarketplaceChannelOrder::query()->whereNull('error_status')->update([
        'error_status' => Status::ERROR_STOCK_SHORTAGE,
        'error_message' => 'Stok tidak cukup di gudang.',
    ]);
    $sweep = app(MarketplaceOrderErrorSweep::class);

    // Out of time at once: the old label is gone all the same, the two others wait for the next click.
    expect($sweep->recheckErrorTab(seconds: 0))->toBe(['checked' => 0, 'left_tab' => 1, 'not_reached' => 2, 'in_tab' => 2])
        ->and(recheckErrorTabRefs())->toBe(['SOLVED-1', 'SOLVED-2']);

    expect($sweep->recheckErrorTab())->toBe(['checked' => 2, 'left_tab' => 2, 'not_reached' => 0, 'in_tab' => 0])
        ->and(recheckErrorTabRefs())->toBe([]);

    $tab = route('omnichannel.orders.index', ['ops_bucket' => 'error']);
    $this->actingAs($this->user)->from($tab)->followingRedirects()
        ->post(route('omnichannel.orders.recheck-errors'))
        ->assertOk()
        ->assertSee('Cek ulang error: 0 order dicek, 0 keluar dari tab Error, 0 masih error.');
});

it('refuses the button to a user without access to the orders page', function () {
    recheckOldLabel('OLD', 'SHIPPED', Status::ERROR_NOT_SCANNED);

    $this->actingAs(User::factory()->create())
        ->post(route('omnichannel.orders.recheck-errors'))
        ->assertForbidden();

    expect(recheckRefsWithOldLabel())->toBe(['OLD']);
});

it('goes to the last page that exists when the list got shorter, and keeps the message of the button', function () {
    MemoizedSchemaBuilder::during(function (): void {
        foreach (range(1, 12) as $n) {
            recheckOldLabel("OLD-{$n}", 'SHIPPED', Status::ERROR_NOT_SCANNED);
        }
    });
    recheckRealError('REAL');
    // ari, 2027-01-02: on page 7 of the Error tab, after the check "the error counter says 22, but there's nothing to show".
    $pageTwo = route('omnichannel.orders.index', ['ops_bucket' => 'error', 'per_page' => 10, 'page' => 2]);
    $this->actingAs($this->user)->get($pageTwo)->assertOk()->assertSee('OLD-');

    $this->actingAs($this->user)->from($pageTwo)
        ->post(route('omnichannel.orders.recheck-errors'))
        ->assertRedirect($pageTwo);

    $lastPage = $this->actingAs($this->user)->get($pageTwo);
    $lastPage->assertRedirect();
    expect($lastPage->headers->get('Location'))->toContain('ops_bucket=error')->toContain('per_page=10')->toContain('page=1');

    $this->actingAs($this->user)->get($lastPage->headers->get('Location'))
        ->assertOk()
        ->assertSee('REAL')
        ->assertDontSee('Tidak ada data untuk filter ini.')
        ->assertSee('Cek ulang error: 13 order dicek, 12 keluar dari tab Error, 1 masih error.');
});

it('starts another tab at its first page', function () {
    MemoizedSchemaBuilder::during(function (): void {
        foreach (range(1, 12) as $n) {
            recheckRealError("REAL-{$n}");
        }
    });

    $page = $this->actingAs($this->user)
        ->get(route('omnichannel.orders.index', ['ops_bucket' => 'error', 'per_page' => 10, 'page' => 2]))
        ->assertOk();

    preg_match_all('/<a href="([^"]+)"[^>]*data-testid="omnichannel-pill-[a-z_]+"/s', $page->getContent(), $pills);
    expect($pills[1])->not->toBeEmpty();
    foreach ($pills[1] as $href) {
        expect(html_entity_decode($href))->toContain('per_page=10')->not->toContain('page=2');
    }

    // A page number that no tab has: the first page, not an empty list under a number.
    $this->actingAs($this->user)
        ->get(route('omnichannel.orders.index', ['ops_bucket' => 'unprocessed', 'page' => 7]))
        ->assertRedirect();
});
