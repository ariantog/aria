<?php

use App\Models\Addrbook;
use App\Models\StandaloneInvoice;
use App\Models\Transaction;
use App\Models\User;

/**
 * Smoke tests: every Blade-migrated page must render without throwing.
 *
 * These catch missing view variables, enum/array handling mistakes and layout regressions
 * that manual clicking tends to miss. The first user created gets id 1, which this app
 * treats as the one and only superadmin, so it bypasses every Gate check.
 */
beforeEach(function () {
    $this->user = User::factory()->create();

    expect($this->user->is_superadmin)->toBeTrue();

    $supplier = Addrbook::factory()->supplier()->create(['name' => 'Test Supplier']);
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Test Warehouse']);

    Transaction::factory()->create([
        'type' => Transaction::TYPE_BUY,
        'invoice' => 'INV-SMOKE-1',
        'sender_type' => (string) Addrbook::TYPE_SUPPLIER,
        'sender_id' => $supplier->id,
        'receiver_type' => (string) Addrbook::TYPE_WAREHOUSE,
        'receiver_id' => $warehouse->id,
        'total' => 1_000_000,
        'real_total' => 1_000_000,
        'total_items' => 5,
        'user_id' => $this->user->id,
    ]);
});

it('renders the restock index flat import selection logic in the page script', function () {
    $this->actingAs($this->user)
        ->get(route('restock.index'))
        ->assertOk()
        ->assertSee('flatPreviewLines', false)
        ->assertSee('flatLineCheckboxDisabled', false)
        ->assertSee('flatPreviewLines[idx].apply_checked', false);
});

it('renders the dashboard', function () {
    $this->actingAs($this->user)
        ->get('/dashboard')
        ->assertOk()
        ->assertSee('Dashboard', false)
        ->assertSee('data-testid="sidebar-menu-search"', false)
        ->assertSee('Inventory Health', false);
});

it('renders the transactions index with its rows', function () {
    $this->actingAs($this->user)
        ->get('/transactions')
        ->assertOk()
        ->assertSee('Total', false)
        ->assertSee('Description', false)
        ->assertSee('INV-SMOKE-1', false)
        ->assertSee('Test Supplier', false)
        ->assertSee('data-testid="copy-transactions-table"', false)
        ->assertSee('data-testid="export-transactions-excel-link"', false)
        ->assertSee('data-copy-col="invoice"', false)
        ->assertSee('data-copy-value="1000000"', false)
        ->assertSee('copyRowsTable()', false);
});

it('renders the export sell page', function () {
    $this->actingAs($this->user)
        ->get(route('transactions.export-sell'))
        ->assertOk()
        ->assertSee('Export Sell', false);
});

it('sorts and filters the transactions index', function () {
    $this->actingAs($this->user)
        ->get('/transactions?sort=total&direction=asc&type='.Transaction::TYPE_BUY)
        ->assertOk()
        ->assertSee('INV-SMOKE-1', false);
});

it('applies a filter that excludes every row without erroring', function () {
    $this->actingAs($this->user)
        ->get('/transactions?invoice=NOPE-DOES-NOT-EXIST')
        ->assertOk()
        ->assertDontSee('INV-SMOKE-1', false);
});

it('renders the create form for each item transaction type', function (string $type) {
    $this->actingAs($this->user)
        ->get("/transactions/{$type}/create")
        ->assertOk()
        ->assertSee('Line Items', false)
        ->assertSee('data-testid="barcode-scan-btn"', false)
        ->assertSee('data-testid="barcode-scanner-modal"', false);
})->with(['buy', 'sell', 'move', 'return', 'return-supplier']);

it('renders the cash in page', function () {
    $this->actingAs($this->user)
        ->get('/transactions/cash-in')
        ->assertOk()
        ->assertSee('Cash Entries', false)
        ->assertSee('data-testid="cash-entry-row"', false)
        ->assertSee('data-testid="cash-entry-ledger-hint"', false)
        ->assertSee('cash-entry-invoice-', false)
        ->assertSee('sm:items-start', false);
});

it('renders the cash out page', function () {
    $this->actingAs($this->user)
        ->get('/transactions/cash-out')
        ->assertOk()
        ->assertSee('Cash Entries', false)
        ->assertSee('data-testid="cash-entry-row"', false)
        ->assertSee('data-testid="cash-entry-ledger-hint"', false)
        ->assertSee('cash-entry-invoice-', false)
        ->assertSee('sm:items-start', false);
});

it('renders the transfer page', function () {
    $this->actingAs($this->user)
        ->get('/transactions/transfer')
        ->assertOk()
        ->assertSee('Transfer Money', false)
        ->assertSee('data-testid="transfer-swap-parties"', false);
});

it('renders the adjust page', function () {
    $this->actingAs($this->user)
        ->get('/transactions/adjust')
        ->assertOk()
        ->assertSee('New Adjust', false)
        ->assertSeeInOrder(['Sender (debit)', 'Receiver (credit)'], false)
        ->assertSeeInOrder(['id="date"', 'name="sender"', 'id="invoice"', 'name="receiver"'], false);
});

it('renders the transaction show page', function () {
    $transaction = Transaction::factory()->create(['user_id' => $this->user->id]);

    $this->actingAs($this->user)
        ->get(route('transactions.show', $transaction))
        ->assertOk()
        ->assertSee('sortItems(', false)
        ->assertSee('data-testid="delete-transaction-button"', false)
        ->assertSee('data-testid="copy-tx-url"', false)
        ->assertSee('data-testid="copy-tx-invoice"', false)
        ->assertSee(route('transactions.show', $transaction, absolute: true), false)
        ->assertSee((string) $transaction->invoice, false);
});

it('renders the cash in switch on a sell transaction show page', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'INV-SELL-SMOKE',
        'sender_type' => (string) Addrbook::TYPE_WAREHOUSE,
        'sender_id' => $warehouse->id,
        'receiver_type' => (string) Addrbook::TYPE_CUSTOMER,
        'receiver_id' => $customer->id,
        'total' => -1000,
        'real_total' => -1000,
        'status' => Transaction::STATUS_COMPLETED,
        'user_id' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->get(route('transactions.show', $sell))
        ->assertOk()
        ->assertSee('data-testid="sell-cash-in-switch"', false)
        ->assertSee('data-testid="sell-cash-in-amount"', false)
        ->assertSee($warehouse->transactionsUrl(), false)
        ->assertSee($customer->transactionsUrl(), false);
});

it('renders the addrbook item sales page', function () {
    $customer = Addrbook::factory()->customer()->create(['name' => 'Smoke Customer']);

    $this->actingAs($this->user)
        ->get(route('addrbook.type.item-sales', ['customer', $customer->id]))
        ->assertOk()
        ->assertSee('Item Sales', false);
});

it('renders the deleted transactions index', function () {
    $this->actingAs($this->user)
        ->get(route('transactions.deleted.index'))
        ->assertOk();
});

/**
 * Data-driven GET-200 smoke coverage for the remaining migrated pages.
 * Kept as a single iterating test to stay fast.
 */
it('renders migrated GET pages with a 200', function (string $route) {
    $this->actingAs($this->user)
        ->get($route)
        ->assertOk();
})->with([
    // Settings
    'settings profile' => 'settings/profile',
    'settings transaction defaults' => 'settings/transaction-defaults',
    'settings favorites' => 'settings/favorites',
    'settings warehouse compare' => 'settings/warehouse-compare',
    'settings password' => 'settings/password',
    'settings appearance' => 'settings/appearance',

    // Produksi
    'produksi index' => 'produksi',
    'produksi setoran' => 'produksi/setoran',

    // Reports
    'report warehouse-item' => 'reports/warehouse-item',
    'report asset tetap' => 'reports/asset-tetap',
    'asset tetap' => 'assettetap',
    'asset tetap create' => 'assettetap/create',
    'asset tetap depreciate' => 'assettetap/depreciate',
    'services' => 'services',
    'services create' => 'services/create',
    'report nett-cash-sby' => 'reports/nett-cash-sby',
    'report warehouse-arrangement' => 'reports/warehouse-arrangement',
    'report warehouse-compare' => 'reports/warehouse-compare',
    'stock notifications' => 'stock-notifications',
    'report product-performance' => 'reports/product-performance',
    'report inventory-health' => 'reports/inventory-health',
    'report item-insights' => 'reports/item-insights',
    'restock recommendations' => 'restock/recommendations',
    'report produksi potong' => 'reports/produksi-potong',
    'report produksi jahit' => 'reports/produksi-jahit',
    'report produksi qc' => 'reports/produksi-qc',
    'report produksi pritil' => 'reports/produksi-pritil',
    'report tax ppn' => 'reports/tax/ppn',
    'report tax pph' => 'reports/tax/pph',
    'report neraca' => 'reports/neraca',
    'report laba-rugi' => 'reports/laba-rugi',
    'report channel-pnl' => 'reports/channel-pnl',
    'report receivables' => 'reports/receivables',
    'report payables' => 'reports/payables',
    'report tax faktur' => 'reports/tax/faktur',
    'reporting entities' => 'reports/entities',

    // Admin / misc index pages
    'addrbook customer' => 'customer',
    'items' => 'items',
    'users' => 'users',
    'roles' => 'roles',
    'system-settings' => 'system-settings',
    'recalculate running balances' => 'recalculate-running-balances',
    'jubelio legacy catchup repair' => 'jubelio-legacy-catchup-repair',
    'user activity audit' => 'user-activity-audit',
    'cron manager' => 'cron-manager',
    'invoice branding settings' => 'system-settings/invoice/branding',
    'invoice maker index' => 'invoice-maker',
    'invoice maker create' => 'invoice-maker/create',
    'invoice maker settings' => 'invoice-maker/settings',
    'omnichannel dashboard' => 'omnichannel',
    'omnichannel item links' => 'omnichannel/item-links',
    'omnichannel item link duplicates' => 'omnichannel/item-link-duplicates',
    'omnichannel item link failures' => 'omnichannel/item-link-failures',
    'omnichannel orders events view' => 'omnichannel/orders?view=events',
    'omnichannel orders orders view' => 'omnichannel/orders?view=orders',
    'omnichannel marketplace returns' => 'omnichannel/returns',
    'omnichannel on-order items' => 'omnichannel/on-order-items',
    'omnichannel missed push' => 'omnichannel/missed-push',
    'omnichannel fetch order' => 'omnichannel/fetch-order',
    'omnichannel export data' => 'omnichannel/export-data',
    'omnichannel monthly report' => 'omnichannel/monthly-report',
    'omnichannel listing qty push' => 'omnichannel/listing-qty-push',
    'omnichannel tools' => 'omnichannel/tools',
    'omnichannel shopee logistics api tools' => 'omnichannel/tools/shopee-logistics-api',
    'omnichannel settings' => 'omnichannel/settings',
    'omnichannel settings warehouse tab' => 'omnichannel/settings?tab=warehouse',
    'omnichannel settings fulfillment tab' => 'omnichannel/settings?tab=fulfillment',
    'omnichannel settings listing sync tab' => 'omnichannel/settings?tab=listing-sync',
    'marketplace warehouse sync index' => 'marketplace-warehouse-sync?channel=tiktok',
    'marketplace warehouse sync tiktok create' => 'marketplace-warehouse-sync/tiktok/create',
    'shopee pickup address mappings' => 'marketplace-warehouse-sync/shopee/pickup-addresses',
    'shopee pickup address mapping create' => 'marketplace-warehouse-sync/shopee/pickup-addresses/create',
    'tiktok shop bulk link' => 'tiktok-shop/bulk-link',
    'jubelio index' => 'jubelio',
    'jubelio get orders' => 'jubelio-get-orders',
    'jubelio cek order' => 'jubelio/order/cek',
    'jubelio cek stock' => 'jubelio/stock/cek',
    'jubelio connection' => 'jubelio/token',
    'shopee ads' => 'shopee-ads',
    'shopee flexi' => 'shopee-flexi',
    'shopee flexi orders' => 'shopee-flexi/orders',
    'restock index' => 'restock',
    'absensi index' => 'absensi',
    'absensi import' => 'absensi/import',
    'hari libur' => 'hari-libur',
]);

it('renders the invoice maker show page with payment status', function () {
    $invoice = StandaloneInvoice::factory()->create([
        'number' => 'INV/CA/2026/SMOKE',
        'user_id' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->get(route('invoice-maker.show', $invoice))
        ->assertOk()
        ->assertSee('Payment', false)
        ->assertSee('Unpaid', false)
        ->assertSee('data-testid="copy-invoice-number"', false)
        ->assertSee('INV/CA/2026/SMOKE', false);
});

it('does not expose the removed warehouse compare report', function () {
    $this->actingAs($this->user)
        ->get('/reports/compare')
        ->assertNotFound();
});

it('renders the tiktok shop customer chat page', function () {
    $this->actingAs($this->user)
        ->get(route('tiktok-shop.chats.index'))
        ->assertOk()
        ->assertSee('Customer Chat', false);
});

it('renders omnichannel channel order detail page', function () {
    config(['tiktok_shop.driver' => 'mock', 'tiktok_shop.enrich_commerce_platform' => false]);

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'BLADE-SMOKE-ORDER',
        'shop_ref' => 'shop-1',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => 1,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->actingAs($this->user)
        ->get(route('omnichannel.tiktok.show', 'BLADE-SMOKE-ORDER'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-channel-order-show-page"', false);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'BLADE-SHOPEE-DETAIL',
        'shop_ref' => '76610113',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => 1,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    \App\Models\MarketplaceOrderShadow::query()->create([
        'channel' => \App\Models\MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => 'BLADE-SHOPEE-DETAIL',
        'channel_status' => 'SHIPPED',
        'compare_status' => \App\Models\MarketplaceOrderShadow::COMPARE_NATIVE_ONLY,
        'line_compare_status' => \App\Models\MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'shop_id' => 76610113,
        'last_push_code' => 3,
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    ['order_sn' => 'BLADE-SHOPEE-DETAIL', 'order_status' => 'SHIPPED', 'item_list' => []],
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $this->actingAs($this->user)
        ->get(route('omnichannel.shopee.show', 'BLADE-SHOPEE-DETAIL'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-channel-order-show-page"', false)
        ->assertSee('data-testid="omnichannel-order-detail-update"', false);
});

it('redirects the marketplace webhooks route to omnichannel orders preserving view', function () {
    $this->actingAs($this->user)
        ->get(route('marketplace.webhooks.index', ['view' => 'events', 'channel' => 'shopee']))
        ->assertRedirect(route('omnichannel.orders.index', ['view' => 'events', 'channel' => 'shopee']));
});

it('redirects the legacy tiktok webhook inbox route to omnichannel orders preserving view', function () {
    $this->actingAs($this->user)
        ->get(route('tiktok-shop.webhooks.index', ['view' => 'orders']))
        ->assertRedirect(route('omnichannel.orders.index', ['view' => 'orders']));
});

it('redirects omnichannel orders missed push view to dedicated page', function () {
    $this->actingAs($this->user)
        ->get('/omnichannel/orders?view=missed_push&channel=shopee')
        ->assertRedirect(route('omnichannel.missed-push.index', ['channel' => 'shopee']));
});
