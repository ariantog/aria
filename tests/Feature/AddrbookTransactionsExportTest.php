<?php

use App\Models\Addrbook;
use App\Models\Transaction;
use App\Models\User;
use App\Services\PermissionGenerator;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);

    $this->bank = Addrbook::factory()->create(['type' => Addrbook::TYPE_BANK, 'name' => 'BCA Main']);
    $this->customer = Addrbook::factory()->customer()->create();
    $this->otherCustomer = Addrbook::factory()->customer()->create();
});

it('exports all filtered bank addrbook transactions to csv', function () {
    Transaction::factory()->create([
        'type' => Transaction::TYPE_CASH_IN,
        'invoice' => 'BANK-EXPORT-MATCH',
        'sender_id' => $this->customer->id,
        'receiver_id' => $this->bank->id,
        'total' => 5_472_500,
        'sender_balance' => 0,
        'receiver_balance' => 5_472_500,
        'description' => 'Setoran tunai',
    ]);
    Transaction::factory()->create([
        'type' => Transaction::TYPE_CASH_IN,
        'invoice' => 'BANK-EXPORT-OTHER',
        'sender_id' => $this->customer->id,
        'receiver_id' => $this->bank->id,
        'total' => 100_000,
    ]);
    Transaction::factory()->create([
        'type' => Transaction::TYPE_CASH_IN,
        'invoice' => 'NOT-THIS-BANK',
        'sender_id' => $this->customer->id,
        'receiver_id' => $this->otherCustomer->id,
        'total' => 50_000,
    ]);

    $exportUrl = route('addrbook.type.transactions.export', [
        'type' => 'bank',
        'addrbook' => $this->bank->id,
        'format' => 'csv',
        'total' => 5472500,
    ]);

    $this->get(route('addrbook.type.transactions', ['type' => 'bank', 'addrbook' => $this->bank->id]))
        ->assertOk()
        ->assertSee('data-testid="export-transactions-csv-link"', false)
        ->assertSee('data-testid="export-transactions-excel-link"', false);

    $csv = $this->get($exportUrl)
        ->assertOk()
        ->assertHeader('content-type', 'text/csv; charset=UTF-8');

    $body = $csv->streamedContent();
    expect($body)
        ->toContain('BANK-EXPORT-MATCH')
        ->toContain('Setoran tunai')
        ->toContain('Cash In')
        ->not->toContain('BANK-EXPORT-OTHER')
        ->not->toContain('NOT-THIS-BANK');
});

it('exports filtered bank addrbook transactions to excel', function () {
    Transaction::factory()->create([
        'type' => Transaction::TYPE_CASH_OUT,
        'invoice' => 'BANK-XLS-001',
        'sender_id' => $this->bank->id,
        'receiver_id' => $this->customer->id,
        'total' => -250_000,
    ]);

    $response = $this->get(route('addrbook.type.transactions.export', [
        'type' => 'bank',
        'addrbook' => $this->bank->id,
        'format' => 'xlsx',
        'invoice' => 'BANK-XLS',
    ]));

    $response->assertOk();
    expect($response->headers->get('content-type'))
        ->toContain('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
});

it('hides bank balances in addrbook export for users with hidden-balance permission', function () {
    User::factory()->create();
    app(PermissionGenerator::class)->generateForModule('Addrbook');

    $user = User::factory()->create();
    $user->givePermissionTo([
        'addrbook-bank-account-list',
        'addrbook-bank-account-hidden-balance',
    ]);

    Transaction::factory()->create([
        'type' => Transaction::TYPE_CASH_IN,
        'invoice' => 'BANK-HIDDEN-BAL',
        'sender_id' => $this->customer->id,
        'receiver_id' => $this->bank->id,
        'total' => 1_000_000,
        'sender_balance' => 0,
        'receiver_balance' => 9_999_999,
    ]);

    $csv = $this->actingAs($user)->get(route('addrbook.type.transactions.export', [
        'type' => 'bank',
        'addrbook' => $this->bank->id,
        'format' => 'csv',
        'invoice' => 'BANK-HIDDEN-BAL',
    ]))->assertOk();

    $lines = array_filter(explode("\n", trim($csv->streamedContent())));
    $dataRow = end($lines);
    $fields = str_getcsv($dataRow);

    expect($fields[1])->toBe('BANK-HIDDEN-BAL')
        ->and($fields[7])->toBe('');
});