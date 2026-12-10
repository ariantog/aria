<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWebhookEvent;
use App\Models\ShopeePushInbox;
use App\Models\TikTokShopWebhookInbox;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceWebhookInboxQuery;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    config(['marketplace.webhook.unified_storage' => true]);
});

it('dedupes tiktok webhook events by idempotency key', function () {
    $recorder = app(MarketplaceWebhookRecorder::class);
    $payload = [
        'type' => 1,
        'tts_notification_id' => 'dedupe-tts-1',
        'shop_id' => '100',
        'data' => [
            'order_id' => 'ORD-TT-1',
            'order_status' => 'UNPAID',
        ],
    ];

    $recorder->recordTikTok($payload, true);
    $recorder->recordTikTok($payload, true);

    expect(MarketplaceWebhookEvent::count())->toBe(1)
        ->and(MarketplaceWebhookEvent::query()->value('idempotency_key'))
        ->toBe('tiktok:dedupe-tts-1');
});

it('upserts marketplace channel order only on first distinct event', function () {
    $recorder = app(MarketplaceWebhookRecorder::class);
    $base = [
        'type' => 1,
        'tts_notification_id' => 'upsert-tts-1',
        'shop_id' => '200',
        'data' => [
            'order_id' => 'ORD-UPSERT',
            'order_status' => 'UNPAID',
        ],
    ];

    $recorder->recordTikTok($base, true);

    $dup = $base;
    $dup['tts_notification_id'] = 'upsert-tts-2';
    $dup['data']['order_status'] = 'AWAITING_SHIPMENT';
    $recorder->recordTikTok($dup, true);

    expect(MarketplaceWebhookEvent::count())->toBe(2);

    $order = MarketplaceChannelOrder::query()
        ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
        ->where('order_ref', 'ORD-UPSERT')
        ->first();

    expect($order)->not->toBeNull()
        ->and($order->order_status)->toBe('AWAITING_SHIPMENT')
        ->and($order->shop_ref)->toBe('200');
});

it('prunes webhook events older than retention with dry-run and delete', function () {
    config(['marketplace.webhook.events_retention_days' => 90]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => 'tiktok',
        'idempotency_key' => 'tiktok:old-1',
        'event_type' => '1',
        'shop_ref' => null,
        'order_ref' => null,
        'order_status' => null,
        'signature_ok' => true,
        'payload' => ['type' => 1],
        'received_at' => now()->subDays(120),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => 'tiktok',
        'idempotency_key' => 'tiktok:recent-1',
        'event_type' => '1',
        'shop_ref' => null,
        'order_ref' => null,
        'order_status' => null,
        'signature_ok' => true,
        'payload' => ['type' => 1],
        'received_at' => now()->subDays(5),
    ]);

    Artisan::call('marketplace:prune-webhook-events', ['--dry-run' => true]);
    expect(MarketplaceWebhookEvent::count())->toBe(2);

    Artisan::call('marketplace:prune-webhook-events', ['--days' => 90]);
    expect(MarketplaceWebhookEvent::count())->toBe(1)
        ->and(MarketplaceWebhookEvent::query()->value('idempotency_key'))->toBe('tiktok:recent-1');
});

it('prunes legacy shopee and tiktok inbox tables by created_at', function () {
    if (! Schema::hasTable('shopee_push_inbox') || ! Schema::hasTable('tiktok_shop_webhook_inbox')) {
        $this->markTestSkipped('legacy inbox migrations not loaded');
    }

    ShopeePushInbox::query()->create([
        'shop_id' => 1,
        'push_code' => 3,
        'ordersn' => 'OLD-SHOP',
        'order_status' => 'SHIPPED',
        'signature_ok' => true,
        'payload' => ['code' => 3],
        'created_at' => now()->subDays(120),
    ]);
    ShopeePushInbox::query()->create([
        'shop_id' => 1,
        'push_code' => 3,
        'ordersn' => 'NEW-SHOP',
        'order_status' => 'UNPAID',
        'signature_ok' => true,
        'payload' => ['code' => 3],
        'created_at' => now()->subDays(5),
    ]);

    TikTokShopWebhookInbox::query()->create([
        'tts_notification_id' => 'old-tts',
        'event_type' => 1,
        'signature_ok' => true,
        'payload' => ['type' => 1],
        'created_at' => now()->subDays(120),
    ]);
    TikTokShopWebhookInbox::query()->create([
        'tts_notification_id' => 'new-tts',
        'event_type' => 1,
        'signature_ok' => true,
        'payload' => ['type' => 1],
        'created_at' => now()->subDays(5),
    ]);

    Artisan::call('marketplace:prune-webhook-events', ['--days' => 90]);

    expect(ShopeePushInbox::count())->toBe(1)
        ->and(ShopeePushInbox::query()->value('ordersn'))->toBe('NEW-SHOP')
        ->and(TikTokShopWebhookInbox::count())->toBe(1)
        ->and(TikTokShopWebhookInbox::query()->value('tts_notification_id'))->toBe('new-tts');
});

it('persists tiktok webhook without tts_notification_id using body hash idempotency', function () {
    $recorder = app(MarketplaceWebhookRecorder::class);
    $payload = [
        'type' => 99,
        'shop_id' => '100',
        'data' => ['ping' => true],
    ];
    $raw = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
    $expectedKey = MarketplaceWebhookRecorder::tikTokBodyIdempotencyKey($raw);

    $recorder->recordTikTok($payload, true);
    $recorder->recordTikTok($payload, true);

    expect(MarketplaceWebhookEvent::count())->toBe(1)
        ->and(MarketplaceWebhookEvent::query()->value('idempotency_key'))->toBe($expectedKey)
        ->and(MarketplaceWebhookEvent::query()->value('order_ref'))->toBeNull();
});

it('does not write unified tables when unified storage is disabled', function () {
    config(['marketplace.webhook.unified_storage' => false]);

    app(MarketplaceWebhookRecorder::class)->recordTikTok([
        'tts_notification_id' => 'off-1',
        'data' => ['order_id' => 'X'],
    ]);

    expect(MarketplaceWebhookEvent::count())->toBe(0);
});

it('applies tiktok cancelled webhook to channel order and drops unprocessed list', function () {
    $recorder = app(MarketplaceWebhookRecorder::class);
    $orderRef = '587641805274776784';

    $recorder->recordTikTok([
        'type' => 1,
        'tts_notification_id' => 'tiktok-await-1',
        'shop_id' => '32327',
        'data' => [
            'order_id' => $orderRef,
            'order_status' => 'AWAITING_SHIPMENT',
        ],
    ], true);

    $recorder->recordTikTok([
        'type' => 1,
        'tts_notification_id' => 'tiktok-cancel-1',
        'shop_id' => '32327',
        'data' => [
            'order_id' => $orderRef,
            'order_status' => 'CANCELLED',
        ],
    ], true);

    $order = MarketplaceChannelOrder::query()
        ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
        ->where('order_ref', $orderRef)
        ->first();

    expect($order)->not->toBeNull()
        ->and($order->order_status)->toBe('CANCELLED');

    if (Schema::hasColumn('marketplace_channel_orders', 'ops_bucket_code')) {
        expect($order->ops_bucket_code)->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_CANCELLED);
    }

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($ops->resolveOpsBucketCodeForOrder($order->fresh()))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_CANCELLED);

    $now = now();
    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $filters = $inbox->parseFilters(Request::create('/', 'GET', [
        'view' => 'orders',
        'date_from' => $now->copy()->subDays(7)->format('Y-m-d'),
        'date_to' => $now->format('Y-m-d'),
    ]));

    $unprocessedRefs = $inbox->ordersQuery($filters)->pluck('order_ref')->all();

    expect($unprocessedRefs)->not->toContain($orderRef);
});

it('replays tiktok channel order upsert when webhook event row existed before summary applied', function () {
    $recorder = app(MarketplaceWebhookRecorder::class);
    $orderRef = 'TT-CANCEL-REPLAY';

    $recorder->recordTikTok([
        'type' => 1,
        'tts_notification_id' => 'tiktok-await-replay',
        'shop_id' => '99',
        'data' => [
            'order_id' => $orderRef,
            'order_status' => 'AWAITING_SHIPMENT',
        ],
    ], true);

    $cancelPayload = [
        'type' => 1,
        'tts_notification_id' => 'tiktok-cancel-replay',
        'shop_id' => '99',
        'data' => [
            'order_id' => $orderRef,
            'order_status' => 'CANCELLED',
        ],
    ];

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'idempotency_key' => MarketplaceWebhookRecorder::tikTokIdempotencyKey('tiktok-cancel-replay'),
        'event_type' => '1',
        'shop_ref' => '99',
        'order_ref' => $orderRef,
        'order_status' => 'CANCELLED',
        'signature_ok' => true,
        'payload' => $cancelPayload,
        'received_at' => now(),
    ]);

    expect(MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->value('order_status'))
        ->toBe('AWAITING_SHIPMENT');

    $recorder->recordTikTok($cancelPayload, true);

    expect(MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->value('order_status'))
        ->toBe('CANCELLED');
});

it('reapplies terminal cancel when summary last_webhook_event_id was advanced without status change', function () {
    $orderRef = 'TT-CANCEL-LAG-POINTER';
    $cancelPayload = [
        'type' => 1,
        'tts_notification_id' => 'tiktok-cancel-lag',
        'shop_id' => '77',
        'data' => [
            'order_id' => $orderRef,
            'order_status' => 'CANCELLED',
        ],
    ];

    $awaitingEvent = MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'idempotency_key' => 'tiktok:await-lag',
        'event_type' => '1',
        'shop_ref' => '77',
        'order_ref' => $orderRef,
        'order_status' => 'AWAITING_SHIPMENT',
        'signature_ok' => true,
        'payload' => ['type' => 1, 'data' => ['order_id' => $orderRef, 'order_status' => 'AWAITING_SHIPMENT']],
        'received_at' => now()->subDay(),
    ]);

    $cancelEvent = MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'idempotency_key' => MarketplaceWebhookRecorder::tikTokIdempotencyKey('tiktok-cancel-lag'),
        'event_type' => '1',
        'shop_ref' => '77',
        'order_ref' => $orderRef,
        'order_status' => 'CANCELLED',
        'signature_ok' => true,
        'payload' => $cancelPayload,
        'received_at' => now()->subDay(),
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '77',
        'order_status' => 'AWAITING_SHIPMENT',
        'last_webhook_event_id' => $cancelEvent->id,
        'last_event_at' => now()->subDay(),
        'first_received_at' => now()->subDays(2),
        'marketplace_ordered_at' => now()->subDays(2),
    ]);

    app(MarketplaceWebhookRecorder::class)->recordTikTok($cancelPayload, true);

    expect(MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->value('order_status'))
        ->toBe('CANCELLED')
        ->and((int) MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->value('last_webhook_event_id'))
        ->toBe((int) $cancelEvent->id)
        ->and((int) $awaitingEvent->id)->toBeGreaterThan(0);
});