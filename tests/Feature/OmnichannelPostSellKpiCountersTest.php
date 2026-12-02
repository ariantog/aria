<?php

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Marketplace\MarketplaceWebhookInboxQuery;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelPostSellStatsClassifier;
use App\Services\Marketplace\OmnichannelPostSellStatsChannelRecount;
use App\Services\Marketplace\OmnichannelPostSellStatsQuery;
use App\Services\Marketplace\OmnichannelPostSellStatsStore;
use App\Services\Marketplace\OmnichannelSellPostOrderFilter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee'],
    ]);
});

function seedPostedChannelOrderPair(
    string $orderRef,
    int $submitType,
): array {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $now = now();

    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-'.$orderRef,
        'submit_type' => $submitType,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => $txn->id,
        'posted_at' => $now,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    return compact('warehouse', 'customer', 'txn', 'order');
}

it('dashboard posted kpi matches native_posted list filter count', function () {
    seedPostedChannelOrderPair('KPI-NATIVE-A', Transaction::SUBMIT_TYPE_MARKETPLACE);
    seedPostedChannelOrderPair('KPI-NATIVE-B', Transaction::SUBMIT_TYPE_MARKETPLACE);
    seedPostedChannelOrderPair('KPI-JUB-LINK', Transaction::SUBMIT_TYPE_JUBELIO);

    $statsQuery = app(OmnichannelPostSellStatsQuery::class);
    $scan = $statsQuery->computeCountsFromDatabase();

    $filter = app(OmnichannelSellPostOrderFilter::class);
    $listQuery = $statsQuery->statsScopeQuery();
    $filter->applyNativePosted($listQuery);
    $listCount = $listQuery->count();

    expect($scan['posted'])->toBe(2)
        ->and($listCount)->toBe(2)
        ->and($scan['posted'])->toBe($listCount);
});

it('classifier eligible is shipped plus no duplicate while unmapped warehouse is errors', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $now = now();

    $mapped = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'CLS-MAP',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $unmapped = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'CLS-UNMAP',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => 0,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $classifier = app(OmnichannelPostSellStatsClassifier::class);

    expect($classifier->classify($mapped))->toBe(OmnichannelPostSellStatsClassifier::BUCKET_ELIGIBLE)
        ->and($classifier->classify($unmapped))->toBe(OmnichannelPostSellStatsClassifier::BUCKET_ERROR);
});

it('classifier posted bucket requires marketplace submit type', function () {
    $native = seedPostedChannelOrderPair('CLS-NATIVE', Transaction::SUBMIT_TYPE_MARKETPLACE)['order'];
    $jubelio = seedPostedChannelOrderPair('CLS-JUB', Transaction::SUBMIT_TYPE_JUBELIO)['order'];

    $classifier = app(OmnichannelPostSellStatsClassifier::class);

    expect($classifier->classify($native))->toBe(OmnichannelPostSellStatsClassifier::BUCKET_POSTED)
        ->and($classifier->classify($jubelio))->toBeNull();
});

it('reconcile jubelio backfill does not increment posted kpi snapshot', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $now = now();

    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-RECON-KPI',
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'RECON-KPI',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    app(OmnichannelPostSellStatsStore::class)->rebuildFull();
    $before = app(OmnichannelPostSellStatsStore::class)->countsForDashboard();
    expect($before['posted'])->toBe(0);

    Artisan::call('omnichannel:post-shipped-orders', ['--dry-run' => true]);

    $order = MarketplaceChannelOrder::query()->where('order_ref', 'RECON-KPI')->first();
    expect((int) $order->posted_transaction_id)->toBe($txn->id);

    app(OmnichannelPostSellStatsStore::class)->rebuildFull();
    $after = app(OmnichannelPostSellStatsStore::class)->countsForDashboard();

    expect($after['posted'])->toBe(0);
});

it('orders inbox eligible pill uses fast flag filter and matches kpi count', function () {
    $user = User::factory()->create(['id' => 1]);
    app(\App\Services\PermissionGenerator::class)->generateForModule('Omnichannel');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $now = now();

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'PILL-ELIG-A',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'PILL-ELIG-B',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => 0,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $kpi = app(OmnichannelPostSellStatsQuery::class)->computeCountsFromDatabase();

    $this->mock(MarketplaceChannelOrderOpsBucket::class, function (\Mockery\MockInterface $mock): void {
        $mock->shouldReceive('knownOrderStatusHints')->andReturn([]);
        $mock->shouldReceive('emptyBucketCounts')->andReturn(array_fill_keys(
            \App\Services\Marketplace\MarketplaceChannelOrderOpsBucket::ALLOWED,
            0,
        ));
        $mock->shouldNotReceive('applyOpsBucketFilter');
        $mock->shouldNotReceive('applyAllBucketSort');
    });

    $url = route('omnichannel.orders.index', [
        'view' => 'orders',
        'ops_bucket' => 'all',
        'sell_post' => OmnichannelSellPostOrderFilter::FILTER_ELIGIBLE,
        'date_from' => now()->subDays(14)->toDateString(),
        'date_to' => now()->toDateString(),
    ]);

    $this->actingAs($user)
        ->get($url)
        ->assertOk()
        ->assertSee('PILL-ELIG-A', false)
        ->assertDontSee('PILL-ELIG-B', false);

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $filters = $inbox->parseFilters(Request::create($url, 'GET'));
    $listCount = $inbox->ordersQuery($filters, $user)->count();

    expect($kpi['eligible_to_post'])->toBe(1)
        ->and($listCount)->toBe(1)
        ->and(app(OmnichannelSellPostOrderFilter::class)->canUseFastEligibleListFilter())->toBeTrue();
});

it('orders inbox native_posted filter returns same count as stats query posted', function () {
    $user = User::factory()->create(['id' => 1]);
    seedPostedChannelOrderPair('INBOX-N', Transaction::SUBMIT_TYPE_MARKETPLACE);
    seedPostedChannelOrderPair('INBOX-J', Transaction::SUBMIT_TYPE_JUBELIO);

    $scan = app(OmnichannelPostSellStatsQuery::class)->computeCountsFromDatabase();

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $request = Request::create('/omnichannel/orders', 'GET', [
        'view' => 'orders',
        'ops_bucket' => 'all',
        'sell_post' => OmnichannelSellPostOrderFilter::FILTER_NATIVE_POSTED,
        'date_from' => now()->subDays(14)->toDateString(),
        'date_to' => now()->toDateString(),
    ]);
    $filters = $inbox->parseFilters($request);
    $listCount = $inbox->ordersQuery($filters, $user)->count();

    expect($scan['posted'])->toBe(1)
        ->and($listCount)->toBe(1);
});

it('channel split recount totals match list filters and sum of per-channel breakdown', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_02_120000_add_expected_sell_invoice_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }

    config([
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
    ]);

    $warehouse = Addrbook::factory()->warehouse()->create();
    $now = now();

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'CH-SPLIT-SH',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'CH-SPLIT-TT',
        'shop_ref' => '9002',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => 0,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $recount = app(OmnichannelPostSellStatsChannelRecount::class);
    expect($recount->canUseChannelRecount())->toBeTrue();

    $byChannel = $recount->computeCountsByChannel();
    $fromChannels = [
        'posted' => 0,
        'eligible_to_post' => 0,
        'errors' => 0,
    ];
    foreach ($byChannel as $channelCounts) {
        $fromChannels['posted'] += $channelCounts['posted'];
        $fromChannels['eligible_to_post'] += $channelCounts['eligible_to_post'];
        $fromChannels['errors'] += $channelCounts['errors'];
    }

    $scan = app(OmnichannelPostSellStatsQuery::class)->computeCountsFromDatabase();

    $filter = app(OmnichannelSellPostOrderFilter::class);
    $statsQuery = app(OmnichannelPostSellStatsQuery::class);

    $eligibleList = $statsQuery->statsScopeQuery();
    $filter->constrainEligibleForPosting($eligibleList, true);

    $errorsList = $statsQuery->statsScopeQuery();
    $filter->apply($errorsList, OmnichannelSellPostOrderFilter::FILTER_BLOCKED, true);

    expect($scan)->toBe($fromChannels)
        ->and($scan['eligible_to_post'])->toBe($eligibleList->count())
        ->and($scan['errors'])->toBe($errorsList->count())
        ->and($byChannel['shopee']['eligible_to_post'])->toBe(1)
        ->and($byChannel['tiktok']['errors'])->toBe(1);
});

it('full scan fast path counts match list filters when expected sell invoice is set', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_02_120000_add_expected_sell_invoice_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $now = now();

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'FAST-ELIG',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'FAST-ERR',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => 0,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $statsQuery = app(OmnichannelPostSellStatsQuery::class);
    $scan = $statsQuery->computeCountsFromDatabase();

    $filter = app(OmnichannelSellPostOrderFilter::class);

    $eligibleList = $statsQuery->statsScopeQuery();
    $filter->constrainEligibleForPosting($eligibleList);
    $eligibleListCount = $eligibleList->count();

    $errorsList = $statsQuery->statsScopeQuery();
    $filter->apply($errorsList, OmnichannelSellPostOrderFilter::FILTER_BLOCKED);
    $errorsListCount = $errorsList->count();

    expect($scan['eligible_to_post'])->toBe($eligibleListCount)
        ->and($scan['errors'])->toBe($errorsListCount)
        ->and($scan['eligible_to_post'])->toBe(1)
        ->and($scan['errors'])->toBe(1);
});

it('sell invoice exists filter matches transaction via expected_sell_invoice column', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_02_120000_add_expected_sell_invoice_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $now = now();

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-LINKED-SQL',
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'LINKED-SQL',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $order = MarketplaceChannelOrder::query()->where('order_ref', 'LINKED-SQL')->first();
    expect($order->expected_sell_invoice)->toBe('SP-LINKED-SQL');

    $filter = app(OmnichannelSellPostOrderFilter::class);
    $query = MarketplaceChannelOrder::query()->whereKey($order->id);
    $filter->apply($query, OmnichannelSellPostOrderFilter::FILTER_LINKED);

    expect($query->count())->toBe(1);
});

it('classifier excludes eligible when has_sell_invoice flag is true', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'has_sell_invoice')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_03_120000_add_post_sell_flags_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $now = now();

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'CLS-HAS-INV',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    MarketplaceChannelOrder::query()
        ->whereKey($order->id)
        ->update(['has_sell_invoice' => true, 'post_sell_shipped' => true]);
    $order->refresh();

    $classifier = app(OmnichannelPostSellStatsClassifier::class);

    expect($classifier->classify($order))->toBeNull();
});

it('recordOrderChange decrements eligible when has_sell_invoice flips on model', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_03_120000_add_post_sell_flags_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }
    if (! Schema::hasColumn('marketplace_channel_orders', 'native_marketplace_posted')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_03_140000_add_ops_bucket_and_kpi_flags_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $now = now();

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'SNAP-MANUAL',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $order = $order->fresh();
    $beforeAttrs = $order->getAttributes();
    expect((bool) ($beforeAttrs['post_sell_kpi_eligible'] ?? false))->toBeTrue();

    app(OmnichannelPostSellStatsStore::class)->rebuildFull();
    $before = app(OmnichannelPostSellStatsStore::class)->countsForDashboard();

    MarketplaceChannelOrder::query()->whereKey($order->id)->update([
        'has_sell_invoice' => true,
        'post_sell_kpi_eligible' => false,
    ]);
    $order = $order->fresh();

    app(OmnichannelPostSellStatsStore::class)->recordOrderChange($order, $beforeAttrs);

    $after = app(OmnichannelPostSellStatsStore::class)->countsForDashboard();

    expect($after['eligible_to_post'])->toBe($before['eligible_to_post'] - 1);
});

it('incremental snapshot stays aligned with kpi flag recount when sell invoice already exists', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_03_120000_add_post_sell_flags_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }
    if (! Schema::hasColumn('marketplace_channel_orders', 'native_marketplace_posted')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_03_140000_add_ops_bucket_and_kpi_flags_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $now = now();

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-SNAP-LINK',
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    $store = app(OmnichannelPostSellStatsStore::class);
    $store->rebuildFull();
    $beforeCounts = $store->countsForDashboard();

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'SNAP-LINK',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $order = MarketplaceChannelOrder::query()->where('order_ref', 'SNAP-LINK')->first();
    expect($order->has_sell_invoice)->toBeTrue()
        ->and($order->post_sell_kpi_eligible)->toBeFalse()
        ->and($order->post_sell_shipped)->toBeTrue();

    $afterCounts = $store->countsForDashboard();

    expect($afterCounts['eligible_to_post'])->toBe($beforeCounts['eligible_to_post'])
        ->and($store->rebuildFull()->eligible_to_post)->toBe($afterCounts['eligible_to_post']);
});

it('transaction observer calls stats store after sell invoice flag refresh', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_03_120000_add_post_sell_flags_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $now = now();

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'OBS-CALL',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $order = MarketplaceChannelOrder::query()->where('order_ref', 'OBS-CALL')->first();

    $store = \Mockery::mock(OmnichannelPostSellStatsStore::class)->makePartial();
    $store->shouldReceive('recordOrdersAfterBulkHasSellInvoiceRefresh')
        ->once()
        ->with(\Mockery::on(fn (array $changes) => $changes !== [] && (int) ($changes[0]['id'] ?? 0) === (int) $order->id));
    app()->instance(OmnichannelPostSellStatsStore::class, $store);

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $order->expected_sell_invoice,
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);
});

it('sell transaction bulk flag refresh decrements eligible kpi snapshot', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_03_120000_add_post_sell_flags_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $now = now();

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'SNAP-DECR',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $order = MarketplaceChannelOrder::query()->where('order_ref', 'SNAP-DECR')->first();
    expect($order->post_sell_shipped)->toBeTrue()
        ->and($order->has_sell_invoice)->toBeFalse();

    $store = app(OmnichannelPostSellStatsStore::class);
    $before = $store->countsForDashboard();
    expect($before['eligible_to_post'])->toBeGreaterThanOrEqual(1);

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $order->expected_sell_invoice,
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    $order->refresh();
    expect($order->has_sell_invoice)->toBeTrue();

    $after = $store->countsForDashboard();
    expect($after['eligible_to_post'])->toBe($before['eligible_to_post'] - 1);
});

it('reconcile post sell stats artisan alias rebuilds snapshot', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $now = now();

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'RECON-CMD',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    Artisan::call('omnichannel:reconcile-post-sell-stats');

    $counts = app(OmnichannelPostSellStatsStore::class)->countsForDashboard();
    expect($counts['eligible_to_post'])->toBeGreaterThanOrEqual(1)
        ->and($counts['stats_stale'])->toBeFalse();
});

it('maintains post sell flags on order save and transaction sell create', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_03_120000_add_post_sell_flags_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $now = now();

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'FLAG-ELIG',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $order = MarketplaceChannelOrder::query()->where('order_ref', 'FLAG-ELIG')->first();
    expect($order->post_sell_shipped)->toBeTrue()
        ->and($order->has_sell_invoice)->toBeFalse()
        ->and($order->expected_sell_invoice)->not->toBeNull();

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $order->expected_sell_invoice,
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    $order->refresh();
    expect($order->has_sell_invoice)->toBeTrue();
});

it('channel recount uses denormalized flags after backfill', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_03_120000_add_post_sell_flags_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $now = now();

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'FLAG-FAST-OK',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'FLAG-FAST-ERR',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => 0,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    Artisan::call('omnichannel:backfill-post-sell-flags');

    $recount = app(OmnichannelPostSellStatsChannelRecount::class);
    expect($recount->useDenormalizedFlags())->toBeTrue();

    $scan = app(OmnichannelPostSellStatsQuery::class)->computeCountsFromDatabase();
    $statsQuery = app(OmnichannelPostSellStatsQuery::class);
    $filter = app(OmnichannelSellPostOrderFilter::class);

    $eligibleList = $statsQuery->statsScopeQuery();
    $filter->constrainEligibleForPosting($eligibleList, true);

    $errorsList = $statsQuery->statsScopeQuery();
    $filter->apply($errorsList, OmnichannelSellPostOrderFilter::FILTER_BLOCKED, true);

    expect($scan['eligible_to_post'])->toBe($eligibleList->count())
        ->and($scan['errors'])->toBe($errorsList->count())
        ->and($scan['eligible_to_post'])->toBe(1)
        ->and($scan['errors'])->toBe(1);
});

it('reconcile post sell stats alias command matches refresh command', function () {
    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'ALIAS-ERR',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => 0,
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    Artisan::call('omnichannel:reconcile-post-sell-stats');

    $stats = app(OmnichannelPostSellStatsStore::class)->countsForDashboard();
    expect($stats['errors'])->toBe(1);
});

it('kpi flags require expected_sell_invoice for eligible and clear when jubelio queue blocks', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'native_marketplace_posted')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_03_140000_add_ops_bucket_and_kpi_flags_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $now = now();

    $missingInvoice = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'KPI-NO-INV',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);
    $missingInvoice->forceFill(['expected_sell_invoice' => null]);
    $missingFlags = app(\App\Services\Marketplace\MarketplaceChannelOrderPostSellFlags::class)
        ->computeForOrder($missingInvoice);

    expect($missingFlags['post_sell_kpi_eligible'])->toBeFalse()
        ->and($missingFlags['post_sell_kpi_error'])->toBeFalse();

    $jubelioOrder = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'KPI-JUB-BLOCK',
        'shop_ref' => 'tik-1',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);
    $invoice = (string) $jubelioOrder->expected_sell_invoice;
    \App\Models\Jubelioorder::query()->create([
        'jubelio_order_id' => 'jub-'.$jubelioOrder->order_ref,
        'source' => 4,
        'type' => 'SELL',
        'invoice' => $invoice,
        'status' => 0,
        'order_status' => 'SHIPPED',
    ]);
    $jubelioFlags = app(\App\Services\Marketplace\MarketplaceChannelOrderPostSellFlags::class)
        ->computeForOrder($jubelioOrder->fresh());

    expect($jubelioFlags['post_sell_kpi_eligible'])->toBeFalse()
        ->and($jubelioFlags['post_sell_kpi_error'])->toBeFalse();
});

it('backfill sets has_sell_invoice for tiktok TT invoice prefix', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_03_120000_add_post_sell_flags_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }

    config(['marketplace.post_sell.channels' => ['shopee', 'tiktok']]);

    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $now = now();

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => '7799TT',
        'shop_ref' => 'tik-77',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'TT-7799TT',
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    Artisan::call('omnichannel:backfill-post-sell-flags');

    $order = MarketplaceChannelOrder::query()->where('order_ref', '7799TT')->first();
    expect($order->has_sell_invoice)->toBeTrue()
        ->and($order->post_sell_kpi_eligible)->toBeFalse();
});

it('scoped native posted ids exclude jubelio submit type from posted kpi', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_03_120000_add_post_sell_flags_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }

    seedPostedChannelOrderPair('SCOPED-NATIVE', Transaction::SUBMIT_TYPE_MARKETPLACE);
    seedPostedChannelOrderPair('SCOPED-JUB', Transaction::SUBMIT_TYPE_JUBELIO);

    Artisan::call('omnichannel:backfill-post-sell-flags');

    $scan = app(OmnichannelPostSellStatsQuery::class)->computeCountsFromDatabase();
    expect($scan['posted'])->toBe(1);
});