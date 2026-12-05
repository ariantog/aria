<?php

use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\OmnichannelMarkOrderFinishedService;
use App\Services\PermissionGenerator;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');

    $paths = [
        'database/migrations/2026_12_03_140000_add_ops_bucket_and_kpi_flags_to_marketplace_channel_orders.php',
        'database/migrations/2026_12_05_210000_add_ops_manually_finished_columns_to_marketplace_channel_orders.php',
    ];
    foreach ($paths as $path) {
        $this->artisan('migrate', ['--path' => $path]);
    }
});

it('qualifies shopee TO_RETURN without native sell posted', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'TO-RETURN-ELIG-1',
        'order_status' => 'TO_RETURN',
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $service = app(OmnichannelMarkOrderFinishedService::class);

    expect($service->qualifiesForMarkFinished($order))->toBeTrue()
        ->and($service->qualifyingStatuses('shopee'))->toContain('TO_RETURN');
});

it('normalizes TO RETURN with space for qualification', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'TO-RETURN-SPACE-1',
        'order_status' => 'TO RETURN',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    expect(app(OmnichannelMarkOrderFinishedService::class)->qualifiesForMarkFinished($order))->toBeTrue();
});

it('rejects when native sell already posted', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'TO-RETURN-POSTED-1',
        'order_status' => 'TO_RETURN',
        'posted_transaction_id' => 99001,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    expect(app(OmnichannelMarkOrderFinishedService::class)->qualifiesForMarkFinished($order))->toBeFalse();
});

it('marks order finished and moves ops bucket to completed', function () {
    Permission::findOrCreate('omnichannel-orders-mark-finished', 'web');

    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders-mark-finished');

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => '261203UPN7XP6R',
        'order_status' => 'TO_RETURN',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($ops->resolveOpsBucketCodeForOrder($order->fresh()))->toBeNull();

    $this->actingAs($user)
        ->post(route('omnichannel.orders.bulk-mark-finished'), [
            'rows' => [
                ['channel' => 'shopee', 'order_ref' => '261203UPN7XP6R', 'shop_ref' => ''],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    expect($order->ops_manually_finished_at)->not->toBeNull()
        ->and($order->ops_manually_finished_by)->toBe($user->id)
        ->and($ops->resolveOpsBucketCodeForOrder($order))->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED)
        ->and($order->ops_bucket_code)->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED);
});

it('denies mark finished without permission', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'TO-RETURN-403',
        'order_status' => 'TO_RETURN',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.bulk-mark-finished'), [
            'rows' => [
                ['channel' => 'shopee', 'order_ref' => 'TO-RETURN-403', 'shop_ref' => ''],
            ],
        ])
        ->assertForbidden();
});

it('excludes manually finished order from unprocessed and need_awb list filters', function () {
    User::factory()->create();
    $user = User::factory()->create();

    $orderRef = 'TO-RETURN-LIST-1';
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'order_status' => 'TO_RETURN',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $ops = app(MarketplaceChannelOrderOpsBucket::class);

    $inBucket = function (string $bucket) use ($ops, $orderRef): bool {
        $query = \App\Models\MarketplaceChannelOrder::query()->where('order_ref', $orderRef);
        $ops->applyOpsBucketFilter($query, $bucket, 'all', false);

        return $query->exists();
    };

    expect($inBucket(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED))->toBeFalse()
        ->and($inBucket(MarketplaceChannelOrderOpsBucket::BUCKET_NEED_AWB_PRINT))->toBeFalse();

    app(OmnichannelMarkOrderFinishedService::class)->markFinished($user, $order->fresh());
    $order->refresh();

    expect($order->ops_manually_finished_at)->not->toBeNull()
        ->and($ops->resolveOpsBucketCodeForOrder($order))->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED)
        ->and($inBucket(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED))->toBeFalse()
        ->and($inBucket(MarketplaceChannelOrderOpsBucket::BUCKET_NEED_AWB_PRINT))->toBeFalse();

    $completedCached = \App\Models\MarketplaceChannelOrder::query()->where('order_ref', $orderRef);
    $ops->applyOpsBucketFilter($completedCached, MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED, 'all', true);
    expect($completedCached->exists())->toBeTrue();

    $completedLive = \App\Models\MarketplaceChannelOrder::query()->where('order_ref', $orderRef);
    $ops->applyOpsBucketFilter($completedLive, MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED, 'all', false);
    expect($completedLive->exists())->toBeTrue();
});

it('registers omnichannel-orders-mark-finished via permission generator', function () {
    expect(Permission::query()->where('name', 'omnichannel-orders-mark-finished')->exists())->toBeTrue();
});