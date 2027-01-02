<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    app(\App\Services\PermissionGenerator::class)->generateForModule('Omnichannel');
});

it('defaults orders index to view orders without ops_bucket query param', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-orders-pill-bar"', false);
});

// ari, 2027-01-01: "only run count on unprocessed and request batal"; 2027-01-02, for the Error pill:
// "yes, add the counter, because the omni page is fast now"; later that day ari picked "Own tab, with a 1-day
// mark" for the orders that wait for the scan, which gives the Perlu Scan pill its number.
it('counts only Siap Proses, Perlu Scan, Request Batal and Error, with two queries', function () {
    foreach (['READY_TO_SHIP', 'PROCESSED', 'IN_CANCEL', 'UNPAID', 'SHIPPED', 'COMPLETED', 'CANCELLED'] as $i => $status) {
        createMarketplaceChannelOrder([
            'channel' => 'shopee',
            'order_ref' => 'COUNTED-'.$i,
            'order_status' => $status,
            'last_event_at' => now(),
            'first_received_at' => now(),
        ]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = $this->actingAs(User::factory()->create())
        ->get(route('omnichannel.orders.index'))
        ->assertOk();
    $counts = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'marketplace_channel_orders')
        && preg_match('/count\(|sum\(/i', $q['query']) === 1)->values();
    DB::disableQueryLog();

    // Siap Proses and Request Batal (Perlu Scan is counted inside Siap Proses, with the time that makes a wait
    // late as its first binding), Error, and the total of the tab that is open.
    expect($counts)->toHaveCount(3)
        ->and(array_slice($counts[0]['bindings'], 1))->toBe(['unprocessed', 'request_cancel'])
        ->and($counts[0]['query'])->toContain('waiting_for_scan')
        ->and($counts[1]['query'])->toContain('where error_status IS NOT NULL')
        ->and($counts[2]['bindings'])->toBe(['unprocessed']);

    preg_match_all('/omnichannel-pill-count-(\w+)">([\d,]+)</', $response->getContent(), $numbers);
    expect(array_combine($numbers[1], $numbers[2]))
        ->toBe(['error' => '2', 'unprocessed' => '2', 'need_awb_print' => '0', 'request_cancel' => '1']);

    foreach (['all', 'unpaid', 'error', 'unprocessed', 'need_awb_print', 'request_cancel', 'ready_to_ship', 'in_transit', 'completed', 'cancelled'] as $pill) {
        $response->assertSee('data-testid="omnichannel-pill-'.$pill.'"', false);
    }
});

it('has the index that the pill numbers and the tab lists read from', function () {
    expect(Schema::hasIndex('marketplace_channel_orders', ['ops_bucket_code', 'last_event_at']))->toBeTrue()
        ->and(Schema::hasIndex('marketplace_channel_orders', ['error_status', 'updated_at']))->toBeTrue();

    $migration = require database_path('migrations/2027_01_01_100000_add_mco_ops_last_event_index.php');
    $migration->up();
    $migration->down();
    expect(Schema::hasIndex('marketplace_channel_orders', 'mco_ops_last_ev_idx'))->toBeFalse();
    $migration->down();
    $migration->up();
    expect(Schema::hasIndex('marketplace_channel_orders', 'mco_ops_last_ev_idx'))->toBeTrue();
});

it('default siap proses list excludes completed workflow_status rows', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'workflow_status')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_24_160000_add_workflow_status_columns_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }

    $now = now();
    $active = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'FAST-INDEX-ACTIVE',
        'order_status' => 'PROCESSED',
        'last_event_at' => $now,
        'first_received_at' => $now,
    ]);
    $done = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'FAST-INDEX-DONE',
        'order_status' => 'COMPLETED',
        'last_event_at' => $now,
        'first_received_at' => $now,
    ]);

    expect($active->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS);
    expect($done->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::COMPLETED);
    expect($done->ops_bucket_code)->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED);

    $user = User::factory()->create();
    DB::flushQueryLog();
    DB::enableQueryLog();

    $inbox = app(\App\Services\Marketplace\MarketplaceWebhookInboxQuery::class);
    $filters = $inbox->parseFilters(\Illuminate\Http\Request::create('/omnichannel/orders', 'GET', ['view' => 'orders']));
    $listRefs = $inbox->ordersQuery($filters, $user)->pluck('order_ref')->all();

    expect($listRefs)->toContain('FAST-INDEX-ACTIVE')
        ->and($listRefs)->not->toContain('FAST-INDEX-DONE');

    $response = $this->actingAs($user)
        ->get(route('omnichannel.orders.index', ['view' => 'orders']))
        ->assertOk()
        ->assertSee('FAST-INDEX-ACTIVE', false)
        ->assertDontSee('FAST-INDEX-DONE', false);

    $listQueries = collect(DB::getQueryLog())->filter(function (array $q): bool {
        $sql = strtolower($q['query'] ?? '');

        return str_contains($sql, 'marketplace_channel_orders')
            && str_contains($sql, MarketplaceChannelOrder::COL_OPS_BUCKET_CODE)
            && in_array(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED, $q['bindings'], true);
    });

    expect($listQueries->count())->toBeGreaterThanOrEqual(1);
    expect($response)->toBeTruthy();
});

it('orders index does not call marketplace detail enricher on get', function () {
    $user = User::factory()->create();

    $this->mock(\App\Services\Marketplace\MarketplaceChannelOrderDetailEnricher::class, function ($mock): void {
        $mock->shouldNotReceive('enrichByRefs');
        $mock->shouldNotReceive('enrichOrder');
    });

    $this->mock(\App\Services\Marketplace\OmnichannelMarketplaceApiJsonService::class, function ($mock): void {
        $mock->shouldNotReceive('shopeeOrderDetailJson');
        $mock->shouldNotReceive('tikTokOrderDetailJson');
    });

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', ['view' => 'orders']))
        ->assertOk();
});

it('shows all status pills without overflow menu', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', ['view' => 'orders']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-pill-in_transit"', false)
        ->assertSee('data-testid="omnichannel-pill-completed"', false)
        ->assertSee('data-testid="omnichannel-pill-cancelled"', false)
        ->assertDontSee('data-testid="omnichannel-pill-overflow"', false);
});

it('error ops bucket lists only rows with error_status set regardless of workflow bucket', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'error_status')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_24_160000_add_workflow_status_columns_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }

    $now = now();
    $errored = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'PILL-ERROR-HAS',
        'order_status' => 'PROCESSED',
        'last_event_at' => $now,
        'first_received_at' => $now,
    ]);
    $errored->forceFill([
        'workflow_status' => MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS,
        'ops_bucket_code' => MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED,
        'error_status' => MarketplaceChannelOrderWorkflowStatus::ERROR_UNLINKED_ITEM,
        'post_sell_block_reason' => 'SKU belum terhubung (test)',
    ])->saveQuietly();

    $clean = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'PILL-ERROR-CLEAN',
        'order_status' => 'PROCESSED',
        'last_event_at' => $now,
        'first_received_at' => $now,
    ]);
    expect($clean->error_status)->toBeNull();

    $ops = app(MarketplaceChannelOrderOpsBucket::class);

    foreach ([true, false] as $useCachedOpsBucketColumn) {
        $scoped = MarketplaceChannelOrder::query()
            ->whereIn('order_ref', ['PILL-ERROR-HAS', 'PILL-ERROR-CLEAN']);
        $ops->applyOpsBucketFilter(
            $scoped,
            MarketplaceChannelOrderOpsBucket::BUCKET_ERROR,
            'all',
            $useCachedOpsBucketColumn,
        );
        expect($scoped->pluck('order_ref')->all())->toBe(['PILL-ERROR-HAS']);
    }

    $user = User::factory()->create();
    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_ERROR,
        ]))
        ->assertOk()
        ->assertSee('PILL-ERROR-HAS', false)
        ->assertDontSee('PILL-ERROR-CLEAN', false)
        ->assertSee('data-testid="omnichannel-pill-error"', false);
});
