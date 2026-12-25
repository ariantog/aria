<?php

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Marketplace\MarketplaceWebhookInboxQuery;
use App\Services\Marketplace\OmnichannelSellPostOrderFilter;
use Illuminate\Http\Request;

beforeEach(function () {
    $this->user = User::factory()->create(['id' => 1]);
});

it('filters transactions by marketplace submit source', function () {
    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SELL-MANUAL-VIS',
        'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
    ]);
    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SELL-JUB-VIS',
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
    ]);
    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SELL-OMNI-VIS',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
    ]);

    $response = $this->actingAs($this->user)
        ->get(route('transactions.index', [
            'type' => Transaction::TYPE_SELL,
            'submit_source' => 'marketplace',
        ]));

    $response->assertOk()
        ->assertSee('SELL-OMNI-VIS')
        ->assertDontSee('SELL-JUB-VIS')
        ->assertDontSee('SELL-MANUAL-VIS')
        ->assertSee('data-testid="tx-list-submit-source-', false);
});

it('filters orders to native_posted marketplace sells only', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    $nativeTxn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-NATIVE-VIS',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    $jubelioTxn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-JUB-VIS',
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    $nativeOrder = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'NATIVE-VIS',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => $nativeTxn->id,
        'posted_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'JUB-VIS',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => $jubelioTxn->id,
        'posted_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $request = Request::create('/omnichannel/orders', 'GET', [
        'view' => 'orders',
        'ops_bucket' => 'all',
        'sell_post' => OmnichannelSellPostOrderFilter::FILTER_NATIVE_POSTED,
        'date_from' => now()->subDays(14)->toDateString(),
        'date_to' => now()->toDateString(),
    ]);
    $filters = $inbox->parseFilters($request);
    $ids = $inbox->ordersQuery($filters, $this->user)->pluck('id')->all();

    expect($ids)->toContain($nativeOrder->id)
        ->and($ids)->not->toContain(MarketplaceChannelOrder::query()->where('order_ref', 'JUB-VIS')->value('id'));
});

it('orders page native posted kpi link applies sell_post filter', function () {
    $this->actingAs($this->user)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'sell_post' => 'native_posted']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-post-sell-posted-kpi"', false)
        ->assertSee('sell_post=native_posted', false);
});
