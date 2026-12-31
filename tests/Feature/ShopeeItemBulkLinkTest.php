<?php

use App\Enums\ItemType;
use App\Models\Item;
use App\Models\ShopeeBulkLinkRun;
use App\Models\User;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeItemBulkLinkParser;
use App\Services\Shopee\ShopeeItemBulkLinkService;
use App\Services\Shopee\ShopeeStockApiService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('ShopeeStock');
    User::factory()->create();
    $this->user = User::factory()->create();
    $this->user->givePermissionTo('shopee-stock-sync');
});

it('parses shopee product export headers from sample xlsx', function () {
    $path = base_path('old/DATA LENGKAP PRODUK SHOPEE.xlsx');
    if (! is_file($path)) {
        $this->markTestSkipped('Sample Shopee export not in repo.');
    }

    $rows = app(ShopeeItemBulkLinkParser::class)->parse($path);

    expect($rows)->not->toBeEmpty()
        ->and($rows[0]['shopee_item_id'])->toBe(58000473010)
        ->and($rows[0]['shopee_model_id'])->toBe(395043520573)
        ->and($rows[0]['code'])->toBe('ELBOWSUPPORT-05-BLUE');
});

it('parses csv rows with flexible headers', function () {
    $csv = "sku,item_id,model_id\nBULK-SKU-1,9001001,8001\n";
    $path = tempnam(sys_get_temp_dir(), 'shopee-bulk');
    file_put_contents($path, $csv);

    $rows = app(ShopeeItemBulkLinkParser::class)->parse($path);
    unlink($path);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['code'])->toBe('BULK-SKU-1')
        ->and($rows[0]['shopee_item_id'])->toBe(9001001)
        ->and($rows[0]['shopee_model_id'])->toBe(8001);
});

it('matches current code before legacy_code when both could match on bulk preview', function () {
    Item::factory()->create([
        'code' => 'NEW-SKU-FORMAT',
        'legacy_code' => 'OLD-SHOPEE-SKU',
        'shopee_item_id' => null,
    ]);
    $codeItem = Item::factory()->create([
        'code' => 'OLD-SHOPEE-SKU',
        'legacy_code' => null,
        'shopee_item_id' => null,
    ]);

    $csv = "Kode Produk,Kode Variasi,SKU\n9001,8001,OLD-SHOPEE-SKU\n";
    $upload = UploadedFile::fake()->createWithContent('shopee.csv', $csv);

    $preview = app(ShopeeItemBulkLinkService::class)->preview($upload);

    expect($preview['summary']['ready'])->toBe(1)
        ->and($preview['rows'][0]['status'])->toBe('ready')
        ->and($preview['rows'][0]['message'])->toContain('Match code')
        ->and($preview['rows'][0]['item']['id'])->toBe($codeItem->id);
});

it('falls back to legacy_code when csv sku does not match current code on bulk preview', function () {
    $legacyItem = Item::factory()->create([
        'code' => 'NEW-SKU-FORMAT',
        'legacy_code' => 'OLD-SHOPEE-SKU',
        'shopee_item_id' => null,
    ]);

    $csv = "Kode Produk,Kode Variasi,SKU\n9001,8001,OLD-SHOPEE-SKU\n";
    $upload = UploadedFile::fake()->createWithContent('shopee.csv', $csv);

    $preview = app(ShopeeItemBulkLinkService::class)->preview($upload);

    expect($preview['summary']['ready'])->toBe(1)
        ->and($preview['rows'][0]['status'])->toBe('ready')
        ->and($preview['rows'][0]['message'])->toContain('legacy_code')
        ->and($preview['rows'][0]['item']['id'])->toBe($legacyItem->id);
});

it('applies bulk link without calling shopee model list api when oauth is down', function () {
    $item = Item::factory()->create([
        'code' => 'NO-OAUTH-LINK',
        'shopee_item_id' => null,
    ]);

    $this->mock(ShopeeStockApiService::class, function ($mock) {
        $mock->shouldReceive('isReady')->andReturn(false);
        $mock->shouldReceive('modelsByItemIds')->never();
        $mock->shouldReceive('modelsForItem')->never();
    });

    $csv = "code,shopee_item_id,shopee_model_id\nNO-OAUTH-LINK,9006001,8006001\n";
    $upload = UploadedFile::fake()->createWithContent('links.csv', $csv);

    $service = app(ShopeeItemBulkLinkService::class);
    $run = $service->startApply($service->preview($upload)['token']);

    expect($run->linked_count)->toBe(1)
        ->and($item->fresh()->shopee_item_id)->toBe(9006001)
        ->and($item->fresh()->shopee_model_id)->toBe(8006001);
});

it('starts apply in batches and completes small files in one batch', function () {
    $item = Item::factory()->create([
        'code' => 'BULK-LINK-SKU',
        'name' => 'LINK ONLY NAME',
        'price' => 12345,
        'shopee_item_id' => null,
    ]);

    $this->mock(ShopeeStockApiService::class, function ($mock) {
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('modelsByItemIds')->never();
    });

    $csv = "code,shopee_item_id,shopee_model_id\nBULK-LINK-SKU,9002002,8002\n";
    $upload = UploadedFile::fake()->createWithContent('links.csv', $csv);

    $service = app(ShopeeItemBulkLinkService::class);
    $preview = $service->preview($upload);
    $run = $service->startApply($preview['token']);

    $fresh = $item->fresh();

    expect($run->status)->toBe(ShopeeBulkLinkRun::STATUS_COMPLETED)
        ->and($run->processed_rows)->toBe(1)
        ->and($run->linked_count)->toBe(1)
        ->and($fresh->shopee_item_id)->toBe(9002002)
        ->and($fresh->shopee_model_id)->toBe(8002)
        ->and($fresh->code)->toBe('BULK-LINK-SKU')
        ->and($fresh->name)->toBe('LINK ONLY NAME')
        ->and((float) $fresh->price)->toBe(12345.0);
});

it('rate limits bulk link to one batch per minute', function () {
    // Only the rows at the batch edges link for real, each to its own SKU. The other rows repeat
    // a link that already exists, so they are skipped without touching the database. The old
    // version linked 1001 Shopee listings to one SKU; every new link re-checks all earlier links
    // of that SKU, which made this single test run for about 25 minutes.
    $batchSize = ShopeeItemBulkLinkService::BATCH_SIZE;

    Item::factory()->create(['code' => 'BATCH-SKU', 'shopee_item_id' => 9000000, 'shopee_model_id' => 8000000]);
    $firstOfBatch = Item::factory()->create(['code' => 'BATCH-FIRST', 'shopee_item_id' => null]);
    $lastOfBatch = Item::factory()->create(['code' => 'BATCH-LAST', 'shopee_item_id' => null]);
    $nextBatch = Item::factory()->create(['code' => 'BATCH-NEXT', 'shopee_item_id' => null]);

    $this->mock(ShopeeStockApiService::class, function ($mock) {
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('modelsByItemIds')->never();
    });

    $rows = [];
    for ($i = 0; $i < $batchSize + 1; $i++) {
        $rows[] = [
            'line' => $i + 2,
            'code' => 'BATCH-SKU',
            'aria_item_id' => null,
            'shopee_item_id' => 9000000,
            'shopee_model_id' => 8000000,
        ];
    }

    $edgeRows = [
        0 => 'BATCH-FIRST',
        $batchSize - 1 => 'BATCH-LAST',
        $batchSize => 'BATCH-NEXT',
    ];
    foreach ($edgeRows as $index => $code) {
        $rows[$index]['code'] = $code;
        $rows[$index]['shopee_item_id'] = 9100000 + $index;
        $rows[$index]['shopee_model_id'] = 8100000 + $index;
    }

    $run = ShopeeBulkLinkRun::query()->create([
        'filename' => 'test.csv',
        'overwrite_existing' => true,
        'status' => ShopeeBulkLinkRun::STATUS_RUNNING,
        'total_rows' => count($rows),
        'processed_rows' => 0,
        'payload' => $rows,
        'recent_results' => [],
    ]);

    $service = app(ShopeeItemBulkLinkService::class);
    Carbon::setTestNow('2026-10-05 12:00:00');

    expect($service->processRun($run->fresh(), ignoreInterval: true))->toBeTrue();
    $run->refresh();
    expect($run->processed_rows)->toBe($batchSize)
        ->and($run->linked_count)->toBe(2)
        ->and($run->skipped_count)->toBe($batchSize - 2)
        ->and($run->error_count)->toBe(0)
        ->and($firstOfBatch->fresh()->shopee_item_id)->toBe(9100000)
        ->and($lastOfBatch->fresh()->shopee_item_id)->toBe(9100000 + $batchSize - 1)
        ->and($nextBatch->fresh()->shopee_item_id)->toBeNull();

    expect($service->processRun($run->fresh()))->toBeFalse();
    expect($nextBatch->fresh()->shopee_item_id)->toBeNull();

    Carbon::setTestNow('2026-10-05 12:01:01');
    expect($service->processRun($run->fresh()))->toBeTrue();
    $run->refresh();
    expect($run->processed_rows)->toBe($batchSize + 1)
        ->and($run->linked_count)->toBe(3)
        ->and($run->status)->toBe(ShopeeBulkLinkRun::STATUS_COMPLETED)
        ->and($nextBatch->fresh()->shopee_item_id)->toBe(9100000 + $batchSize)
        ->and($nextBatch->fresh()->shopee_model_id)->toBe(8100000 + $batchSize);

    Carbon::setTestNow();
});

it('renders bulk link page for sync permission', function () {
    $this->actingAs($this->user)
        ->get(route('shopee.bulk-link.index'))
        ->assertOk()
        ->assertSee('Shopee Bulk Link', false)
        ->assertSee('data-testid="shopee-bulk-link-preview"', false);
});

it('bulk preview item links match transaction show showUrl for asset lancar', function () {
    $item = Item::factory()->create([
        'type' => ItemType::ASSET_LANCAR,
        'code' => 'ASSET-LINK-SKU',
        'shopee_item_id' => null,
    ]);

    $csv = "Kode Produk,Kode Variasi,SKU\n9001,8001,ASSET-LINK-SKU\n";
    $upload = UploadedFile::fake()->createWithContent('shopee.csv', $csv);

    $this->actingAs($this->user)
        ->post(route('shopee.bulk-link.preview'), ['file' => $upload])
        ->assertRedirect(route('shopee.bulk-link.index'));

    $this->actingAs($this->user)
        ->get(route('shopee.bulk-link.index'))
        ->assertOk()
        ->assertSee($item->showUrl(), false)
        ->assertDontSee(route('items.show', $item->id), false);
});

it('keeps preview in cache and stores only token in session', function () {
    Item::factory()->create(['code' => 'SESSION-LITE-SKU', 'shopee_item_id' => null]);

    $csv = "Kode Produk,Kode Variasi,SKU\n9001,8001,SESSION-LITE-SKU\n";
    $upload = UploadedFile::fake()->createWithContent('shopee.csv', $csv);

    $this->actingAs($this->user)
        ->post(route('shopee.bulk-link.preview'), ['file' => $upload])
        ->assertRedirect(route('shopee.bulk-link.index'));

    $token = session('shopee_bulk_link_preview_token');
    expect($token)->toBeString()->toHaveLength(32)
        ->and(session()->has('preview'))->toBeFalse();

    $this->actingAs($this->user)
        ->get(route('shopee.bulk-link.index'))
        ->assertOk()
        ->assertSee('data-testid="shopee-bulk-link-preview-panel"', false)
        ->assertSee('SESSION-LITE-SKU', false);
});

it('marks already linked rows as skipped on preview without overwrite', function () {
    Item::factory()->create([
        'code' => 'ALREADY-LINKED-SKU',
        'shopee_item_id' => 9004001,
        'shopee_model_id' => 8004001,
    ]);

    $csv = "code,shopee_item_id,shopee_model_id\nALREADY-LINKED-SKU,9004001,8004001\n";
    $upload = UploadedFile::fake()->createWithContent('shopee.csv', $csv);

    $preview = app(ShopeeItemBulkLinkService::class)->preview($upload);

    expect($preview['summary']['skipped'])->toBe(1)
        ->and($preview['summary']['ready'])->toBe(0)
        ->and($preview['rows'][0]['status'])->toBe('skipped');
});

it('skips already linked rows on re-apply and only stores errors from the run', function () {
    ShopeeBulkLinkRun::query()->delete();

    Item::factory()->create([
        'code' => 'RELINK-SKIP-SKU',
        'shopee_item_id' => 9005001,
        'shopee_model_id' => 8005001,
    ]);

    $this->mock(ShopeeStockApiService::class, function ($mock) {
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('modelsByItemIds')->never();
    });

    $csv = "code,shopee_item_id,shopee_model_id\nRELINK-SKIP-SKU,9005001,8005001\nUNKNOWN-SKU,9005002,8005002\n";
    $upload = UploadedFile::fake()->createWithContent('relink.csv', $csv);

    $service = app(ShopeeItemBulkLinkService::class);
    $run = $service->startApply($service->preview($upload)['token']);

    expect($run->status)->toBe(ShopeeBulkLinkRun::STATUS_COMPLETED)
        ->and($run->linked_count)->toBe(0)
        ->and($run->skipped_count)->toBe(1)
        ->and($run->error_count)->toBe(1)
        ->and($run->failed_results)->toHaveCount(1)
        ->and($run->failed_results[0]['status'])->toBe('error')
        ->and($run->recent_results)->toBe([]);
});

it('stores and displays failed link rows after cron batches finish', function () {
    ShopeeBulkLinkRun::query()->delete();

    Item::factory()->create(['code' => 'OK-LINK-SKU', 'shopee_item_id' => null]);
    Item::factory()->create(['code' => 'BAD-LINK-SKU', 'shopee_item_id' => null]);

    $this->mock(ShopeeStockApiService::class, function ($mock) {
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('modelsByItemIds')->never();
    });

    $csv = "code,shopee_item_id,shopee_model_id\nOK-LINK-SKU,9003001,8003001\nMISSING-SKU,9003002,8003002\n";
    $upload = UploadedFile::fake()->createWithContent('mixed.csv', $csv);

    $service = app(ShopeeItemBulkLinkService::class);
    $preview = $service->preview($upload);
    $run = $service->startApply($preview['token']);

    expect($run->status)->toBe(ShopeeBulkLinkRun::STATUS_COMPLETED)
        ->and($run->error_count)->toBe(1)
        ->and($run->linked_count)->toBe(1)
        ->and($run->failed_results)->toHaveCount(1)
        ->and($run->failed_results[0]['status'])->toBe('error');

    $this->actingAs($this->user)
        ->get(route('shopee.bulk-link.index'))
        ->assertOk()
        ->assertSee('data-testid="shopee-bulk-link-failed-rows"', false)
        ->assertSee('Baris gagal link', false)
        ->assertSee('SKU tidak ditemukan', false);
});

it('forbids bulk link without sync permission', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('shopee-stock-view');

    $this->actingAs($user)
        ->get(route('shopee.bulk-link.index'))
        ->assertForbidden();
});

it('downloads failed bulk link rows as csv', function () {
    $run = ShopeeBulkLinkRun::query()->create([
        'filename' => 'errors.csv',
        'status' => ShopeeBulkLinkRun::STATUS_COMPLETED,
        'total_rows' => 1,
        'processed_rows' => 1,
        'error_count' => 1,
        'payload' => [],
        'failed_results' => [[
            'line' => 2,
            'code' => 'MISSING-SKU',
            'shopee_item_id' => 9001,
            'shopee_model_id' => 8001,
            'status' => 'error',
            'message' => 'SKU tidak ditemukan',
            'item' => null,
        ]],
    ]);

    $response = $this->actingAs($this->user)
        ->get(route('shopee.bulk-link.errors.download', $run));

    $response->assertOk()
        ->assertHeader('content-type', 'text/csv; charset=UTF-8');

    $body = $response->streamedContent();
    expect($body)->toContain('SKU tidak ditemukan')
        ->and($body)->toContain('MISSING-SKU')
        ->and($body)->toContain('error');
});

it('dismisses failed rows display while keeping error count on index', function () {
    ShopeeBulkLinkRun::query()->delete();

    $run = ShopeeBulkLinkRun::query()->create([
        'filename' => 'dismiss.csv',
        'status' => ShopeeBulkLinkRun::STATUS_COMPLETED,
        'total_rows' => 2,
        'processed_rows' => 2,
        'linked_count' => 1,
        'error_count' => 1,
        'payload' => [],
        'failed_results' => [[
            'line' => 3,
            'code' => 'BAD-SKU',
            'shopee_item_id' => 9002,
            'shopee_model_id' => 8002,
            'status' => 'error',
            'message' => 'SKU tidak ditemukan',
        ]],
    ]);

    $this->actingAs($this->user)
        ->get(route('shopee.bulk-link.index'))
        ->assertOk()
        ->assertSee('data-testid="shopee-bulk-link-failed-rows"', false);

    $this->actingAs($this->user)
        ->post(route('shopee.bulk-link.errors.dismiss', $run))
        ->assertRedirect(route('shopee.bulk-link.index'));

    expect($run->fresh()->errors_dismissed_at)->not->toBeNull();

    $this->actingAs($this->user)
        ->get(route('shopee.bulk-link.index'))
        ->assertOk()
        ->assertDontSee('data-testid="shopee-bulk-link-failed-rows"', false)
        ->assertSee('1 error', false);

    $download = $this->actingAs($this->user)
        ->get(route('shopee.bulk-link.errors.download', $run));

    $download->assertOk();
    expect($download->streamedContent())->toContain('BAD-SKU');
});
