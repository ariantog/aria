<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use Spatie\Permission\Models\Permission;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    Permission::findOrCreate('transactions-create', 'web');
    Permission::findOrCreate('transactions-type-sell', 'web');
    Permission::findOrCreate('transactions-type-return', 'web');

    $this->user = User::factory()->create(['id' => 1]);
    $this->user->givePermissionTo(['transactions-create', 'transactions-type-sell', 'transactions-type-return']);
    $this->warehouse = Addrbook::factory()->warehouse()->create();
    $this->customer = Addrbook::factory()->customer()->create();
    $this->item = Item::factory()->create(['price' => 10000]);
    WarehouseItem::create([
        'warehouse_id' => $this->warehouse->id,
        'item_id' => $this->item->id,
        'quantity' => 50,
        'on_order' => 0,
    ]);
});

it('rejects duplicate sell invoice on item transaction create', function () {
    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-DUP-GUARD',
        'sender_id' => $this->warehouse->id,
        'receiver_id' => $this->customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 10000),
    ]);

    actingAs($this->user)
        ->post(route('transactions.store'), [
            'type' => 'sell',
            'date' => now()->toDateString(),
            'sender_id' => $this->warehouse->id,
            'receiver_id' => $this->customer->id,
            'invoice' => 'SP-DUP-GUARD',
            'items' => [
                [
                    'item_id' => $this->item->id,
                    'quantity' => 1,
                    'price' => 10000,
                    'discount' => 0,
                ],
            ],
        ])
        ->assertSessionHasErrors('invoice');
});

it('rejects duplicate return invoice on item transaction create', function () {
    Transaction::factory()->create([
        'type' => Transaction::TYPE_RETURN,
        'invoice' => 'RT-SP-DUP-GUARD',
        'sender_id' => $this->customer->id,
        'receiver_id' => $this->warehouse->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_RETURN, 10000),
    ]);

    actingAs($this->user)
        ->post(route('transactions.store'), [
            'type' => 'return',
            'date' => now()->toDateString(),
            'sender_id' => $this->customer->id,
            'receiver_id' => $this->warehouse->id,
            'invoice' => 'RT-SP-DUP-GUARD',
            'items' => [
                [
                    'item_id' => $this->item->id,
                    'quantity' => 1,
                    'price' => 10000,
                    'discount' => 0,
                ],
            ],
        ])
        ->assertSessionHasErrors('invoice');
});
