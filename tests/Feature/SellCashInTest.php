<?php

use Carbon\Carbon;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\StandaloneInvoice;
use App\Models\StandaloneInvoiceLine;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\UserPreferenceService;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-08-31 15:00:00', 'Asia/Jakarta'));

    $this->user = User::factory()->create(); // id 1 — superadmin
    $this->warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Gudang Utama']);
    $this->customer = Addrbook::factory()->customer()->create(['name' => 'PT Pelanggan']);
    $this->bank = Addrbook::factory()->create(['type' => Addrbook::TYPE_BANK, 'name' => 'BCA Kas']);
    $this->otherBank = Addrbook::factory()->create(['type' => Addrbook::TYPE_BANK, 'name' => 'Mandiri']);
    $this->ongkirLedger = Addrbook::factory()->account()->create(['name' => 'Ongkos Kirim']);

    $this->sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'INV/SELL/2026/0100',
        'sender_type' => (string) Addrbook::TYPE_WAREHOUSE,
        'sender_id' => $this->warehouse->id,
        'receiver_type' => (string) Addrbook::TYPE_CUSTOMER,
        'receiver_id' => $this->customer->id,
        'total' => -1_500_000,
        'real_total' => -1_500_000,
        'status' => Transaction::STATUS_COMPLETED,
        'user_id' => $this->user->id,
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('shows the cash in switch on a sell transaction page', function () {
    $this->actingAs($this->user)
        ->get(route('transactions.show', $this->sell))
        ->assertOk()
        ->assertSee('data-testid="sell-cash-in-switch"', false)
        ->assertSee('data-testid="sell-cash-in-amount"', false)
        ->assertSee('data-testid="sell-cash-in-bank"', false)
        ->assertSee('data-testid="sell-cash-in-date"', false)
        ->assertSee('value="'.$this->bank->id.'"', false);
});

it('preselects the user cash in default bank on the sell page', function () {
    app(UserPreferenceService::class)->set($this->user, 'transactions.default_cash_in_bank_id', $this->otherBank->id);

    $html = $this->actingAs($this->user)
        ->get(route('transactions.show', $this->sell))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('data-testid="sell-cash-in-bank"')
        ->and($html)->toContain('value="'.$this->otherBank->id.'" selected');
});

it('hides the cash in switch on non-sell transaction pages', function () {
    $buy = Transaction::factory()->create([
        'type' => Transaction::TYPE_BUY,
        'invoice' => 'INV/BUY/1',
        'user_id' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->get(route('transactions.show', $buy))
        ->assertOk()
        ->assertDontSee('data-testid="sell-cash-in-switch"', false);
});

it('creates a cash in from a sell with the same invoice and sell receiver as sender', function () {
    $this->actingAs($this->user)
        ->post(route('transactions.sell-cash-in.store', $this->sell), [
            'amount' => 1_250_000,
            'account_id' => $this->bank->id,
            'date' => '2026-08-15',
        ])
        ->assertRedirect(route('transactions.show', $this->sell))
        ->assertSessionHas('success', 'Cash In created.');

    $cashIn = Transaction::query()
        ->where('type', Transaction::TYPE_CASH_IN)
        ->where('invoice', $this->sell->invoice)
        ->first();

    expect($cashIn)->not->toBeNull()
        ->and((int) $cashIn->sender_id)->toBe($this->customer->id)
        ->and((int) $cashIn->sender_type)->toBe(Addrbook::TYPE_CUSTOMER)
        ->and((int) $cashIn->receiver_id)->toBe($this->bank->id)
        ->and((int) $cashIn->receiver_type)->toBe(Addrbook::TYPE_BANK)
        ->and((float) $cashIn->total)->toBe(1_250_000.0)
        ->and($cashIn->date->toDateString())->toBe('2026-08-15')
        ->and($cashIn->invoice)->toBe($this->sell->invoice);
});

it('defaults the cash in date to today when the date is omitted', function () {
    $this->actingAs($this->user)
        ->post(route('transactions.sell-cash-in.store', $this->sell), [
            'amount' => 500_000,
            'account_id' => $this->bank->id,
        ])
        ->assertRedirect(route('transactions.show', $this->sell));

    $cashIn = Transaction::query()->where('type', Transaction::TYPE_CASH_IN)->latest('id')->first();

    expect($cashIn->date->toDateString())->toBe(now()->toDateString());
});

it('marks the invoice maker paid after a matching sell cash in', function () {
    $invoice = StandaloneInvoice::factory()->create([
        'number' => $this->sell->invoice,
        'subtotal' => 1_500_000,
        'discount_amount' => 0,
        'user_id' => $this->user->id,
    ]);
    StandaloneInvoiceLine::factory()->create([
        'standalone_invoice_id' => $invoice->id,
        'quantity' => 1,
        'price' => 1_500_000,
        'total' => 1_500_000,
    ]);

    $this->actingAs($this->user)
        ->post(route('transactions.sell-cash-in.store', $this->sell), [
            'amount' => 1_500_000,
            'account_id' => $this->bank->id,
        ])
        ->assertRedirect();

    expect($invoice->fresh()->isMarkedPaid())->toBeTrue();
});

it('defaults the cash in amount to the invoice remaining when invoice maker is linked', function () {
    $invoice = StandaloneInvoice::factory()->create([
        'number' => $this->sell->invoice,
        'subtotal' => 1_500_000,
        'discount_amount' => 0,
        'user_id' => $this->user->id,
    ]);
    StandaloneInvoiceLine::factory()->create([
        'standalone_invoice_id' => $invoice->id,
        'quantity' => 1,
        'price' => 1_500_000,
        'total' => 1_500_000,
    ]);

    Transaction::factory()->create([
        'type' => Transaction::TYPE_CASH_IN,
        'invoice' => $this->sell->invoice,
        'sender_type' => (string) Addrbook::TYPE_CUSTOMER,
        'sender_id' => $this->customer->id,
        'receiver_type' => (string) Addrbook::TYPE_BANK,
        'receiver_id' => $this->bank->id,
        'total' => 400_000,
        'real_total' => 400_000,
        'status' => Transaction::STATUS_COMPLETED,
        'user_id' => $this->user->id,
    ]);

    $html = $this->actingAs($this->user)
        ->get(route('transactions.show', $this->sell))
        ->assertOk()
        ->assertSee('Linked cash-in', false)
        ->getContent();

    expect($html)->toContain('\u0022amount\u0022:1100000');
});

it('shows all linked cash-ins on a sell and defaults the next amount to the sell remaining', function () {
    Transaction::factory()->create([
        'type' => Transaction::TYPE_CASH_IN,
        'invoice' => $this->sell->invoice,
        'sender_type' => (string) Addrbook::TYPE_CUSTOMER,
        'sender_id' => $this->customer->id,
        'receiver_type' => (string) Addrbook::TYPE_BANK,
        'receiver_id' => $this->bank->id,
        'total' => 400_000,
        'real_total' => 400_000,
        'status' => Transaction::STATUS_COMPLETED,
        'user_id' => $this->user->id,
    ]);

    $secondCashIn = Transaction::factory()->create([
        'type' => Transaction::TYPE_CASH_IN,
        'invoice' => $this->sell->invoice,
        'sender_type' => (string) Addrbook::TYPE_CUSTOMER,
        'sender_id' => $this->customer->id,
        'receiver_type' => (string) Addrbook::TYPE_BANK,
        'receiver_id' => $this->bank->id,
        'total' => 250_000,
        'real_total' => 250_000,
        'status' => Transaction::STATUS_COMPLETED,
        'user_id' => $this->user->id,
    ]);

    $html = $this->actingAs($this->user)
        ->get(route('transactions.show', $this->sell))
        ->assertOk()
        ->assertSee('Linked cash-in (2)', false)
        ->assertSee('data-testid="sell-cash-in-summary"', false)
        ->assertSee(route('transactions.show', $secondCashIn), false)
        ->getContent();

    expect($html)->toContain('\u0022amount\u0022:850000')
        ->and($html)->toContain('Remaining')
        ->and($html)->toContain('Paid');
});

it('keeps the cash in switch when this sell is paid but invoice linking is still incomplete', function () {
    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $this->sell->invoice,
        'sender_type' => (string) Addrbook::TYPE_WAREHOUSE,
        'sender_id' => $this->warehouse->id,
        'receiver_type' => (string) Addrbook::TYPE_CUSTOMER,
        'receiver_id' => $this->customer->id,
        'total' => -500_000,
        'real_total' => -500_000,
        'status' => Transaction::STATUS_COMPLETED,
        'user_id' => $this->user->id,
    ]);

    Transaction::factory()->create([
        'type' => Transaction::TYPE_CASH_IN,
        'invoice' => $this->sell->invoice,
        'sender_type' => (string) Addrbook::TYPE_CUSTOMER,
        'sender_id' => $this->customer->id,
        'receiver_type' => (string) Addrbook::TYPE_BANK,
        'receiver_id' => $this->bank->id,
        'total' => 1_500_000,
        'real_total' => 1_500_000,
        'status' => Transaction::STATUS_COMPLETED,
        'user_id' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->get(route('transactions.show', $this->sell))
        ->assertOk()
        ->assertSee('data-testid="sell-cash-in-switch"', false);
});

it('hides the cash in create form when the sell is fully paid by linked cash-ins', function () {
    Transaction::factory()->create([
        'type' => Transaction::TYPE_CASH_IN,
        'invoice' => $this->sell->invoice,
        'sender_type' => (string) Addrbook::TYPE_CUSTOMER,
        'sender_id' => $this->customer->id,
        'receiver_type' => (string) Addrbook::TYPE_BANK,
        'receiver_id' => $this->bank->id,
        'total' => 900_000,
        'real_total' => 900_000,
        'status' => Transaction::STATUS_COMPLETED,
        'user_id' => $this->user->id,
    ]);

    Transaction::factory()->create([
        'type' => Transaction::TYPE_CASH_IN,
        'invoice' => $this->sell->invoice,
        'sender_type' => (string) Addrbook::TYPE_CUSTOMER,
        'sender_id' => $this->customer->id,
        'receiver_type' => (string) Addrbook::TYPE_BANK,
        'receiver_id' => $this->bank->id,
        'total' => 600_000,
        'real_total' => 600_000,
        'status' => Transaction::STATUS_COMPLETED,
        'user_id' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->get(route('transactions.show', $this->sell))
        ->assertOk()
        ->assertSee('Linked cash-in (2)', false)
        ->assertDontSee('data-testid="sell-cash-in-switch"', false)
        ->assertDontSee('data-testid="sell-cash-in-submit"', false);
});

it('allows a second partial cash in from a sell', function () {
    $this->actingAs($this->user)
        ->post(route('transactions.sell-cash-in.store', $this->sell), [
            'amount' => 500_000,
            'account_id' => $this->bank->id,
            'date' => '2026-08-15',
        ])
        ->assertRedirect(route('transactions.show', $this->sell));

    $this->actingAs($this->user)
        ->post(route('transactions.sell-cash-in.store', $this->sell), [
            'amount' => 1_000_000,
            'account_id' => $this->bank->id,
            'date' => '2026-08-16',
        ])
        ->assertRedirect(route('transactions.show', $this->sell))
        ->assertSessionHas('success', 'Cash In created.');

    expect(Transaction::query()
        ->where('type', Transaction::TYPE_CASH_IN)
        ->where('invoice', $this->sell->invoice)
        ->count())->toBe(2);
});

it('forbids creating cash in from a sell without cash-in permission', function () {
    $staff = User::factory()->create();
    Permission::firstOrCreate(['name' => 'transactions-show']);
    Permission::firstOrCreate(['name' => 'transactions-type-cash-in']);
    $staff->givePermissionTo('transactions-show');

    $this->actingAs($staff)
        ->post(route('transactions.sell-cash-in.store', $this->sell), [
            'amount' => 100_000,
            'account_id' => $this->bank->id,
        ])
        ->assertForbidden();

    expect(Transaction::query()->where('type', Transaction::TYPE_CASH_IN)->count())->toBe(0);
});

it('hides the cash in switch and submit without transactions-type-cash-in', function () {
    $staff = User::factory()->create();
    Permission::firstOrCreate(['name' => 'transactions-show']);
    Permission::firstOrCreate(['name' => 'transactions-type-sell']);
    Permission::firstOrCreate(['name' => 'transactions-type-cash-in']);
    $staff->givePermissionTo(['transactions-show', 'transactions-type-sell']);

    $this->actingAs($staff)
        ->get(route('transactions.show', $this->sell))
        ->assertOk()
        ->assertDontSee('data-testid="sell-cash-in-switch"', false)
        ->assertDontSee('data-testid="sell-cash-in-submit"', false);

    $this->actingAs($staff)
        ->get(route('transactions.create', 'sell'))
        ->assertOk()
        ->assertDontSee('data-testid="sell-cash-in-switch"', false)
        ->assertDontSee('data-testid="sell-cash-in-submit"', false);
});

it('shows the cash in switch for staff with transactions-type-cash-in', function () {
    $staff = User::factory()->create();
    Permission::firstOrCreate(['name' => 'transactions-show']);
    Permission::firstOrCreate(['name' => 'transactions-type-sell']);
    Permission::firstOrCreate(['name' => 'transactions-type-cash-in']);
    $staff->givePermissionTo(['transactions-show', 'transactions-type-sell', 'transactions-type-cash-in']);

    $this->actingAs($staff)
        ->get(route('transactions.show', $this->sell))
        ->assertOk()
        ->assertSee('data-testid="sell-cash-in-switch"', false)
        ->assertSee('data-testid="sell-cash-in-submit"', false);

    $this->actingAs($staff)
        ->get(route('transactions.create', 'sell'))
        ->assertOk()
        ->assertSee('data-testid="sell-cash-in-switch"', false);
});

it('rejects cash in from a non-sell transaction', function () {
    $buy = Transaction::factory()->create([
        'type' => Transaction::TYPE_BUY,
        'invoice' => 'INV/BUY/2',
        'user_id' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->post(route('transactions.sell-cash-in.store', $buy), [
            'amount' => 100_000,
            'account_id' => $this->bank->id,
        ])
        ->assertStatus(422);
});

it('rejects a non-bank account', function () {
    $this->actingAs($this->user)
        ->post(route('transactions.sell-cash-in.store', $this->sell), [
            'amount' => 100_000,
            'account_id' => $this->customer->id,
        ])
        ->assertSessionHasErrors('account_id');
});

it('shows the cash in switch on the sell create form', function () {
    $this->actingAs($this->user)
        ->get(route('transactions.create', 'sell'))
        ->assertOk()
        ->assertSee('data-testid="sell-cash-in-switch"', false)
        ->assertSee('data-testid="sell-cash-in-amount"', false)
        ->assertSee('data-testid="sell-cash-in-bank"', false);
});

it('does not show the cash in switch on the buy create form', function () {
    $this->actingAs($this->user)
        ->get(route('transactions.create', 'buy'))
        ->assertOk()
        ->assertDontSee('data-testid="sell-cash-in-switch"', false);
});

it('creates shipping and fee adjust cash ins from the sell create form', function () {
    $item = Item::factory()->create(['price' => 100_000, 'cost' => 20_000]);
    WarehouseItem::create([
        'warehouse_id' => $this->warehouse->id,
        'item_id' => $item->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 20,
    ]);
    $expense = Addrbook::factory()->create([
        'type' => Addrbook::TYPE_ACCOUNT,
        'name' => 'Bank Fee',
    ]);

    $this->actingAs($this->user)
        ->post(route('transactions.store'), [
            'date' => now()->toDateString(),
            'type' => 'sell',
            'sender_id' => $this->warehouse->id,
            'receiver_id' => $this->customer->id,
            'invoice' => 'INV/SELL/CASH/SPLIT',
            'items' => [[
                'item_id' => $item->id,
                'quantity' => 1,
                'price' => 100_000,
                'discount' => 0,
            ]],
            'create_cash_in' => true,
            'cash_in_amount' => 98_000,
            'cash_in_sell_remaining' => 100_000,
            'cash_in_account_id' => $this->bank->id,
            'create_shipping_cash_in' => true,
            'shipping_amount' => 25_000,
            'create_fee_adjust' => true,
            'variance_expense_addrbook_id' => $expense->id,
        ])
        ->assertRedirect();

    $cashIns = Transaction::query()
        ->where('type', Transaction::TYPE_CASH_IN)
        ->where('invoice', 'INV/SELL/CASH/SPLIT')
        ->orderBy('id')
        ->get();

    $adjust = Transaction::query()
        ->where('type', Transaction::TYPE_ADJUST)
        ->where('invoice', 'INV/SELL/CASH/SPLIT')
        ->first();

    expect($cashIns)->toHaveCount(2)
        ->and((float) $cashIns[0]->total)->toBe(98_000.0)
        ->and((int) $cashIns[0]->sender_id)->toBe($this->customer->id)
        ->and((float) $cashIns[1]->total)->toBe(25_000.0)
        ->and((int) $cashIns[1]->sender_id)->toBe($this->ongkirLedger->id)
        ->and((int) $cashIns[1]->sender_type)->toBe(Addrbook::TYPE_ACCOUNT)
        ->and($adjust)->not->toBeNull()
        ->and((float) $adjust->total)->toBe(2_000.0);
});

it('shows shipping and fee adjust toggles on sell create page', function () {
    $this->actingAs($this->user)
        ->get(route('transactions.create', ['type' => 'sell']))
        ->assertOk()
        ->assertSee('data-testid="sell-cash-in-shipping-switch"', false)
        ->assertSee('data-testid="sell-cash-in-fee-adjust-switch"', false)
        ->assertSee('Invoice amount (Rp)', false);
});

it('creates a matching cash in when the sell form switch is on', function () {
    $item = Item::factory()->create(['price' => 50_000, 'cost' => 20_000]);
    WarehouseItem::create([
        'warehouse_id' => $this->warehouse->id,
        'item_id' => $item->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 20,
    ]);

    $this->actingAs($this->user)
        ->post(route('transactions.store'), [
            'date' => now()->toDateString(),
            'type' => 'sell',
            'sender_id' => $this->warehouse->id,
            'receiver_id' => $this->customer->id,
            'invoice' => 'INV/SELL/CASH/1',
            'items' => [[
                'item_id' => $item->id,
                'quantity' => 2,
                'price' => 50_000,
                'discount' => 0,
            ]],
            'create_cash_in' => true,
            'cash_in_amount' => 80_000,
            'cash_in_account_id' => $this->otherBank->id,
            'cash_in_date' => '2026-08-20',
        ])
        ->assertRedirect();

    $sell = Transaction::query()->where('type', Transaction::TYPE_SELL)->where('invoice', 'INV/SELL/CASH/1')->first();
    $cashIn = Transaction::query()->where('type', Transaction::TYPE_CASH_IN)->where('invoice', 'INV/SELL/CASH/1')->first();

    expect($sell)->not->toBeNull()
        ->and($cashIn)->not->toBeNull()
        ->and((int) $cashIn->sender_id)->toBe($this->customer->id)
        ->and((int) $cashIn->receiver_id)->toBe($this->otherBank->id)
        ->and((float) $cashIn->total)->toBe(80_000.0)
        ->and($cashIn->date->toDateString())->toBe('2026-08-20');
});

it('shows the cash in switch when the sell receiver is soft-deleted', function () {
    $this->customer->delete();

    $this->actingAs($this->user)
        ->get(route('transactions.show', $this->sell->fresh()))
        ->assertOk()
        ->assertSee('data-testid="sell-cash-in-switch"', false)
        ->assertSee('data-testid="sell-cash-in-card"', false);
});

it('shows the cash in switch on a pending sell', function () {
    $this->sell->update(['status' => Transaction::STATUS_PENDING]);

    $this->actingAs($this->user)
        ->get(route('transactions.show', $this->sell->fresh()))
        ->assertOk()
        ->assertSee('data-testid="sell-cash-in-switch"', false);
});

it('hides the cash in switch on a cancelled sell', function () {
    $this->sell->update(['status' => Transaction::STATUS_CANCELLED]);

    $this->actingAs($this->user)
        ->get(route('transactions.show', $this->sell->fresh()))
        ->assertOk()
        ->assertDontSee('data-testid="sell-cash-in-switch"', false);
});

it('creates a cash in from a pending sell and a soft-deleted receiver', function () {
    $this->sell->update(['status' => Transaction::STATUS_PENDING]);
    $this->customer->delete();

    $this->actingAs($this->user)
        ->post(route('transactions.sell-cash-in.store', $this->sell->fresh()), [
            'amount' => 250_000,
            'account_id' => $this->bank->id,
            'date' => '2026-08-18',
        ])
        ->assertRedirect(route('transactions.show', $this->sell));

    $cashIn = Transaction::query()
        ->where('type', Transaction::TYPE_CASH_IN)
        ->where('invoice', $this->sell->invoice)
        ->first();

    expect($cashIn)->not->toBeNull()
        ->and((int) $cashIn->sender_id)->toBe($this->customer->id)
        ->and((int) $cashIn->sender_type)->toBe(Addrbook::TYPE_CUSTOMER)
        ->and((float) $cashIn->total)->toBe(250_000.0);
});

it('shows a cash in form on invoice maker when no sell is linked yet', function () {
    $invoice = StandaloneInvoice::factory()->create([
        'number' => 'INV/CA/2026/0043',
        'subtotal' => 5_400_000,
        'discount_amount' => 0,
        'user_id' => $this->user->id,
    ]);
    StandaloneInvoiceLine::factory()->create([
        'standalone_invoice_id' => $invoice->id,
        'quantity' => 1,
        'price' => 5_400_000,
        'total' => 5_400_000,
    ]);

    $this->actingAs($this->user)
        ->get(route('invoice-maker.show', $invoice))
        ->assertOk()
        ->assertSee('data-testid="sell-cash-in-card"', false)
        ->assertSee('data-testid="sell-cash-in-amount"', false)
        ->assertSee('id="sell-cash-in-amount"', false)
        ->assertSee('text-right text-sm font-mono tabular-nums', false)
        ->assertSee('data-testid="sell-cash-in-bank"', false)
        ->assertSee('data-testid="sell-cash-in-sender"', false)
        ->assertSee('data-testid="sell-cash-in-submit"', false)
        ->assertSee('\u0022amount\u0022:5400000', false)
        ->assertSee('Search customer or reseller', false)
        ->assertSee('addrbook_type%5B0%5D=1', false)
        ->assertSee('addrbook_type%5B1%5D=7', false);
});

it('rejects invoice maker cash in from a supplier sender', function () {
    $supplier = Addrbook::factory()->create(['type' => Addrbook::TYPE_SUPPLIER, 'name' => 'PT Supplier']);
    $invoice = StandaloneInvoice::factory()->create([
        'number' => 'INV/CA/2026/0045',
        'subtotal' => 1_000_000,
        'discount_amount' => 0,
        'user_id' => $this->user->id,
    ]);
    StandaloneInvoiceLine::factory()->create([
        'standalone_invoice_id' => $invoice->id,
        'quantity' => 1,
        'price' => 1_000_000,
        'total' => 1_000_000,
    ]);

    $this->actingAs($this->user)
        ->post(route('invoice-maker.cash-in.store', $invoice), [
            'sender_id' => $supplier->id,
            'amount' => 500_000,
            'account_id' => $this->bank->id,
        ])
        ->assertSessionHasErrors('sender_id');
});

it('creates cash in from invoice maker without a linked sell', function () {
    $invoice = StandaloneInvoice::factory()->create([
        'number' => 'INV/CA/2026/0044',
        'subtotal' => 5_400_000,
        'discount_amount' => 0,
        'user_id' => $this->user->id,
    ]);
    StandaloneInvoiceLine::factory()->create([
        'standalone_invoice_id' => $invoice->id,
        'quantity' => 1,
        'price' => 5_400_000,
        'total' => 5_400_000,
    ]);

    $this->actingAs($this->user)
        ->post(route('invoice-maker.cash-in.store', $invoice), [
            'sender_id' => $this->customer->id,
            'amount' => 2_700_000,
            'account_id' => $this->bank->id,
        ])
        ->assertRedirect(route('invoice-maker.show', $invoice))
        ->assertSessionHas('success', 'Cash In created.');

    $cashIn = Transaction::query()
        ->where('type', Transaction::TYPE_CASH_IN)
        ->where('invoice', $invoice->number)
        ->first();

    expect($cashIn)->not->toBeNull()
        ->and((int) $cashIn->sender_id)->toBe($this->customer->id)
        ->and((float) $cashIn->total)->toBe(2_700_000.0);
});

it('shows an open cash in form on invoice maker when cash-in is below the billed invoice', function () {
    $invoice = StandaloneInvoice::factory()->create([
        'number' => $this->sell->invoice,
        'subtotal' => 1_500_000,
        'discount_amount' => 0,
        'user_id' => $this->user->id,
    ]);
    StandaloneInvoiceLine::factory()->create([
        'standalone_invoice_id' => $invoice->id,
        'quantity' => 1,
        'price' => 1_500_000,
        'total' => 1_500_000,
    ]);

    $this->actingAs($this->user)
        ->get(route('invoice-maker.show', $invoice))
        ->assertOk()
        ->assertSee('data-testid="sell-cash-in-card"', false)
        ->assertSee('data-testid="sell-cash-in-amount"', false)
        ->assertSee('data-testid="sell-cash-in-bank"', false)
        ->assertSee('data-testid="sell-cash-in-submit"', false)
        ->assertDontSee('data-testid="sell-cash-in-switch"', false)
        ->assertDontSee('data-testid="sell-cash-in-date"', false);
});

it('keeps the invoice maker cash in form when sell linking is complete but invoice is underpaid', function () {
    Transaction::factory()->create([
        'type' => Transaction::TYPE_CASH_IN,
        'invoice' => $this->sell->invoice,
        'sender_type' => (string) Addrbook::TYPE_CUSTOMER,
        'sender_id' => $this->customer->id,
        'receiver_type' => (string) Addrbook::TYPE_BANK,
        'receiver_id' => $this->bank->id,
        'total' => 1_000_000,
        'real_total' => 1_000_000,
        'status' => Transaction::STATUS_COMPLETED,
        'user_id' => $this->user->id,
    ]);

    $invoice = StandaloneInvoice::factory()->create([
        'number' => $this->sell->invoice,
        'subtotal' => 1_500_000,
        'discount_amount' => 200_000,
        'user_id' => $this->user->id,
    ]);
    StandaloneInvoiceLine::factory()->create([
        'standalone_invoice_id' => $invoice->id,
        'quantity' => 1,
        'price' => 1_500_000,
        'total' => 1_500_000,
    ]);

    $this->actingAs($this->user)
        ->get(route('invoice-maker.show', $invoice))
        ->assertOk()
        ->assertSee('data-testid="sell-cash-in-submit"', false)
        ->assertSee('\u0022amount\u0022:300000', false);
});

it('keeps the invoice maker cash in form when the only payment is a pending cash-in', function () {
    Transaction::factory()->create([
        'type' => Transaction::TYPE_CASH_IN,
        'invoice' => $this->sell->invoice,
        'sender_type' => (string) Addrbook::TYPE_CUSTOMER,
        'sender_id' => $this->customer->id,
        'receiver_type' => (string) Addrbook::TYPE_BANK,
        'receiver_id' => $this->bank->id,
        'total' => 1_500_000,
        'real_total' => 1_500_000,
        'status' => Transaction::STATUS_PENDING,
        'user_id' => $this->user->id,
    ]);

    $invoice = StandaloneInvoice::factory()->create([
        'number' => $this->sell->invoice,
        'subtotal' => 1_500_000,
        'discount_amount' => 0,
        'user_id' => $this->user->id,
    ]);
    StandaloneInvoiceLine::factory()->create([
        'standalone_invoice_id' => $invoice->id,
        'quantity' => 1,
        'price' => 1_500_000,
        'total' => 1_500_000,
    ]);

    $this->actingAs($this->user)
        ->get(route('invoice-maker.show', $invoice))
        ->assertOk()
        ->assertSee('data-testid="sell-cash-in-submit"', false)
        ->assertSee('\u0022amount\u0022:1500000', false);
});

it('redirects back to invoice maker after creating cash in from the invoice page', function () {
    $invoice = StandaloneInvoice::factory()->create([
        'number' => $this->sell->invoice,
        'subtotal' => 1_500_000,
        'discount_amount' => 0,
        'user_id' => $this->user->id,
    ]);
    StandaloneInvoiceLine::factory()->create([
        'standalone_invoice_id' => $invoice->id,
        'quantity' => 1,
        'price' => 1_500_000,
        'total' => 1_500_000,
    ]);

    $this->actingAs($this->user)
        ->post(route('transactions.sell-cash-in.store', $this->sell), [
            'amount' => 400_000,
            'account_id' => $this->bank->id,
            'return_invoice_id' => $invoice->id,
        ])
        ->assertRedirect(route('invoice-maker.show', $invoice))
        ->assertSessionHas('success', 'Cash In created.');
});

it('rejects shipping cash in when ongkir ledger cannot be resolved', function () {
    $this->ongkirLedger->delete();

    $this->actingAs($this->user)
        ->from(route('transactions.show', $this->sell))
        ->post(route('transactions.sell-cash-in.store', $this->sell), [
            'amount' => 1_450_000,
            'shipping_amount' => 50_000,
            'create_shipping_cash_in' => true,
            'account_id' => $this->bank->id,
        ])
        ->assertRedirect(route('transactions.show', $this->sell))
        ->assertSessionHasErrors('shipping_amount');
});

it('creates a separate shipping cash in with the same invoice', function () {
    $this->actingAs($this->user)
        ->post(route('transactions.sell-cash-in.store', $this->sell), [
            'amount' => 1_450_000,
            'shipping_amount' => 50_000,
            'create_shipping_cash_in' => true,
            'account_id' => $this->bank->id,
            'date' => '2026-08-20',
        ])
        ->assertRedirect(route('transactions.show', $this->sell))
        ->assertSessionHas('success', 'Cash In records created (invoice + shipping).');

    $cashIns = Transaction::query()
        ->where('type', Transaction::TYPE_CASH_IN)
        ->where('invoice', $this->sell->invoice)
        ->orderBy('id')
        ->get();

    expect($cashIns)->toHaveCount(2)
        ->and((float) $cashIns[0]->total)->toBe(1_450_000.0)
        ->and((int) $cashIns[0]->sender_id)->toBe($this->customer->id)
        ->and((float) $cashIns[1]->total)->toBe(50_000.0)
        ->and((int) $cashIns[1]->sender_id)->toBe($this->ongkirLedger->id)
        ->and((int) $cashIns[1]->sender_type)->toBe(Addrbook::TYPE_ACCOUNT)
        ->and($cashIns[1]->notes)->toBe('Ongkir / biaya kirim');
});

it('allows fee adjust submit when invoice bank amount is below unsigned remaining', function () {
    $expense = Addrbook::factory()->create(['type' => Addrbook::TYPE_ACCOUNT, 'name' => 'Biaya Bank']);

    $html = $this->actingAs($this->user)
        ->get(route('transactions.show', $this->sell))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('\u0022sellRemaining\u0022:1500000');

    Transaction::factory()->create([
        'type' => Transaction::TYPE_CASH_IN,
        'invoice' => $this->sell->invoice,
        'sender_type' => (string) Addrbook::TYPE_CUSTOMER,
        'sender_id' => $this->customer->id,
        'receiver_type' => (string) Addrbook::TYPE_BANK,
        'receiver_id' => $this->bank->id,
        'total' => 1_445_000,
        'real_total' => 1_445_000,
        'status' => Transaction::STATUS_COMPLETED,
        'user_id' => $this->user->id,
    ]);

    $html = $this->actingAs($this->user)
        ->get(route('transactions.show', $this->sell->fresh()))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('\u0022sellRemaining\u0022:55000');

    $this->actingAs($this->user)
        ->post(route('transactions.sell-cash-in.store', $this->sell), [
            'amount' => 52_000,
            'account_id' => $this->bank->id,
            'create_fee_adjust' => true,
            'variance_expense_addrbook_id' => $expense->id,
            'date' => '2026-08-22',
        ])
        ->assertRedirect(route('transactions.show', $this->sell))
        ->assertSessionHas('success', 'Cash In and fee adjustment created.');
});

it('shows post selisih submit button when linked cash-in and fee adjust can close remaining', function () {
    Transaction::factory()->create([
        'type' => Transaction::TYPE_CASH_IN,
        'invoice' => $this->sell->invoice,
        'sender_type' => (string) Addrbook::TYPE_CUSTOMER,
        'sender_id' => $this->customer->id,
        'receiver_type' => (string) Addrbook::TYPE_BANK,
        'receiver_id' => $this->bank->id,
        'total' => 1_445_000,
        'real_total' => 1_445_000,
        'status' => Transaction::STATUS_COMPLETED,
        'user_id' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->get(route('transactions.show', $this->sell))
        ->assertOk()
        ->assertSee('Linked cash-in (1)', false)
        ->assertSee('data-testid="sell-selisih-submit"', false)
        ->assertSee('canPostSelisih', false);
});

it('posts selisih-only adjust when amount equals remaining after partial cash in', function () {
    $expense = Addrbook::factory()->create(['type' => Addrbook::TYPE_ACCOUNT, 'name' => 'Biaya Bank']);

    Transaction::factory()->create([
        'type' => Transaction::TYPE_CASH_IN,
        'invoice' => $this->sell->invoice,
        'sender_type' => (string) Addrbook::TYPE_CUSTOMER,
        'sender_id' => $this->customer->id,
        'receiver_type' => (string) Addrbook::TYPE_BANK,
        'receiver_id' => $this->bank->id,
        'total' => 1_445_000,
        'real_total' => 1_445_000,
        'status' => Transaction::STATUS_COMPLETED,
        'user_id' => $this->user->id,
    ]);

    $cashInCountBefore = Transaction::query()
        ->where('type', Transaction::TYPE_CASH_IN)
        ->where('invoice', $this->sell->invoice)
        ->count();

    expect($cashInCountBefore)->toBe(1);

    $this->actingAs($this->user)
        ->post(route('transactions.sell-cash-in.store', $this->sell), [
            'amount' => 55_000,
            'account_id' => $this->bank->id,
            'create_fee_adjust' => true,
            'variance_expense_addrbook_id' => $expense->id,
            'date' => '2026-08-22',
        ])
        ->assertRedirect(route('transactions.show', $this->sell))
        ->assertSessionHas('success', 'Fee adjustment (selisih) created.');

    $cashInCountAfter = Transaction::query()
        ->where('type', Transaction::TYPE_CASH_IN)
        ->where('invoice', $this->sell->invoice)
        ->count();

    expect($cashInCountAfter)->toBe(1);

    $adjust = Transaction::query()
        ->where('type', Transaction::TYPE_ADJUST)
        ->where('invoice', $this->sell->invoice)
        ->first();

    expect($adjust)->not->toBeNull()
        ->and((float) $adjust->total)->toBe(55_000.0)
        ->and((int) $adjust->sender_id)->toBe($expense->id)
        ->and((int) $adjust->receiver_id)->toBe($this->customer->id);
});

it('creates fee adjustment when bank invoice amount is below sell remaining', function () {
    $expense = Addrbook::factory()->create([
        'type' => Addrbook::TYPE_ACCOUNT,
        'name' => 'Biaya Admin Bank',
    ]);

    $this->actingAs($this->user)
        ->post(route('transactions.sell-cash-in.store', $this->sell), [
            'amount' => 1_485_000,
            'account_id' => $this->bank->id,
            'create_fee_adjust' => true,
            'variance_expense_addrbook_id' => $expense->id,
            'date' => '2026-08-21',
        ])
        ->assertRedirect(route('transactions.show', $this->sell))
        ->assertSessionHas('success', 'Cash In and fee adjustment created.');

    $adjust = Transaction::query()
        ->where('type', Transaction::TYPE_ADJUST)
        ->where('invoice', $this->sell->invoice)
        ->first();

    expect($adjust)->not->toBeNull()
        ->and((float) $adjust->total)->toBe(15_000.0)
        ->and((int) $adjust->sender_id)->toBe($expense->id)
        ->and((int) $adjust->receiver_id)->toBe($this->customer->id);
});

it('zeros customer running balance after partial cash in and selisih adjust', function () {
    $expense = Addrbook::factory()->create(['type' => Addrbook::TYPE_ACCOUNT, 'name' => 'Biaya Bank']);
    $service = app(\App\Services\TransactionService::class);

    $service->handleTransaction($this->sell->fresh());

    $cashIn = Transaction::factory()->create([
        'type' => Transaction::TYPE_CASH_IN,
        'invoice' => $this->sell->invoice,
        'sender_type' => (string) Addrbook::TYPE_CUSTOMER,
        'sender_id' => $this->customer->id,
        'receiver_type' => (string) Addrbook::TYPE_BANK,
        'receiver_id' => $this->bank->id,
        'total' => 1_445_000,
        'real_total' => 1_445_000,
        'status' => Transaction::STATUS_COMPLETED,
        'user_id' => $this->user->id,
    ]);
    $service->handleTransaction($cashIn->fresh());

    $customerAfterCashIn = (float) \App\Models\AddrbookStat::where('customer_id', $this->customer->id)->value('balance');
    expect($customerAfterCashIn)->toBe(-55_000.0);

    $this->actingAs($this->user)
        ->post(route('transactions.sell-cash-in.store', $this->sell), [
            'amount' => 55_000,
            'account_id' => $this->bank->id,
            'create_fee_adjust' => true,
            'variance_expense_addrbook_id' => $expense->id,
            'date' => '2026-08-22',
        ])
        ->assertRedirect();

    $customerAfterSelisih = (float) \App\Models\AddrbookStat::where('customer_id', $this->customer->id)->value('balance');
    $expenseBalance = (float) \App\Models\AddrbookStat::where('customer_id', $expense->id)->value('balance');

    expect($customerAfterSelisih)->toBe(0.0)
        ->and($expenseBalance)->toBe(-55_000.0);
});

it('shows shipping and fee adjust switches on sell transaction show', function () {
    $this->actingAs($this->user)
        ->get(route('transactions.show', $this->sell))
        ->assertOk()
        ->assertSee('data-testid="sell-cash-in-shipping-switch"', false)
        ->assertSee('data-testid="sell-cash-in-fee-adjust-switch"', false)
        ->assertSee('Invoice amount (Rp)', false);
});

it('does not create cash in when the sell form switch is off', function () {
    $item = Item::factory()->create(['price' => 50_000, 'cost' => 20_000]);
    WarehouseItem::create([
        'warehouse_id' => $this->warehouse->id,
        'item_id' => $item->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 20,
    ]);

    $this->actingAs($this->user)
        ->post(route('transactions.store'), [
            'date' => now()->toDateString(),
            'type' => 'sell',
            'sender_id' => $this->warehouse->id,
            'receiver_id' => $this->customer->id,
            'invoice' => 'INV/SELL/NOCASH/1',
            'items' => [[
                'item_id' => $item->id,
                'quantity' => 1,
                'price' => 50_000,
                'discount' => 0,
            ]],
        ])
        ->assertRedirect();

    expect(Transaction::query()->where('type', Transaction::TYPE_CASH_IN)->where('invoice', 'INV/SELL/NOCASH/1')->exists())->toBeFalse();
});
