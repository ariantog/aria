<?php

use App\Models\Addrbook;
use App\Models\ShopeeFlexiShop;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Marketplace\TransactionMarketplaceOrderLink;
use Spatie\Permission\Models\Permission;

function orderLinkTransaction(int $type, string $invoice, array $extra = []): Transaction
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $fromWarehouse = in_array($type, [Transaction::TYPE_SELL, Transaction::TYPE_MOVE], true);

    return Transaction::factory()->create(array_merge([
        'type' => $type,
        'invoice' => $invoice,
        'sender_id' => $fromWarehouse ? $warehouse->id : $customer->id,
        'sender_type' => (string) ($fromWarehouse ? Addrbook::TYPE_WAREHOUSE : Addrbook::TYPE_CUSTOMER),
        'receiver_id' => $fromWarehouse ? $customer->id : $warehouse->id,
        'receiver_type' => (string) ($fromWarehouse ? Addrbook::TYPE_CUSTOMER : Addrbook::TYPE_WAREHOUSE),
        'total' => Transaction::signedAmount($type, 10_000),
        'total_items' => 1,
    ], $extra));
}

function orderLinkOrder(string $channel, string $orderRef, array $extra = []): void
{
    createMarketplaceChannelOrder(array_merge([
        'channel' => $channel,
        'order_ref' => $orderRef,
        'shop_ref' => '100',
        'order_status' => 'COMPLETED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ], $extra));
}

function orderLinkUrl(Transaction $transaction): ?string
{
    return app(TransactionMarketplaceOrderLink::class)->forTransaction($transaction)['url'] ?? null;
}

beforeEach(function () {
    $this->admin = User::factory()->create();
});

it('shows a link to the Shopee order page on a Shopee sell', function () {
    orderLinkOrder('shopee', '2612319ABCDEFG');
    $sell = orderLinkTransaction(Transaction::TYPE_SELL, 'SP-2612319ABCDEFG', [
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
    ]);

    $this->actingAs($this->admin)
        ->get(route('transactions.show', $sell))
        ->assertOk()
        ->assertSee('data-testid="tx-show-omnichannel-order-link"', false)
        ->assertSee('href="'.route('omnichannel.shopee.show', ['ordersn' => '2612319ABCDEFG']).'"', false)
        ->assertSee('Shopee 2612319ABCDEFG');
});

it('links a TikTok sell posted under another store number, with no posted_transaction_id on the order', function () {
    orderLinkOrder('tiktok', '587541035296589319', [
        'posted_transaction_id' => 0,
        'expected_sell_invoice' => 'TT-587541035296589319-32327',
    ]);
    $sell = orderLinkTransaction(Transaction::TYPE_SELL, 'TT-587541035296589319-18695');

    $this->actingAs($this->admin)
        ->get(route('transactions.show', $sell))
        ->assertOk()
        ->assertSee('href="'.route('omnichannel.tiktok.show', ['orderRef' => '587541035296589319']).'"', false)
        ->assertSee('TikTok 587541035296589319');
});

it('links Tokopedia sells to the Tokopedia page', function () {
    orderLinkOrder('tiktok', '581234567890123456', ['commerce_platform' => 'TOKOPEDIA']);

    $expected = route('omnichannel.tokopedia.show', ['orderRef' => '581234567890123456']);

    expect(orderLinkUrl(orderLinkTransaction(Transaction::TYPE_SELL, 'TP-581234567890123456')))->toBe($expected)
        ->and(orderLinkUrl(orderLinkTransaction(Transaction::TYPE_SELL, 'TP-581234567890123456-900')))->toBe($expected)
        ->and(orderLinkUrl(orderLinkTransaction(Transaction::TYPE_SELL, '581234567890123456')))->toBe($expected);
});

it('links a FLEXI sell by the prefix of its export shop', function () {
    // SPVN is not in config/shopee_flexi.php: the prefix comes from the shop row.
    ShopeeFlexiShop::query()->create([
        'shop_id' => 555001,
        'invoice_prefix' => 'SPVN',
        'direct_order_ingest' => true,
    ]);
    orderLinkOrder('shopee', '2612310FLEXI01', ['shop_ref' => '555001']);
    $expected = route('omnichannel.shopee.show', ['ordersn' => '2612310FLEXI01']);

    expect(orderLinkUrl(orderLinkTransaction(Transaction::TYPE_SELL, 'SPVN-2612310FLEXI01')))->toBe($expected)
        ->and(orderLinkUrl(orderLinkTransaction(Transaction::TYPE_SELL, 'SPMY-2612310FLEXI01')))->toBe($expected);
});

it('links the return of a marketplace sell', function () {
    orderLinkOrder('shopee', '2612319RETURN1');
    orderLinkOrder('tiktok', '587000000000000001');

    expect(orderLinkUrl(orderLinkTransaction(Transaction::TYPE_RETURN, 'RT-SP-2612319RETURN1')))
        ->toBe(route('omnichannel.shopee.show', ['ordersn' => '2612319RETURN1']))
        ->and(orderLinkUrl(orderLinkTransaction(Transaction::TYPE_RETURN, 'RT-TT-587000000000000001-18695')))
        ->toBe(route('omnichannel.tiktok.show', ['orderRef' => '587000000000000001']))
        ->and(orderLinkUrl(orderLinkTransaction(Transaction::TYPE_RETURN, 'RETUR-0001', [
            'description' => 'SP-2612319RETURN1',
        ])))->toBe(route('omnichannel.shopee.show', ['ordersn' => '2612319RETURN1']));
});

it('links the FLEXI moves of an order', function () {
    orderLinkOrder('shopee', '2612310FLEXI02');
    $expected = route('omnichannel.shopee.show', ['ordersn' => '2612310FLEXI02']);

    expect(orderLinkUrl(orderLinkTransaction(Transaction::TYPE_MOVE, 'FLEXI-STG-2612310FLEXI02')))->toBe($expected)
        ->and(orderLinkUrl(orderLinkTransaction(Transaction::TYPE_MOVE, 'FLEXI-BACK-2612310FLEXI02')))->toBe($expected)
        ->and(orderLinkUrl(orderLinkTransaction(Transaction::TYPE_MOVE, 'SP-2612310FLEXI02')))->toBeNull();
});

it('shows no link when Aria holds no order for the invoice', function () {
    orderLinkOrder('shopee', '2612319ABCDEFG');

    expect(orderLinkUrl(orderLinkTransaction(Transaction::TYPE_SELL, 'SP-2612319UNKNOWN')))->toBeNull()
        ->and(orderLinkUrl(orderLinkTransaction(Transaction::TYPE_SELL, 'INV-2612319ABCDEFG')))->toBeNull()
        ->and(orderLinkUrl(orderLinkTransaction(Transaction::TYPE_SELL, 'LZ-2612319ABCDEFG-77')))->toBeNull()
        ->and(orderLinkUrl(orderLinkTransaction(Transaction::TYPE_SELL, '')))->toBeNull()
        ->and(orderLinkUrl(orderLinkTransaction(Transaction::TYPE_CASH_IN, 'SP-2612319ABCDEFG')))->toBeNull();

    $manual = orderLinkTransaction(Transaction::TYPE_SELL, 'INV-MANUAL-1');

    $this->actingAs($this->admin)
        ->get(route('transactions.show', $manual))
        ->assertOk()
        ->assertDontSee('data-testid="tx-show-omnichannel-order-link"', false);
});

it('hides the link from a user who may not open omnichannel orders', function () {
    Permission::findOrCreate('transactions-show', 'web');
    Permission::findOrCreate('omnichannel-orders', 'web');
    orderLinkOrder('shopee', '2612319ABCDEFG');
    $sell = orderLinkTransaction(Transaction::TYPE_SELL, 'SP-2612319ABCDEFG');

    $staff = User::factory()->create();
    $staff->givePermissionTo('transactions-show');

    $this->actingAs($staff)
        ->get(route('transactions.show', $sell))
        ->assertOk()
        ->assertDontSee('data-testid="tx-show-omnichannel-order-link"', false);

    $staff->givePermissionTo('omnichannel-orders');

    $this->actingAs($staff->fresh())
        ->get(route('transactions.show', $sell))
        ->assertOk()
        ->assertSee('data-testid="tx-show-omnichannel-order-link"', false);
});
