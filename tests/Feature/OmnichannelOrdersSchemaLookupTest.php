<?php

use App\Http\Middleware\MemoizeSchemaLookups;
use App\Models\Jubelioorder;
use App\Models\MarketplaceChannelOrder;
use App\Models\ShopeeFlexiShop;
use App\Models\Transaction;
use App\Models\User;
use App\Services\PermissionGenerator;
use App\Support\MemoizedSchemaBuilder;
use App\Support\PageLookupMemo;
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

/** @return array{refs: list<string>, sell: array<int, mixed>, schemaQueries: int, queries: int} */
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
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    return [
        'refs' => collect($response->viewData('rows')->items())->pluck('order_ref')->all(),
        'sell' => $response->viewData('postSellByOrderId'),
        'schemaQueries' => $schemaQueries,
        'queries' => $queries,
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
        ->and($many['schemaQueries'])->toBe($few['schemaQueries'])
        // 16 more orders; before the repeated lookups were kept this was about 22 queries per order.
        ->and($many['queries'] - $few['queries'])->toBeLessThanOrEqual(16 * 3);
});

it('shows the same sale for every order with and without memoized lookups', function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    config(['marketplace.post_sell.enabled' => true, 'marketplace.post_sell.channels' => ['shopee', 'tiktok']]);
    ShopeeFlexiShop::query()->create(['shop_id' => 9999, 'invoice_prefix' => 'SPMY', 'direct_order_ingest' => true]);
    $user = User::factory()->create();
    schemaLookupTestOrders(16, 501);
    MarketplaceChannelOrder::query()->whereIn('order_ref', ['SCHEMA-501-14', 'SCHEMA-501-16'])->update(['shop_ref' => '9999']);
    foreach (['TT-SCHEMA-501-1', 'SP-SCHEMA-501-2', 'TT-SCHEMA-501-3-32327', 'SPMY-SCHEMA-501-4', 'SCHEMA-501-5', 'SPMY-SCHEMA-501-16'] as $invoice) {
        Transaction::factory()->create(['type' => Transaction::TYPE_SELL, 'invoice' => $invoice]);
    }
    foreach (['SP-SCHEMA-501-6' => 0, 'TT-SCHEMA-501-7' => 0, 'SP-SCHEMA-501-8' => 2] as $invoice => $status) {
        Jubelioorder::create(['jubelio_order_id' => $invoice, 'source' => 4, 'invoice' => $invoice, 'type' => 'SELL', 'order_status' => 'PROCESSED', 'status' => $status]);
    }

    $with = schemaLookupTestLoad($user, 501);
    $this->withoutMiddleware(MemoizeSchemaLookups::class);
    $without = schemaLookupTestLoad($user, 501);

    expect($with['sell'])->toHaveCount(16)->toBe($without['sell'])
        ->and(collect($with['sell'])->pluck('state')->unique()->count())->toBeGreaterThanOrEqual(3)
        ->and($with['queries'])->toBeLessThan($without['queries']);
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

it('restores the plain schema builder and forgets the lookups after the request', function () {
    $user = User::factory()->create();
    app(PermissionGenerator::class)->generateForModule('Omnichannel');

    $this->actingAs($user)->get(route('omnichannel.orders.index'))->assertOk();

    $asked = 0;
    $ask = function () use (&$asked): int {
        return ++$asked;
    };
    PageLookupMemo::remember('probe', $ask);

    expect(app('db.schema'))->not->toBeInstanceOf(MemoizedSchemaBuilder::class)
        ->and(PageLookupMemo::remember('probe', $ask))->toBe(2);
});

it('asks a lookup once while a page renders, and every time outside it', function () {
    $asked = [];
    $ask = function (array $items) use (&$asked): array {
        $asked[] = $items;

        return array_fill_keys($items, null);
    };
    // Digits only, like a TikTok order number: PHP turns those into integer array keys.
    $lookUp = fn (array $items): array => PageLookupMemo::rememberMany('probe', $items, $ask);

    $lookUp(['588', 'SP-1']);
    $lookUp(['588', 'SP-1']);
    expect($asked)->toBe([['588', 'SP-1'], ['588', 'SP-1']]);

    $asked = [];
    $answers = PageLookupMemo::during(function () use ($lookUp): array {
        $lookUp(['588']);

        return $lookUp(['588', 'SP-1']);
    });
    expect($asked)->toBe([['588'], ['SP-1']])
        ->and($answers)->toBe(['588' => null, 'SP-1' => null]);

    try {
        PageLookupMemo::during(fn () => throw new RuntimeException('page failed'));
    } catch (RuntimeException) {
    }
    $asked = [];
    $lookUp(['588']);
    $lookUp(['588']);
    expect($asked)->toHaveCount(2);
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
