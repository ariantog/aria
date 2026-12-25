<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubelioorder;
use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Transaction;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelPostSellItemMatcher;
use App\Services\Marketplace\OmnichannelPostSellStatsClassifier;
use App\Services\Marketplace\OmnichannelPostSellStatsQuery;
use App\Services\Marketplace\OmnichannelSellPostOrderFilter;
use App\Services\Marketplace\OmnichannelSettingStore;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;
use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.batch_size' => 10,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
    ]);
});

function seedNativePostFixture(array $orderOverrides = []): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'NATIVE-SKU-1',
        'price' => 50000,
        'shopee_item_id' => 88001,
        'shopee_model_id' => 99001,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        '9001',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $defaultRef = $orderOverrides['order_ref'] ?? '241128ABC';

    MarketplaceOrderShadow::query()->updateOrCreate(
        [
            'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
            'external_order_sn' => $defaultRef,
        ],
        [
            'shop_id' => 9001,
            'channel_status' => 'SHIPPED',
            'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
            'line_summary' => [
                'lines' => [
                    [
                        'sku' => 'NATIVE-SKU-1',
                        'qty' => 2,
                        'amount' => 100000,
                        'shopee_item_id' => (int) $item->shopee_item_id,
                        'shopee_model_id' => (int) $item->shopee_model_id,
                    ],
                ],
            ],
            'last_event_at' => now(),
        ],
    );

    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras(array_merge([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $defaultRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ], $orderOverrides)));

    app(\App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order->fresh());
    $order = $order->fresh();

    return compact('warehouse', 'customer', 'item', 'order');
}

it('default post_sell channels include tiktok for tokopedia ingress', function () {
    expect(config('marketplace.post_sell.channels'))->toContain('shopee')
        ->and(config('marketplace.post_sell.channels'))->toContain('tiktok');
});

it('eligibility allows tiktok channel on allowlist', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'commerce_platform' => 'TOKOPEDIA',
        'order_ref' => 'TKP-ALLOW',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => 1,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    expect(app(OmnichannelPostSellEligibility::class)->passesChannelAllowlist($order))->toBeTrue();
});

it('matches tokopedia ingress lines via tiktok link columns', function () {
    $item = Item::factory()->create([
        'tiktok_shop_product_id' => 'PROD-TKP-900',
        'tiktok_shop_sku_id' => 'SKU-TKP-900',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    $result = app(OmnichannelPostSellItemMatcher::class)->match('tiktok', [
        [
            'tiktok_shop_product_id' => 'PROD-TKP-900',
            'tiktok_shop_sku_id' => 'SKU-TKP-900',
            'qty' => 2,
            'amount' => 100000,
        ],
    ]);

    expect($result['error'])->toBeNull()
        ->and($result['items'])->toHaveCount(1)
        ->and($result['items'][0]['itemId'])->toBe($item->id);
});

it('native tiktok matcher uses marketplace line amount not catalog price', function () {
    $item = Item::factory()->create([
        'code' => 'GLOVE-01-BLACK-L',
        'price' => 109000,
        'tiktok_shop_product_id' => 'PROD-GLOVE',
        'tiktok_shop_sku_id' => 'SKU-GLOVE',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    $result = app(OmnichannelPostSellItemMatcher::class)->match('tiktok', [
        [
            'sku' => 'GLOVE-01-BLACK-L',
            'tiktok_shop_product_id' => 'PROD-GLOVE',
            'tiktok_shop_sku_id' => 'SKU-GLOVE',
            'qty' => 1,
            'amount' => 98843,
        ],
    ]);

    expect($result['error'])->toBeNull()
        ->and($result['items'])->toHaveCount(1)
        ->and($result['items'][0]['itemId'])->toBe($item->id)
        ->and($result['items'][0]['price'])->toBe(98843.0)
        ->and($result['items'][0]['subtotal'])->toBe(98843.0);
});

it('eligibility accepts siap kirim gate via handoff without awb_printed_at', function () {
    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => 'shopee',
        'order_ref' => 'SHIP-NO-AWB',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => 1,
        'awb_printed_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]));

    config(['marketplace.post_sell.gate' => 'shipped']);
    $eligibility = app(OmnichannelPostSellEligibility::class);

    expect($eligibility->passesGate($order))->toBeTrue();
});

it('gate mode is always shipped even when settings stored awb_printed', function () {
    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_POST_SELL_GATE,
        OmnichannelSettingStore::POST_SELL_GATE_AWB_PRINTED,
    );

    $store = app(OmnichannelSettingStore::class);
    expect(app(OmnichannelPostSellEligibility::class)->gateMode())->toBe('shipped')
        ->and($store->resolvePostSellGate())->toBe('shipped')
        ->and($store->getString(OmnichannelSettingStore::KEY_POST_SELL_GATE))->toBe('shipped');
});

it('eligibility rejects unshipped shopee order under shipped gate', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'NOT-SHIP',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => 1,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $eligibility = app(OmnichannelPostSellEligibility::class);
    config(['marketplace.post_sell.gate' => 'shipped']);

    expect($eligibility->passesGate($order))->toBeFalse();
});

it('eligibility rejects ready_to_ship with awb_printed_at only under shipped gate', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'AWB-NO-SHIP',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => 1,
        'awb_printed_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    expect(app(OmnichannelPostSellEligibility::class)->passesGate($order))->toBeFalse();
});

it('dry run does not create a transaction', function () {
    seedNativePostFixture();
    config(['marketplace.post_sell.dry_run' => true]);

    $stats = app(OmnichannelShippedOrderPoster::class)->runBatch(null, 5, true);

    expect($stats['dry_run'])->toBe(1)
        ->and(Transaction::query()->where('invoice', 'SP-241128ABC')->exists())->toBeFalse();
});

it('ignores env dry run when post sells master is enabled unless cli forces dry run', function () {
    seedNativePostFixture();
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => true,
    ]);

    expect(app(OmnichannelPostSellEligibility::class)->configDryRun())->toBeFalse();

    $live = app(OmnichannelShippedOrderPoster::class)->runBatch(null, 5, false);
    expect($live['dry_run'])->toBe(0)
        ->and($live['posted'])->toBe(1);

    $order = createPostSellKpiEligibleOrder(['order_ref' => '241128DRY2']);
    $shadow = app(OmnichannelShippedOrderPoster::class)->runBatch(null, 5, true, '241128DRY2');
    expect($shadow['dry_run'])->toBe(1)
        ->and($order->fresh()->posted_transaction_id)->toBe(0);
});

it('posts sell and marks channel order posted', function () {
    ['order' => $order] = seedNativePostFixture();

    $stats = app(OmnichannelShippedOrderPoster::class)->runUntilDrained(null, 5, 500, false);

    expect($stats['posted'])->toBe(1);

    $txn = Transaction::query()->where('invoice', 'SP-241128ABC')->first();
    expect($txn)->not->toBeNull()
        ->and((int) $txn->submit_type)->toBe(Transaction::SUBMIT_TYPE_MARKETPLACE);

    $order->refresh();
    expect((int) $order->posted_transaction_id)->toBe((int) $txn->id)
        ->and($order->posted_at)->not->toBeNull();
});

it('clears reservation ledger when native sell posts', function () {
    ['warehouse' => $warehouse, 'item' => $item, 'order' => $order] = seedNativePostFixture();

    WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->update(['on_order' => 2]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $order->order_ref,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);

    expect($result['posted'])->toBeTrue()
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', $order->order_ref)->count())->toBe(0)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(0.0);
});

it('skips duplicate invoice', function () {
    ['warehouse' => $warehouse, 'customer' => $customer, 'order' => $order] = seedNativePostFixture();

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-241128ABC',
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
    ]);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);

    expect($result['skipped'])->toBeTrue()
        ->and($result['posted'])->toBeFalse();
});

it('fails when shopee line has no linked item for model_id', function () {
    seedNativePostFixture();

    MarketplaceOrderShadow::query()
        ->where('external_order_sn', '241128ABC')
        ->update([
            'line_summary' => [
                'lines' => [
                    [
                        'sku' => 'NATIVE-SKU-1',
                        'qty' => 1,
                        'amount' => 50000,
                        'shopee_item_id' => 88001,
                        'shopee_model_id' => 99999,
                    ],
                ],
            ],
        ]);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder(
        MarketplaceChannelOrder::query()->where('order_ref', '241128ABC')->first(),
        false,
    );

    expect($result['posted'])->toBeFalse()
        ->and($result['error'])->toContain('SKU belum terhubung Shopee')
        ->and($result['error'])->toContain('99999');
});

it('fails when item exists by sku but shopee link columns are empty', function () {
    ['order' => $order] = seedNativePostFixture();

    Item::query()->where('code', 'NATIVE-SKU-1')->update([
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    MarketplaceOrderShadow::query()
        ->where('external_order_sn', '241128ABC')
        ->update([
            'line_summary' => [
                'lines' => [
                    ['sku' => 'NATIVE-SKU-1', 'qty' => 2, 'amount' => 100000],
                ],
            ],
        ]);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);

    expect($result['posted'])->toBeFalse()
        ->and($result['error'])->toContain('SKU belum terhubung Shopee');
});

it('artisan command requires enable or dry-run', function () {
    config(['marketplace.post_sell.enabled' => false, 'marketplace.post_sell.dry_run' => false]);

    Artisan::call('omnichannel:post-shipped-orders');
    expect(Artisan::output())->toContain('OMNICHANNEL_POST_SELLS');

    $dryExit = Artisan::call('omnichannel:post-shipped-orders', ['--dry-run' => true]);
    $dryOutput = Artisan::output();

    expect($dryExit)->toBe(0)
        ->and($dryOutput)->toContain('SELL gate=')
        ->and($dryOutput)->toContain('Eligible KPI may still rise');
});

it('batch candidate query skips blocked unposted rows and posts eligible only', function () {
    $fixture = seedNativePostFixture([
        'order_ref' => '261129ELIGIBLE',
        'order_status' => 'COMPLETED',
        'last_event_at' => now()->subMinute(),
    ]);

    MarketplaceOrderShadow::query()->where('external_order_sn', '241128ABC')->delete();
    MarketplaceOrderShadow::query()->updateOrCreate(
        [
            'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
            'external_order_sn' => '261129ELIGIBLE',
        ],
        [
            'shop_id' => 9001,
            'channel_status' => 'COMPLETED',
            'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
            'line_summary' => [
                'lines' => [
                    [
                        'sku' => 'NATIVE-SKU-1',
                        'qty' => 1,
                        'amount' => 50000,
                        'shopee_item_id' => 88001,
                        'shopee_model_id' => 99001,
                    ],
                ],
            ],
            'last_event_at' => now(),
        ],
    );

    $blockedAt = now()->subDays(2);
    foreach (range(1, 30) as $i) {
        createMarketplaceChannelOrder([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'order_ref' => 'BLOCKED-'.$i,
            'shop_ref' => '9001',
            'order_status' => 'PROCESSED',
            'aria_warehouse_id' => $fixture['warehouse']->id,
            'last_event_at' => $blockedAt->copy()->subMinutes($i),
            'first_received_at' => $blockedAt,
            'marketplace_ordered_at' => $blockedAt,
        ]);
    }

    $stats = app(OmnichannelShippedOrderPoster::class)->runUntilDrained(null, 25, 500, false);

    expect($stats['processed'])->toBe(1)
        ->and($stats['posted'])->toBe(1)
        ->and($stats['skipped'])->toBe(0)
        ->and($stats['batches'])->toBeGreaterThanOrEqual(1)
        ->and(Transaction::query()->where('invoice', 'SP-261129ELIGIBLE')->exists())->toBeTrue();
});

it('cron default posts up to two sells per artisan run without drain flag', function () {
    config([
        'marketplace.post_sell.batch_size' => 2,
    ]);

    $fixture = seedNativePostFixture();
    $warehouse = $fixture['warehouse'];
    MarketplaceChannelOrder::query()->where('order_ref', '241128ABC')->delete();
    MarketplaceOrderShadow::query()->where('external_order_sn', '241128ABC')->delete();

    foreach (['CRON-A', 'CRON-B', 'CRON-C'] as $ref) {
        MarketplaceOrderShadow::create([
            'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
            'shop_id' => 9001,
            'external_order_sn' => $ref,
            'channel_status' => 'COMPLETED',
            'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
            'line_summary' => [
                'lines' => [
                    [
                        'sku' => 'NATIVE-SKU-1',
                        'qty' => 1,
                        'amount' => 50000,
                        'shopee_item_id' => 88001,
                        'shopee_model_id' => 99001,
                    ],
                ],
            ],
            'last_event_at' => now(),
        ]);

        $row = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'order_ref' => $ref,
            'shop_ref' => '9001',
            'order_status' => 'COMPLETED',
            'aria_warehouse_id' => $warehouse->id,
            'last_event_at' => now()->subMinutes(5),
            'first_received_at' => now()->subHour(),
            'marketplace_ordered_at' => now()->subHour(),
        ]));
        app(\App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($row->fresh());
    }

    Artisan::call('omnichannel:post-shipped-orders');

    expect(Transaction::query()->whereIn('invoice', ['SP-CRON-A', 'SP-CRON-B', 'SP-CRON-C'])->count())->toBe(2);

    Artisan::call('omnichannel:post-shipped-orders', ['--drain' => true]);

    expect(Transaction::query()->whereIn('invoice', ['SP-CRON-A', 'SP-CRON-B', 'SP-CRON-C'])->count())->toBe(3);
});

it('drain loop posts all eligible rows in one artisan run despite blocked backlog', function () {
    config(['marketplace.post_sell.batch_size' => 2, 'marketplace.post_sell.max_per_run' => 50]);

    $fixture = seedNativePostFixture();
    $warehouse = $fixture['warehouse'];
    MarketplaceChannelOrder::query()->where('order_ref', '241128ABC')->delete();
    MarketplaceOrderShadow::query()->where('external_order_sn', '241128ABC')->delete();

    $blockedAt = now()->subDays(2);

    foreach (range(1, 20) as $i) {
        createMarketplaceChannelOrder([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'order_ref' => 'BLOCK-'.$i,
            'shop_ref' => '9001',
            'order_status' => 'PROCESSED',
            'aria_warehouse_id' => $warehouse->id,
            'last_event_at' => $blockedAt->copy()->subMinutes($i),
            'first_received_at' => $blockedAt,
            'marketplace_ordered_at' => $blockedAt,
        ]);
    }

    foreach (['DRAIN-A', 'DRAIN-B', 'DRAIN-C'] as $ref) {
        MarketplaceOrderShadow::create([
            'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
            'shop_id' => 9001,
            'external_order_sn' => $ref,
            'channel_status' => 'COMPLETED',
            'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
            'line_summary' => [
                'lines' => [
                    [
                        'sku' => 'NATIVE-SKU-1',
                        'qty' => 1,
                        'amount' => 50000,
                        'shopee_item_id' => 88001,
                        'shopee_model_id' => 99001,
                    ],
                ],
            ],
            'last_event_at' => now(),
        ]);

        $row = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'order_ref' => $ref,
            'shop_ref' => '9001',
            'order_status' => 'COMPLETED',
            'aria_warehouse_id' => $warehouse->id,
            'last_event_at' => now()->subMinutes(5),
            'first_received_at' => now()->subHour(),
            'marketplace_ordered_at' => now()->subHour(),
        ]));
        app(\App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($row->fresh());
    }

    $stats = app(OmnichannelShippedOrderPoster::class)->runUntilDrained(null, 2, 50, false);

    expect($stats['posted'])->toBe(3)
        ->and($stats['batches'])->toBeGreaterThanOrEqual(2)
        ->and(Transaction::query()->whereIn('invoice', ['SP-DRAIN-A', 'SP-DRAIN-B', 'SP-DRAIN-C'])->count())->toBe(3);
});

it('posts despite pending native jubelio sell queue row after cutover', function () {
    seedNativePostFixture();

    Jubelioorder::create([
        'jubelio_order_id' => 'queue-block-native',
        'source' => 4,
        'invoice' => 'SP-241128ABC',
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
    ]);

    $stats = app(OmnichannelShippedOrderPoster::class)->runUntilDrained(null, 25, 500, false, '241128ABC');

    expect($stats['posted'])->toBe(1)
        ->and(Transaction::where('invoice', 'SP-241128ABC')->count())->toBe(1);
});

it('reconciles channel order when sell invoice already exists without posted_transaction_id', function () {
    $fixture = seedNativePostFixture([
        'order_ref' => '261202RECON',
        'order_status' => 'COMPLETED',
        'posted_transaction_id' => 0,
    ]);

    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-261202RECON',
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
        'sender_id' => $fixture['warehouse']->id,
        'receiver_id' => $fixture['customer']->id,
    ]);

    $order = $fixture['order']->fresh();

    expect(app(OmnichannelPostSellEligibility::class)->isEligibleForPosting($order))->toBeFalse();

    Artisan::call('omnichannel:post-shipped-orders', ['--drain' => true]);

    $order->refresh();

    expect((int) $order->posted_transaction_id)->toBe($txn->id)
        ->and(Artisan::output())->toContain('Reconciled');

    $classifier = app(OmnichannelPostSellStatsClassifier::class);
    expect($classifier->classify($order->fresh()))->toBeNull();

    $counts = app(OmnichannelPostSellStatsQuery::class)->computeCountsFromDatabase();
    expect($counts['eligible_to_post'])->toBe(0)
        ->and($counts['posted'])->toBe(0);
});

it('eligible list filter excludes orders with existing sell invoice across known shopee prefixes', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => '261202FLEXI',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-261202FLEXI',
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
    ]);

    $eligibleIds = MarketplaceChannelOrder::query()
        ->tap(fn ($q) => app(OmnichannelSellPostOrderFilter::class)->apply($q, OmnichannelSellPostOrderFilter::FILTER_ELIGIBLE))
        ->pluck('id')
        ->all();

    expect($eligibleIds)->not->toContain($order->id);
});
