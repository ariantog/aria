<?php

use App\Http\Middleware\MemoizeSchemaLookups;
use App\Models\MarketplaceChannelOrder;
use App\Models\User;
use App\Services\PermissionGenerator;
use App\Support\MemoizedSchemaBuilder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function schemaLookupTestOrders(int $count, int $warehouseId): void
{
    for ($i = 1; $i <= $count; $i++) {
        MarketplaceChannelOrder::query()->create([
            'channel' => $i % 2 === 0 ? 'shopee' : 'tiktok',
            'shop_ref' => '76610113',
            'order_ref' => "SCHEMA-{$warehouseId}-{$i}",
            'order_status' => $i % 2 === 0 ? 'PROCESSED' : 'AWAITING_SHIPMENT',
            'ops_bucket_code' => 'unprocessed',
            'aria_warehouse_id' => $warehouseId,
            'last_event_at' => now()->subMinutes($i),
            'first_received_at' => now()->subMinutes($i),
        ]);
    }
}

/** @return array{refs: list<string>, schemaQueries: int} */
function schemaLookupTestLoad(User $user, int $warehouseId): array
{
    Cache::flush();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = test()->actingAs($user)
        ->get(route('omnichannel.orders.index', ['warehouse_id' => $warehouseId]))
        ->assertOk();

    $schemaQueries = collect(DB::getQueryLog())->filter(
        fn (array $q) => preg_match('/sqlite_master|sqlite_schema|pragma_|information_schema/i', $q['query']) === 1,
    )->count();
    DB::disableQueryLog();

    return [
        'refs' => collect($response->viewData('rows')->items())->pluck('order_ref')->all(),
        'schemaQueries' => $schemaQueries,
    ];
}

it('does not repeat schema lookups per order on the warehouse-filtered list', function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    $user = User::factory()->create();
    schemaLookupTestOrders(4, 501);
    schemaLookupTestOrders(20, 502);

    $few = schemaLookupTestLoad($user, 501);
    $many = schemaLookupTestLoad($user, 502);

    expect($few['refs'])->toHaveCount(4)
        ->and($many['refs'])->toHaveCount(20)
        ->and($many['schemaQueries'])->toBe($few['schemaQueries']);
});

it('lists the same orders in the same sequence with and without memoized lookups', function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    $user = User::factory()->create();
    schemaLookupTestOrders(12, 501);
    schemaLookupTestOrders(3, 502);

    $with = schemaLookupTestLoad($user, 501);
    $this->withoutMiddleware(MemoizeSchemaLookups::class);
    $without = schemaLookupTestLoad($user, 501);

    expect($with['refs'])->toHaveCount(12)->toBe($without['refs'])
        ->and($with['schemaQueries'])->toBeLessThan($without['schemaQueries']);
});

it('restores the plain schema builder after the request', function () {
    $user = User::factory()->create();
    app(PermissionGenerator::class)->generateForModule('Omnichannel');

    $this->actingAs($user)->get(route('omnichannel.orders.index'))->assertOk();

    expect(app('db.schema'))->not->toBeInstanceOf(MemoizedSchemaBuilder::class);
});

it('answers like the plain builder and forgets after a schema change', function () {
    $memo = new MemoizedSchemaBuilder(Schema::getFacadeRoot());

    expect($memo->hasTable('schema_memo_probe'))->toBeFalse()
        ->and($memo->hasColumn('schema_memo_probe', 'name'))->toBeFalse()
        ->and($memo->hasColumn('users', 'USERNAME'))->toBeTrue()
        ->and($memo->hasColumns('users', ['id', 'nope']))->toBeFalse();

    $memo->create('schema_memo_probe', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });

    expect($memo->hasTable('schema_memo_probe'))->toBeTrue()
        ->and($memo->hasColumn('schema_memo_probe', 'name'))->toBeTrue();
});
