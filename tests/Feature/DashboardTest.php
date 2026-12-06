<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\ItemStockNotification;
use App\Models\Jubelio;
use App\Models\Omnichannel;
use App\Models\Jubelioorder;
use App\Models\JubelioStockCheck;
use App\Models\Jubelioreturn;
use App\Models\Produksi;
use App\Models\WarehouseItemMonthlyStat;
use App\Models\ScheduledTask;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseArrangementRefreshJob;
use App\Models\Worker;
use App\Services\DashboardService;
use App\Services\Jubelio\JubelioOrderSyncStatus;
use App\Services\PermissionGenerator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

test('guests are redirected to the login page', function () {
    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

test('authenticated users can visit the dashboard', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();
});

test('dashboard panel cache is sitewide across users', function () {
    Cache::flush();

    $superadmin = User::factory()->create();
    expect($superadmin->is_superadmin)->toBeTrue();

    $limitedUser = User::factory()->create(['id' => 55]);
    Permission::firstOrCreate(['name' => 'transactions-list', 'guard_name' => 'web']);
    $limitedUser->givePermissionTo('transactions-list');

    Transaction::factory()->create([
        'date' => now()->toDateString(),
        'type' => Transaction::TYPE_SELL,
        'status' => Transaction::STATUS_COMPLETED,
        'real_total' => -50000,
        'total' => -50000,
        'sender_id' => Addrbook::factory()->warehouse()->create()->id,
        'receiver_id' => Addrbook::factory()->customer()->create()->id,
        'user_id' => $superadmin->id,
    ]);

    $activityKey = DashboardService::panelCacheKey('activity.'.now()->toDateString());

    $this->actingAs($superadmin)->get(route('dashboard'))->assertOk();
    $cachedActivity = Cache::get($activityKey);
    expect($cachedActivity)->not->toBeNull();

    Transaction::query()->delete();

    $this->actingAs($limitedUser)->get(route('dashboard'))->assertOk();
    expect(Cache::get($activityKey))->toBe($cachedActivity);
    expect(DashboardService::panelCacheKey('activity.'.now()->toDateString()))
        ->not->toContain((string) $limitedUser->id);
});

test('superadmin sees phase 1 dashboard widgets', function () {
    $user = User::factory()->create();
    expect($user->is_superadmin)->toBeTrue();

    Jubelioorder::create([
        'jubelio_order_id' => 'dash-pending-1',
        'source' => 1,
        'invoice' => 'INV-DASH-PENDING',
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'run_count' => 0,
        'status' => 0,
    ]);

    Jubelioorder::create([
        'jubelio_order_id' => 'dash-error-1',
        'source' => 1,
        'invoice' => 'INV-DASH-ERROR',
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'run_count' => 1,
        'status' => 1,
        'error_type' => 1,
    ]);

    $shop = Addrbook::factory()->warehouse()->create(['name' => 'Dash Shop', 'arrangement_enabled' => true]);
    $source = Addrbook::factory()->warehouse()->create(['name' => 'Dash Source']);
    $item = Item::factory()->create(['code' => 'DASH-SKU']);

    ItemStockNotification::create([
        'item_id' => $item->id,
        'sold_out_warehouse_id' => $shop->id,
        'source_warehouse_id' => $source->id,
        'source_stock' => 3,
        'source_status' => 'available',
    ]);

    ScheduledTask::updateOrCreate(
        ['command' => 'app:process-queue'],
        [
            'name' => 'Process Queue Jobs',
            'frequency' => 'everyMinute',
            'active' => true,
            'description' => 'Test queue worker',
        ]
    );

    DB::table('jobs')->insert([
        'queue' => 'default',
        'payload' => json_encode(['job' => 'test']),
        'attempts' => 0,
        'reserved_at' => null,
        'available_at' => now()->timestamp,
        'created_at' => now()->timestamp,
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-testid="dashboard-health-strip"', false)
        ->assertSee('data-testid="dashboard-omnichannel-connection"', false)
        ->assertSee('Omnichannel', false)
        ->assertDontSee('Jubelio connected', false)
        ->assertSee('data-testid="dashboard-queue-status"', false)
        ->assertSee('data-testid="dashboard-kpi-omnichannel-pending"', false)
        ->assertSee('data-testid="dashboard-kpi-omnichannel-error"', false)
        ->assertSee('data-testid="dashboard-kpi-stock-alerts"', false)
        ->assertSee('data-testid="dashboard-kpi-queue"', false)
        ->assertSee('data-testid="dashboard-stock-alerts-list"', false)
        ->assertSee('DASH-SKU', false)
        ->assertSee('1', false);
});

test('dashboard jubelio error count matches jubelio index attention errors', function () {
    $user = User::factory()->create();
    Cache::forget(DashboardService::panelCacheKey('jubelio'));

    Jubelioorder::query()->delete();

    Jubelioorder::create([
        'jubelio_order_id' => 'dash-sku-error',
        'source' => 1,
        'invoice' => 'INV-SKU-ERR',
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'run_count' => 1,
        'status' => 1,
        'error_type' => JubelioOrderSyncStatus::ERROR_SKU,
    ]);

    Jubelioorder::create([
        'jubelio_order_id' => 'dash-payload-error',
        'source' => 1,
        'invoice' => 'INV-PAYLOAD-ERR',
        'type' => 'RETURN',
        'order_status' => 'RETURNED',
        'run_count' => 1,
        'status' => 1,
        'error_type' => JubelioOrderSyncStatus::ERROR_PAYLOAD,
    ]);

    Jubelioorder::create([
        'jubelio_order_id' => 'dash-skipped-not-error',
        'source' => 1,
        'invoice' => 'INV-SKIP',
        'type' => 'SELL',
        'order_status' => 'DRAFT',
        'run_count' => 1,
        'status' => 2,
        'error_type' => JubelioOrderSyncStatus::ERROR_SKIPPED,
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-testid="dashboard-kpi-omnichannel-error"', false)
        ->assertSeeInOrder(['Error SKU', '2'], false)
        ->assertSee(route('omnichannel.orders.index', ['view' => 'orders']), false);

    $this->actingAs($user)
        ->get(route('jubelio.index', ['status' => 'error']))
        ->assertOk()
        ->assertSee('2', false);
});

test('superadmin sees phase 2 dashboard widgets', function () {
    $user = User::factory()->create();
    expect($user->is_superadmin)->toBeTrue();

    Jubelioreturn::create([
        'order_id' => 'dash-cancel-1',
        'transaction_id' => '1',
        'invoice' => 'INV-CANCEL-DASH',
        'status' => 0,
        'confirmed_by' => 0,
    ]);

    $completedCheck = JubelioStockCheck::create([
        'sync_cursor' => 1,
        'per_type_limit' => 50,
        'demand_days' => 90,
        'status' => 'completed',
    ]);
    $item = Item::factory()->create(['jubelio_item_id' => 501]);
    $warehouse = Addrbook::factory()->warehouse()->create();
    $completedCheck->discrepancies()->create([
        'item_id' => $item->id,
        'jubelio_item_id' => 501,
        'jubelio_location_id' => 10,
        'warehouse_id' => $warehouse->id,
        'aria_qty' => 10,
        'jubelio_qty' => 5,
    ]);

    JubelioStockCheck::create([
        'sync_cursor' => 0,
        'per_type_limit' => 50,
        'demand_days' => 90,
        'status' => 'processing',
    ]);

    ScheduledTask::updateOrCreate(
        ['command' => 'shopee-ads:process'],
        [
            'name' => 'Disabled Test Cron',
            'frequency' => 'everyMinute',
            'active' => false,
            'description' => 'Disabled for dashboard test',
        ]
    );

    $refreshWarehouse = Addrbook::factory()->warehouse()->create(['name' => 'Dash Refresh WH']);
    WarehouseArrangementRefreshJob::create([
        'destination_warehouse_id' => $refreshWarehouse->id,
        'user_id' => $user->id,
        'status' => WarehouseArrangementRefreshJob::STATUS_PROCESSING,
        'phase' => WarehouseArrangementRefreshJob::PHASE_STATS,
        'item_cursor' => 5,
        'total_items' => 10,
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-testid="dashboard-kpi-cancellations"', false)
        ->assertSee('data-testid="dashboard-kpi-stock-discrepancies"', false)
        ->assertSee('data-testid="dashboard-kpi-crons-disabled"', false)
        ->assertSee('data-testid="dashboard-kpi-book-closing"', false)
        ->assertSee('data-testid="dashboard-book-closing"', false)
        ->assertSee('data-testid="dashboard-stock-check-active"', false)
        ->assertSee('data-testid="dashboard-arrangement-refresh"', false)
        ->assertSee('data-testid="dashboard-arrangement-jobs"', false)
        ->assertDontSee('data-testid="dashboard-disabled-crons-list"', false)
        ->assertSee('Dash Refresh WH', false);
});

test('superadmin sees daily checklist widgets', function () {
    $user = User::factory()->create();
    expect($user->is_superadmin)->toBeTrue();

    Transaction::factory()->create([
        'date' => now()->subDay()->toDateString(),
        'type' => Transaction::TYPE_SELL,
        'status' => Transaction::STATUS_COMPLETED,
        'real_total' => -100000,
        'total' => -100000,
        'sender_id' => Addrbook::factory()->warehouse()->create()->id,
        'receiver_id' => Addrbook::factory()->customer()->create()->id,
        'user_id' => $user->id,
    ]);

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'DASH-RESTOCK-ALERT', 'name' => 'Dash Alert SKU']);
    \App\Models\WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 2,
    ]);
    $year = (int) now()->year;
    $month = (int) now()->month;
    WarehouseItemMonthlyStat::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'year' => $year,
        'month' => $month,
        'sold_qty' => 60,
        'returned_qty' => 0,
        'sold_value' => 600_000,
        'returned_value' => 0,
    ]);
    app(\App\Services\ItemInsightSyncService::class)->recalculateMonth($year, $month);

    $worker = Worker::create(['name' => 'Dash Cutter', 'type' => Worker::TYPE_POTONG]);
    $size = Tag::create(['name' => 'M', 'type' => Tag::TYPE_SIZE, 'item_type' => 0]);

    Produksi::create([
        'temp_name' => 'Dash Produksi',
        'size_id' => $size->id,
        'quantity' => 4,
        'potong_id' => $worker->id,
        'potong_date' => now(),
        'status' => Produksi::STATUS_PRODUKSI,
    ]);

    Produksi::create([
        'temp_name' => 'Dash Setoran',
        'size_id' => $size->id,
        'quantity' => 6,
        'potong_id' => $worker->id,
        'potong_date' => now(),
        'status' => Produksi::STATUS_SETOR,
    ]);

    Produksi::create([
        'temp_name' => 'Old Produksi',
        'size_id' => $size->id,
        'quantity' => 3,
        'potong_id' => $worker->id,
        'potong_date' => now()->subDays(10),
        'status' => Produksi::STATUS_PRODUKSI,
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-testid="dashboard-daily-panel"', false)
        ->assertSee('Daily checklist', false)
        ->assertSee('data-testid="dashboard-activity-chart"', false)
        ->assertSee('data-testid="dashboard-restock-alerts"', false)
        ->assertSee('DASH-RESTOCK-ALERT', false)
        ->assertSee('data-testid="dashboard-produksi-recent"', false)
        ->assertSee('In production', false)
        ->assertDontSee('data-testid="dashboard-jubelio-stock-sync"', false)
        ->assertDontSee('data-testid="dashboard-cash-flow-summary"', false)
        ->assertDontSee('data-testid="dashboard-nett-cash-summary"', false);
});

test('item insight viewers see restock alerts checklist without ops panel', function () {
    $user = User::factory()->create(['id' => 96]);
    app(PermissionGenerator::class)->generateForModule('Report');
    Permission::firstOrCreate(['name' => 'report-item-insights', 'guard_name' => 'web']);
    $user->givePermissionTo('report-item-insights');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'INSIGHT-ALERT']);
    \App\Models\WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 3,
    ]);
    $year = 2026;
    $month = 3;
    $this->travelTo('2026-03-31');
    WarehouseItemMonthlyStat::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'year' => $year,
        'month' => $month,
        'sold_qty' => 90,
        'returned_qty' => 0,
        'sold_value' => 900_000,
        'returned_value' => 0,
    ]);
    app(\App\Services\ItemInsightSyncService::class)->recalculateMonth($year, $month);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-testid="dashboard-daily-panel"', false)
        ->assertSee('data-testid="dashboard-restock-alerts"', false)
        ->assertSee('INSIGHT-ALERT', false)
        ->assertDontSee('data-testid="dashboard-activity-chart"', false)
        ->assertDontSee('data-testid="dashboard-health-strip"', false);
});

test('users without ops permissions do not see the ops panel', function () {
    $user = User::factory()->create(['id' => 99]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('data-testid="dashboard-health-strip"', false)
        ->assertDontSee('data-testid="dashboard-kpi-omnichannel-pending"', false)
        ->assertDontSee('data-testid="dashboard-stock-alerts-list"', false);
});

test('jubelio viewers see connection and order widgets without cron queue card', function () {
    $user = User::factory()->create(['id' => 99]);
    app(PermissionGenerator::class)->generateForModule('Jubelio');
    Permission::firstOrCreate(['name' => Jubelio::getPermissions()['view'], 'guard_name' => 'web']);
    $user->givePermissionTo(Jubelio::getPermissions()['view']);

    Jubelioorder::create([
        'jubelio_order_id' => 'dash-jub-only',
        'source' => 1,
        'invoice' => 'INV-JUB-ONLY',
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'run_count' => 0,
        'status' => 0,
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-testid="dashboard-omnichannel-connection"', false)
        ->assertSee('data-testid="dashboard-kpi-omnichannel-pending"', false)
        ->assertSee('data-testid="dashboard-queue-status"', false)
        ->assertDontSee('data-testid="dashboard-kpi-queue"', false)
        ->assertDontSee('data-testid="dashboard-stock-alerts-list"', false);
});

test('omnichannel order viewers see marketplace ops widgets without jubelio-view permission', function () {
    $user = User::factory()->create(['id' => 100]);
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    Permission::firstOrCreate(['name' => Omnichannel::getPermissions()['orders'], 'guard_name' => 'web']);
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    Jubelioorder::create([
        'jubelio_order_id' => 'dash-omni-only',
        'source' => 1,
        'invoice' => 'INV-OMNI-ONLY',
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'run_count' => 0,
        'status' => 0,
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-testid="dashboard-omnichannel-connection"', false)
        ->assertSee('Pending Omnichannel Orders', false)
        ->assertSee('data-testid="dashboard-kpi-omnichannel-pending"', false);
});

test('stock alert viewers see unread list without jubelio widgets', function () {
    $user = User::factory()->create(['id' => 98]);
    app(PermissionGenerator::class)->generateForModule('ItemStockNotification');
    Permission::firstOrCreate(['name' => ItemStockNotification::getPermissions()['view'], 'guard_name' => 'web']);
    $user->givePermissionTo(ItemStockNotification::getPermissions()['view']);

    $shop = Addrbook::factory()->warehouse()->create(['name' => 'Alert Shop', 'arrangement_enabled' => true]);
    $source = Addrbook::factory()->warehouse()->create(['name' => 'Alert Source']);
    $item = Item::factory()->create(['code' => 'ALERT-SKU']);

    ItemStockNotification::create([
        'item_id' => $item->id,
        'sold_out_warehouse_id' => $shop->id,
        'source_warehouse_id' => $source->id,
        'source_stock' => 2,
        'source_status' => 'slow_moving',
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-testid="dashboard-kpi-stock-alerts"', false)
        ->assertSee('data-testid="dashboard-stock-alerts-list"', false)
        ->assertSee('ALERT-SKU', false)
        ->assertSee(route('items.show', $item->id), false)
        ->assertSee(route('addrbook.type.transactions', ['type' => 'warehouse', 'addrbook' => $shop->id]), false)
        ->assertSee(route('addrbook.type.transactions', ['type' => 'warehouse', 'addrbook' => $source->id]), false)
        ->assertDontSee('data-testid="dashboard-omnichannel-connection"', false)
        ->assertDontSee('data-testid="dashboard-kpi-omnichannel-pending"', false);
});
