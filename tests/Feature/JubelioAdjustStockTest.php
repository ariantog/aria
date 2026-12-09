<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\TransactionJubelioStockPush;
use App\Models\User;
use App\Services\Jubelio\JubelioStockSync;
use App\Services\JubelioService;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;

function seedAdjustStockUser(): User
{
    User::factory()->create();
    $user = User::factory()->create();
    Permission::firstOrCreate(['name' => 'transactions-show']);
    $user->givePermissionTo('transactions-show');

    return $user;
}

function seedAdjustStockMapping(Addrbook $warehouse): Jubeliosync
{
    return Jubeliosync::create([
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Store',
        'jubelio_location_id' => 10,
        'jubelio_location_name' => 'Jubelio '.$warehouse->name,
        'warehouse_id' => $warehouse->id,
        'customer_id' => Addrbook::factory()->create(['type' => Addrbook::TYPE_CUSTOMER])->id,
        'bin_id' => 1,
    ]);
}

function seedMoveForAdjust(Item $item): Transaction
{
    $sender = Addrbook::factory()->warehouse()->create(['name' => 'WH Move From']);
    $receiver = Addrbook::factory()->warehouse()->create(['name' => 'WH Move To']);
    seedAdjustStockMapping($sender);
    seedAdjustStockMapping($receiver);

    $transaction = Transaction::factory()->create([
        'type' => Transaction::TYPE_MOVE,
        'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
        'sender_id' => $sender->id,
        'receiver_id' => $receiver->id,
        'invoice' => 'INV-MOVE-SYNC',
    ]);
    $transaction->details()->create([
        'date' => $transaction->date,
        'transaction_type' => Transaction::TYPE_MOVE,
        'sender_id' => $sender->id,
        'receiver_id' => $receiver->id,
        'item_id' => $item->id,
        'quantity' => 3,
        'price' => 1000,
        'discount' => 0,
        'total' => 3000,
    ]);

    return $transaction;
}

function fakeJubelioAdjustToken(): void
{
    config([
        'services.jubelio.active' => true,
        'services.jubelio.url' => 'https://api.jubelio.com/login',
        'services.jubelio.email' => 'test@example.com',
        'services.jubelio.password' => 'secret',
        'services.jubelio.verify_ssl' => false,
    ]);

    Setting::create([
        'group' => 'Jubelio',
        'name' => 'Jubelio Token',
        'slug' => JubelioService::TOKEN_SETTING_SLUG,
        'value' => [
            'token' => 'test-token',
            'expires_at' => now()->addHours(5)->toDateTimeString(),
        ],
    ]);
}

beforeEach(function () {
    config(['services.jubelio.active' => true]);
});

it('fetches default bin before push when mapping bin_id is still zero', function () {
    fakeJubelioAdjustToken();
    Http::fake([
        'https://api2.jubelio.com/wms/default-bin/10' => Http::response(['bin_id' => 77]),
        'https://api2.jubelio.com/inventory/adjustments/warehouse' => Http::response([
            'item_adj_id' => 44122,
        ], 200),
    ]);

    $user = seedAdjustStockUser();
    $item = Item::factory()->create(['jubelio_item_id' => 909, 'code' => 'SKU-BIN']);
    $transaction = seedMoveForAdjust($item);
    Jubeliosync::query()->update(['bin_id' => 0]);

    $this->actingAs($user)
        ->post(route('jubelio.adjustStok', $transaction), [
            'side' => 1,
            'whType' => 2,
            'adjustType' => 2,
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    $sync = Jubeliosync::where('warehouse_id', $transaction->sender_id)->first();

    expect((int) $sync->bin_id)->toBe(77);

    Http::assertSent(function (\Illuminate\Http\Client\Request $request) {
        if ($request->url() !== 'https://api2.jubelio.com/inventory/adjustments/warehouse') {
            return false;
        }

        $payload = $request->data();
        $line = $payload['items'][0] ?? [];

        return ($line['bin_id'] ?? null) === 77
            && str_contains((string) ($payload['transaction_date'] ?? ''), '.');
    });
});

it('marks a move side synced when jubelio returns item_adj_id', function () {
    fakeJubelioAdjustToken();
    Http::fake([
        'https://api2.jubelio.com/inventory/adjustments/warehouse' => Http::response([
            'item_adj_id' => 44121,
            'item_adj_no' => 'ADJ-44121',
        ], 200),
    ]);

    $user = seedAdjustStockUser();
    $item = Item::factory()->create(['jubelio_item_id' => 901, 'code' => 'SKU-MOVE']);
    $transaction = seedMoveForAdjust($item);

    $this->actingAs($user)
        ->post(route('jubelio.adjustStok', $transaction), [
            'side' => 1,
            'whType' => 2,
            'adjustType' => 2,
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    $transaction->refresh();

    expect($transaction->a_submit_by)->toBe($user->id)
        ->and($transaction->a_reference_id)->toBe('44121')
        ->and($transaction->hasSyncWarningA())->toBeFalse()
        ->and($transaction->isJubelioSenderSynced())->toBeTrue()
        ->and($transaction->isJubelioReceiverSynced())->toBeFalse();
});

it('does not mark a move synced when jubelio returns 200 with an error message', function () {
    fakeJubelioAdjustToken();
    Http::fake([
        'https://api2.jubelio.com/inventory/adjustments/warehouse' => Http::response([
            'message' => 'Qty exceeds available stock',
        ], 200),
    ]);

    $user = seedAdjustStockUser();
    $item = Item::factory()->create(['jubelio_item_id' => 902, 'code' => 'SKU-MOVE-ERR']);
    $transaction = seedMoveForAdjust($item);

    $this->actingAs($user)
        ->from(route('transactions.show', $transaction))
        ->post(route('jubelio.adjustStok', $transaction), [
            'side' => 1,
            'whType' => 2,
            'adjustType' => 2,
        ])
        ->assertRedirect(route('transactions.show', $transaction))
        ->assertSessionHas('error', 'Qty exceeds available stock')
        ->assertSessionHas('errorMessage', 'Qty exceeds available stock')
        ->assertSessionHas('errorHint', 'Stok di lokasi Jubelio tidak cukup untuk pengurangan ini. Cek stok gudang pengirim di Jubelio, kurangi qty, atau sesuaikan stok di sana dulu — lalu push ulang.');

    $transaction->refresh();

    expect($transaction->a_submit_by)->toBeNull()
        ->and($transaction->a_reference_id)->toBeNull()
        ->and($transaction->submit_a_count)->toBe(0)
        ->and($transaction->hasSyncWarningA())->toBeFalse();
});

it('keeps an unclear warning when jubelio returns 200 without an id or error', function () {
    fakeJubelioAdjustToken();
    Http::fake([
        'https://api2.jubelio.com/inventory/adjustments/warehouse' => Http::response(['status' => 'success'], 200),
    ]);

    $user = seedAdjustStockUser();
    $item = Item::factory()->create(['jubelio_item_id' => 903, 'code' => 'SKU-MOVE-AMBIG']);
    $transaction = seedMoveForAdjust($item);

    $this->actingAs($user)
        ->from(route('transactions.show', $transaction))
        ->post(route('jubelio.adjustStok', $transaction), [
            'side' => 2,
            'whType' => 1,
            'adjustType' => 1,
        ])
        ->assertRedirect()
        ->assertSessionHas('error')
        ->assertSessionMissing('success');

    $transaction->refresh();

    expect($transaction->b_submit_by)->toBeNull()
        ->and($transaction->hasSyncWarningB())->toBeTrue()
        ->and($transaction->submit_b_count)->toBe(1);
});

it('does not leave a warning after a clear http error so the user can retry', function () {
    fakeJubelioAdjustToken();
    Http::fake([
        'https://api2.jubelio.com/inventory/adjustments/warehouse' => Http::response([
            'message' => 'Validation error',
        ], 400),
    ]);

    $user = seedAdjustStockUser();
    $item = Item::factory()->create(['jubelio_item_id' => 904, 'code' => 'SKU-MOVE-400']);
    $transaction = seedMoveForAdjust($item);

    $this->actingAs($user)
        ->post(route('jubelio.adjustStok', $transaction), [
            'side' => 1,
            'whType' => 2,
            'adjustType' => 2,
        ])
        ->assertRedirect()
        ->assertSessionHas('error', 'Validation error');

    $transaction->refresh();

    expect($transaction->hasSyncWarningA())->toBeFalse()
        ->and($transaction->a_submit_by)->toBeNull()
        ->and($transaction->submit_a_count)->toBe(0);
});

it('shows the jubelio error flash on the transaction page', function () {
    $user = seedAdjustStockUser();
    $item = Item::factory()->create(['jubelio_item_id' => 905]);
    $transaction = seedMoveForAdjust($item);

    $html = $this->actingAs($user)
        ->withSession([
            'errorMessage' => 'Qty exceeds available stock',
            'errorHint' => 'Stok di lokasi Jubelio tidak cukup untuk pengurangan ini.',
        ])
        ->get(route('transactions.show', $transaction))
        ->assertSuccessful()
        ->getContent();

    expect($html)->toContain('Qty exceeds available stock')
        ->and($html)->toContain('data-testid="jubelio-sync-hint"')
        ->and($html)->toContain('Stok di lokasi Jubelio tidak cukup');
});

it('pushes linked lines only and appends skipped skus to transaction description', function () {
    fakeJubelioAdjustToken();
    Http::fake([
        'https://api2.jubelio.com/inventory/adjustments/warehouse' => Http::response([
            'item_adj_id' => 99001,
        ], 200),
    ]);

    $user = seedAdjustStockUser();
    $linked = Item::factory()->create(['jubelio_item_id' => 907, 'code' => 'SKU-LINKED']);
    $unlinked = Item::factory()->create(['jubelio_item_id' => null, 'code' => 'SKU-NO-JUB']);
    $transaction = seedMoveForAdjust($linked);
    $transaction->update(['description' => 'Catatan penjualan toko.']);
    $transaction->details()->create([
        'date' => $transaction->date,
        'transaction_type' => Transaction::TYPE_MOVE,
        'sender_id' => $transaction->sender_id,
        'receiver_id' => $transaction->receiver_id,
        'item_id' => $unlinked->id,
        'quantity' => 2,
        'price' => 1000,
        'discount' => 0,
        'total' => 2000,
    ]);

    $this->actingAs($user)
        ->post(route('jubelio.adjustStok', $transaction), [
            'side' => 1,
            'whType' => 2,
            'adjustType' => 2,
        ])
        ->assertRedirect()
        ->assertSessionHas('success', fn (string $message) => str_contains($message, 'dilewati'));

    Http::assertSent(fn (\Illuminate\Http\Client\Request $request) => $request->url() === 'https://api2.jubelio.com/inventory/adjustments/warehouse');

    $transaction->refresh();

    expect($transaction->a_submit_by)->not->toBeNull()
        ->and($transaction->description)->toContain('Catatan penjualan toko.')
        ->and($transaction->description)->toContain('SKU-NO-JUB')
        ->and($transaction->description)->toContain('SKU-NO-JUB × 2')
        ->and($transaction->description)->toContain('Disinkronkan: 1 baris terhubung.');
});

it('does not leave a warning when jubelio auth fails before the push', function () {
    config([
        'services.jubelio.active' => true,
        'services.jubelio.url' => 'https://api.jubelio.com/login',
        'services.jubelio.email' => 'test@example.com',
        'services.jubelio.password' => 'secret',
        'services.jubelio.verify_ssl' => false,
    ]);
    Http::fake([
        'https://api.jubelio.com/login' => Http::response(['message' => 'Invalid credentials'], 401),
    ]);

    $user = seedAdjustStockUser();
    $item = Item::factory()->create(['jubelio_item_id' => 906, 'code' => 'SKU-MOVE-AUTH']);
    $transaction = seedMoveForAdjust($item);

    $this->actingAs($user)
        ->post(route('jubelio.adjustStok', $transaction), [
            'side' => 1,
            'whType' => 2,
            'adjustType' => 2,
        ])
        ->assertRedirect()
        ->assertSessionHas('error', 'Jubelio auth failed.')
        ->assertSessionHas('errorHint');

    $transaction->refresh();

    expect($transaction->hasSyncWarningA())->toBeFalse()
        ->and($transaction->a_submit_by)->toBeNull()
        ->and($transaction->submit_a_count)->toBe(0);
});

it('records failed jubelio push audit and shows retry hint on transaction show for sell', function () {
    fakeJubelioAdjustToken();
    Http::fake([
        'https://api2.jubelio.com/inventory/adjustments/warehouse' => Http::response([
            'message' => 'stock adjustment rejected',
        ], 200),
    ]);

    $user = seedAdjustStockUser();
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'WH Sell Jub Audit']);
    $customer = Addrbook::factory()->customer()->create();
    seedAdjustStockMapping($warehouse);
    $item = Item::factory()->create(['jubelio_item_id' => 95001, 'code' => 'JUB-AUD-SELL']);

    $transaction = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
        'invoice' => 'INV-JUB-AUD-SELL',
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);
    $transaction->details()->create([
        'date' => $transaction->date,
        'transaction_type' => Transaction::TYPE_SELL,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'item_id' => $item->id,
        'quantity' => 1,
        'price' => 1000,
        'discount' => 0,
        'total' => -1000,
    ]);

    $this->actingAs($user)
        ->post(route('jubelio.adjustStok', $transaction), [
            'side' => JubelioStockSync::SIDE_SENDER,
            'whType' => JubelioStockSync::WAREHOUSE_SENDER,
            'adjustType' => JubelioStockSync::ADJUST_DEDUCT,
        ])
        ->assertRedirect()
        ->assertSessionHas('error');

    expect(TransactionJubelioStockPush::query()
        ->where('transaction_id', $transaction->id)
        ->where('side', JubelioStockSync::SIDE_SENDER)
        ->where('outcome', 'failed')
        ->exists())->toBeTrue();

    $this->actingAs($user)
        ->get(route('transactions.show', $transaction))
        ->assertSuccessful()
        ->assertSee('data-testid="tx-jubelio-sync-error-1"', false)
        ->assertSee('stock adjustment rejected', false)
        ->assertSee('Retry Jubelio stock', false);
});

it('shows independent jubelio retry hints per side on manual move', function () {
    $user = seedAdjustStockUser();
    Permission::firstOrCreate(['name' => 'transactions-transaction-sync']);
    $user->givePermissionTo('transactions-transaction-sync');

    $item = Item::factory()->create(['jubelio_item_id' => 95002, 'code' => 'JUB-AUD-MOVE']);
    $transaction = seedMoveForAdjust($item);

    TransactionJubelioStockPush::query()->create([
        'transaction_id' => $transaction->id,
        'side' => JubelioStockSync::SIDE_SENDER,
        'warehouse_id' => $transaction->sender_id,
        'order_ref' => (string) $transaction->invoice,
        'outcome' => 'failed',
        'error_message' => 'Sender side Jubelio reject.',
    ]);

    TransactionJubelioStockPush::query()->create([
        'transaction_id' => $transaction->id,
        'side' => JubelioStockSync::SIDE_RECEIVER,
        'warehouse_id' => $transaction->receiver_id,
        'order_ref' => (string) $transaction->invoice,
        'outcome' => 'warning',
        'error_message' => 'Receiver side unclear response.',
    ]);

    $this->actingAs($user)
        ->get(route('transactions.show', $transaction))
        ->assertSuccessful()
        ->assertSee('data-testid="tx-jubelio-sync-side-1"', false)
        ->assertSee('data-testid="tx-jubelio-sync-side-2"', false)
        ->assertSee('data-testid="tx-jubelio-sync-push-1"', false)
        ->assertSee('data-testid="tx-jubelio-sync-push-2"', false)
        ->assertSee('Sender side Jubelio reject.', false)
        ->assertSee('Receiver side unclear response.', false);
});

it('requires a jubelio reference id before confirming an unclear sync', function () {
    $user = seedAdjustStockUser();
    $transaction = Transaction::factory()->create([
        'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
        'submit_a_count' => 1,
        'a_submit_by' => null,
    ]);

    $this->actingAs($user)
        ->from(route('jubelio.transaction.detail-sync', $transaction))
        ->post(route('jubelio.transaction.sync-confirm', $transaction), [
            'side' => 1,
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('reference_id');

    $transaction->refresh();

    expect($transaction->a_submit_by)->toBeNull()
        ->and($transaction->hasSyncWarningA())->toBeTrue();
});
