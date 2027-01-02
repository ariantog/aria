<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Setting;
use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus;
use App\Services\PermissionGenerator;
use App\Services\TikTokShop\TikTokShopOAuthService;
use Illuminate\Http\Client\Request as TikTokRequest;
use Illuminate\Support\Facades\Http;

const CANCEL_ANSWER_REF = '587000000000000123';
const CANCEL_ANSWER_ID = '4035000000000000777';

/**
 * Terima / Tolak pembatalan on TikTok and Tokopedia, down to the HTTP request. The fake TikTok answers only
 * the addresses of TikTok's own SDK (`/return_refund/202309/cancellations/{cancel_id}/approve|reject`), so a
 * request to any other address fails as it would at TikTok.
 */
beforeEach(function () {
    config([
        'marketplace.webhook.unified_storage' => true,
        'tiktok_shop.driver' => 'live',
        'tiktok_shop.app_key' => 'test-app-key',
        'tiktok_shop.app_secret' => 'test-app-secret',
        'tiktok_shop.shop_cipher' => 'test-shop-cipher',
        'tiktok_shop.api_base_url' => 'https://open-api.tiktokglobalshop.com',
        'tiktok_shop.api_version' => '202309',
        'tiktok_shop.enrich_commerce_platform' => false,
    ]);
    Setting::query()->updateOrCreate(['slug' => TikTokShopOAuthService::OAUTH_SETTING_SLUG], [
        'group' => 'tiktok_shop',
        'name' => 'TikTok Shop OAuth',
        'value' => [
            'access_token' => 'live-access-token',
            'refresh_token' => 'refresh-token',
            'expires_at' => now()->addHours(2)->toIso8601String(),
        ],
    ]);
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    $this->admin = User::factory()->create();
    foreach ([
        '11' => ['order_id' => CANCEL_ANSWER_REF, 'cancel_id' => CANCEL_ANSWER_ID],
        'buyer_cancel_sync' => ['order_id' => CANCEL_ANSWER_REF, 'buyer_cancel_requested' => true],
    ] as $type => $data) {
        MarketplaceWebhookEvent::query()->create([
            'channel' => 'tiktok',
            'idempotency_key' => 'cancel-answer-'.$type,
            'event_type' => (string) $type,
            'order_ref' => CANCEL_ANSWER_REF,
            'signature_ok' => true,
            'payload' => ['data' => $data],
            'received_at' => now(),
        ]);
    }
    $this->order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => CANCEL_ANSWER_REF,
        'order_status' => 'AWAITING_SHIPMENT',
        'first_received_at' => now(),
        'last_event_at' => now(),
    ]);
    expect($this->order->fresh()->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL);
});

/**
 * @param  list<array{name: string, text: string}>|null  $reasons  Null: TikTok refuses the reasons call.
 * @param  array<string, mixed>|null  $refusal  TikTok's answer to approve / reject instead of success.
 */
function cancelAnswerFakeTikTok(?array $reasons = [], ?array $refusal = null, ?string $pendingId = null): void
{
    $open = true;
    Http::fake(function (TikTokRequest $request) use (&$open, $reasons, $refusal, $pendingId) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $decision = '/return_refund/202309/cancellations/'.($pendingId ?? CANCEL_ANSWER_ID);

        if (preg_match('#^/order/\d+/orders$#', $path) === 1) {
            return Http::response(['code' => 0, 'message' => 'Success', 'data' => ['orders' => [[
                'id' => CANCEL_ANSWER_REF,
                'status' => 'AWAITING_SHIPMENT',
                'is_buyer_request_cancel' => $open,
            ]]]]);
        }
        if ($path === '/return_refund/202309/cancellations/search') {
            return Http::response(['code' => 0, 'data' => ['cancellations' => $pendingId === null ? [] : [
                ['cancel_id' => 'OTHER', 'order_id' => 'ANOTHER-ORDER', 'cancel_status' => 'CANCELLATION_REQUEST_PENDING'],
                ['cancel_id' => 'CLOSED', 'order_id' => CANCEL_ANSWER_REF, 'cancel_status' => 'CANCELLATION_REQUEST_CANCELLED'],
                ['cancel_id' => $pendingId, 'order_id' => CANCEL_ANSWER_REF, 'cancel_status' => 'CANCELLATION_REQUEST_PENDING'],
            ]]]);
        }
        if ($path === '/return_refund/202309/reject_reasons') {
            return $reasons === null
                ? Http::response(['code' => 105005, 'message' => 'Access denied'], 401)
                : Http::response(['code' => 0, 'data' => ['reasons' => $reasons]]);
        }
        if (in_array($path, [$decision.'/approve', $decision.'/reject'], true)) {
            if (str_ends_with($path, '/reject') && blank($request->data()['reject_reason'] ?? null)) {
                return Http::response(['code' => 25001001, 'message' => 'reject_reason is required'], 400);
            }
            if ($refusal !== null) {
                return Http::response($refusal, 400);
            }
            $open = false;

            return Http::response(['code' => 0, 'message' => 'Success', 'data' => []]);
        }

        return Http::response(['code' => 36009009, 'message' => 'Invalid path'], 404);
    });
}

/** @param array<string, string> $data */
function cancelAnswerClick(string $answer, array $data = []): \Illuminate\Testing\TestResponse
{
    return test()->actingAs(test()->admin)
        ->from(route('omnichannel.orders.index', ['view' => 'orders', 'ops_bucket' => 'request_cancel']))
        ->post(route('omnichannel.orders.'.$answer.'-buyer-cancellation', ['channel' => 'tiktok', 'orderRef' => CANCEL_ANSWER_REF]), $data)
        ->assertRedirect();
}

/** @return list<TikTokRequest> */
function cancelAnswerSent(string $action): array
{
    return Http::recorded(fn (TikTokRequest $request) => str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/'.$action))
        ->map(fn (array $pair) => $pair[0])->values()->all();
}

/** TikTok's signature rule: path, sorted query and the body as sent, wrapped in the app secret. */
function cancelAnswerSignatureIsValid(TikTokRequest $request): bool
{
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
    $sign = $query['sign'];
    unset($query['sign']);
    ksort($query);
    $input = parse_url($request->url(), PHP_URL_PATH);
    foreach ($query as $key => $value) {
        $input .= $key.$value;
    }

    return $sign === hash_hmac('sha256', 'test-app-secret'.$input.$request->body().'test-app-secret', 'test-app-secret');
}

it('accepts the request at the address of that request, without a body', function () {
    cancelAnswerFakeTikTok();

    cancelAnswerClick('accept')->assertSessionMissing('error')->assertSessionHas('success');

    $sent = cancelAnswerSent('approve');
    expect($sent)->toHaveCount(1)
        ->and(parse_url($sent[0]->url(), PHP_URL_PATH))->toBe('/return_refund/202309/cancellations/'.CANCEL_ANSWER_ID.'/approve')
        ->and($sent[0]->url())->toContain('shop_cipher=test-shop-cipher')
        ->and($sent[0]->body())->toBe('')
        ->and(cancelAnswerSignatureIsValid($sent[0]))->toBeTrue();
});

it('asks for a reason before it rejects, then sends the picked one', function () {
    cancelAnswerFakeTikTok([
        ['name' => 'reason_packed', 'text' => 'Pesanan sudah dikemas'],
        ['name' => 'reason_agreed', 'text' => 'Sudah sepakat dengan pembeli'],
    ]);

    cancelAnswerClick('reject')->assertSessionMissing('error')->assertSessionMissing('success')
        ->assertSessionHas('cancelRejectReasonChoice');
    expect(cancelAnswerSent('reject'))->toBe([]);

    $this->get(route('omnichannel.orders.index', ['view' => 'orders', 'ops_bucket' => 'request_cancel']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-reject-reason-form"', false)
        ->assertSee('<option value="reason_packed"', false)
        ->assertSee('Sudah sepakat dengan pembeli');

    cancelAnswerClick('reject', ['reject_reason' => 'reason_agreed'])->assertSessionMissing('error')->assertSessionHas('success');

    $sent = cancelAnswerSent('reject');
    expect($sent)->toHaveCount(1)
        ->and(parse_url($sent[0]->url(), PHP_URL_PATH))->toBe('/return_refund/202309/cancellations/'.CANCEL_ANSWER_ID.'/reject')
        ->and($sent[0]->data())->toBe(['reject_reason' => 'reason_agreed'])
        ->and(cancelAnswerSignatureIsValid($sent[0]))->toBeTrue()
        ->and(MarketplaceChannelOrder::query()->find($this->order->id)->workflow_status)
        ->not->toBe(MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL);
});

it('sends the only reason TikTok offers without asking', function () {
    cancelAnswerFakeTikTok([['name' => 'reason_packed', 'text' => 'Pesanan sudah dikemas']]);

    cancelAnswerClick('reject')->assertSessionMissing('cancelRejectReasonChoice')->assertSessionHas('success');

    expect(cancelAnswerSent('reject')[0]->data())->toBe(['reject_reason' => 'reason_packed']);
});

it('rejects nothing and says why when TikTok does not give the reasons', function () {
    cancelAnswerFakeTikTok(null);

    cancelAnswerClick('reject')->assertSessionHas('error', fn (string $message) => str_contains($message, 'alasan penolakan')
        && str_contains($message, 'Access denied'));

    expect(cancelAnswerSent('reject'))->toBe([]);
});

it('shows what TikTok answered when it refuses', function () {
    cancelAnswerFakeTikTok(refusal: ['code' => 25001002, 'message' => 'Cancellation request expired']);

    cancelAnswerClick('accept')->assertSessionHas('error', fn (string $message) => str_contains($message, 'Cancellation request expired'));
});

it('uses the open request TikTok lists for the order over the id of an older webhook', function () {
    cancelAnswerFakeTikTok(pendingId: '4035000000000000999');

    cancelAnswerClick('accept')->assertSessionHas('success');

    expect(parse_url(cancelAnswerSent('approve')[0]->url(), PHP_URL_PATH))->toBe('/return_refund/202309/cancellations/4035000000000000999/approve');
});
