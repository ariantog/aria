<?php

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(Tests\TestCase::class)
    ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

use App\Services\JubelioService;
use Mockery\MockInterface;

/**
 * Recent Jubelio transaction_date for mocks (within order_queue_max_age_days).
 */
function jubelioRecentTransactionDate(): string
{
    return now()->subDays(2)->toIso8601String();
}

function jubelioRecentTransactionDateOnly(): string
{
    return now()->subDays(2)->toDateString();
}

/**
 * Jubelio sales-order list row with defaults for queue eligibility tests.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function jubelioEligibleListRow(array $overrides = []): array
{
    return array_merge([
        'internal_status' => 'SHIPPED',
        'is_canceled' => 'N',
        'transaction_date' => jubelioRecentTransactionDate(),
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $payload
 */
/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
/**
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function enrichJubelioPayloadItems(array $payload): array
{
    if (! isset($payload['items']) || ! is_array($payload['items'])) {
        return $payload;
    }

    $payload['items'] = collect($payload['items'])->map(function (array $line) {
        if ((int) ($line['item_id'] ?? 0) > 0) {
            return $line;
        }

        $code = trim((string) ($line['item_code'] ?? $line['sku'] ?? ''));
        if ($code === '') {
            return $line;
        }

        $item = \App\Models\Item::query()
            ->whereRaw('UPPER(code) = ?', [strtoupper($code)])
            ->first();

        if (! $item) {
            return $line;
        }

        $jubelioItemId = (int) ($item->jubelio_item_id ?? 0);
        if ($jubelioItemId <= 0) {
            $jubelioItemId = random_int(100000, 999999);
            $item->forceFill(['jubelio_item_id' => $jubelioItemId])->save();
        }

        $line['item_id'] = $jubelioItemId;

        return $line;
    })->all();

    return $payload;
}

/**
 * Seed rows for omnichannel orders list (date filter uses marketplace_ordered_at).
 *
 * @param  array<string, mixed>  $attributes
 */
/**
 * Puts an order in Siap Kirim with "Sudah diserahkan kurir", so that the cron may post its SELL whatever its
 * marketplace status is (the cron also posts after an AWB scan or a shipped status).
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function omnichannelSiapKirimSellPostExtras(array $overrides = []): array
{
    $extras = [];
    if (\Illuminate\Support\Facades\Schema::hasTable('marketplace_channel_orders')) {
        if (\Illuminate\Support\Facades\Schema::hasColumn('marketplace_channel_orders', 'ready_to_ship_cleared_at')
            && ! array_key_exists('ready_to_ship_cleared_at', $overrides)) {
            $extras['ready_to_ship_cleared_at'] = now();
        }
    }

    return array_merge($extras, $overrides);
}

function createMarketplaceChannelOrder(array $attributes = []): \App\Models\MarketplaceChannelOrder
{
    $last = $attributes['last_event_at'] ?? now();
    if (! array_key_exists('marketplace_ordered_at', $attributes)) {
        $attributes['marketplace_ordered_at'] = $last;
    }

    $order = \App\Models\MarketplaceChannelOrder::query()->create($attributes);

    if (\Illuminate\Support\Facades\Schema::hasTable('marketplace_channel_orders')
        && \Illuminate\Support\Facades\Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')) {
        app(\App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order->fresh());

        return $order->fresh();
    }

    if (\Illuminate\Support\Facades\Schema::hasColumn('marketplace_channel_orders', 'workflow_status')) {
        app(\App\Services\Marketplace\MarketplaceChannelOrderWorkflowResolver::class)->refreshOrder($order->fresh());

        return $order->fresh();
    }

    return $order;
}

/**
 * Native channel customer on marketplace_warehouse_syncs (required when Jubelio fallback is off).
 *
 * @param  array<string, mixed>  $extra
 */
function seedNativeShopCustomerMapping(
    string $channel,
    string $shopRef,
    int $warehouseId,
    int $customerId,
    array $extra = [],
): void {
    \App\Models\MarketplaceWarehouseSync::query()->create(array_merge([
        'channel' => $channel,
        'commerce_platform' => '',
        'shop_ref' => $shopRef,
        'shop_cipher' => 'cipher-'.$shopRef,
        'shop_name' => 'Shop '.$shopRef,
        'platform_location_id' => '',
        'platform_warehouse_id' => 'WH-W'.$warehouseId,
        'platform_warehouse_name' => 'Online',
        'warehouse_id' => $warehouseId,
        'customer_id' => $customerId,
    ], $extra));
}

function jubelioPayloadLine(\App\Models\Item $item, float $qty, float $price, array $extra = []): array
{
    $jubelioItemId = (int) ($item->jubelio_item_id ?? 0);
    if ($jubelioItemId <= 0) {
        $jubelioItemId = random_int(100000, 999999);
        $item->forceFill(['jubelio_item_id' => $jubelioItemId])->save();
    }

    return array_merge([
        'item_id' => $jubelioItemId,
        'item_code' => $item->code,
        'qty' => $qty,
        'price' => $price,
    ], $extra);
}

function stubJubelioFetchSalesOrderOptional(MockInterface $mock): void
{
    $mock->shouldReceive('fetchSalesOrder')
        ->zeroOrMoreTimes()
        ->andReturn(null);
}

function mockJubelioSalesOrder(string $jubelioOrderId, array $payload): void
{
    $payload = enrichJubelioPayloadItems(array_merge([
        'internal_status' => 'SHIPPED',
        'transaction_date' => jubelioRecentTransactionDate(),
    ], $payload));

    test()->mock(JubelioService::class, function (MockInterface $mock) use ($jubelioOrderId, $payload) {
        $mock->shouldReceive('fetchSalesOrder')
            ->with($jubelioOrderId)
            ->andReturn($payload);
    });
}

/**
 * @param  array<string, mixed>  $payload
 */
function mockJubelioSalesReturn(string $jubelioOrderId, array $payload): void
{
    $payload = enrichJubelioPayloadItems(array_merge([
        'transaction_date' => jubelioRecentTransactionDate(),
    ], $payload));

    test()->mock(JubelioService::class, function (MockInterface $mock) use ($jubelioOrderId, $payload) {
        $mock->shouldReceive('fetchSalesReturn')
            ->with($jubelioOrderId)
            ->andReturn($payload);
    });
}

/**
 * Shopee recommended-item row shape for ShopeeAdsApiService mocks.
 *
 * @param  list<string>  $tags
 * @return array{item_id: int, sku_tags: list<string>, item_status: list<string>, ongoing_ad_types: list<string>}
 */
function shopeeRecommendedItem(int $itemId, array $tags = ['best selling']): array
{
    return [
        'item_id' => $itemId,
        'sku_tags' => $tags,
        'item_status' => ['normal'],
        'ongoing_ad_types' => [],
    ];
}

function ensureItemParentForGroup(\App\Models\ItemGroup $group, ?\App\Models\Item $sample = null): \App\Models\ItemParent
{
    $sample = $sample ?? $group->items()->with(['group', 'tags'])->orderBy('id')->first();

    if ($sample !== null) {
        return \App\Support\ItemPricing::ensureParentForItem($sample);
    }

    $parent = \App\Models\ItemParent::query()->create();
    $group->parent_id = (int) $parent->id;
    $group->save();

    return $parent;
}

/**
 * Phase 3 reads use item_parents. Copy legacy item_group fixture columns onto the parent row.
 */
function seedParentCatalogFromGroup(\App\Models\ItemGroup $group, ?\App\Models\Item $sample = null): \App\Models\ItemParent
{
    $sample = $sample ?? $group->items()->with(['group', 'tags'])->orderBy('id')->first();
    $attrs = [];
    foreach (['description', 'description2', 'url', 'brand', 'genre', 'price', 'reseller_price', 'cost', 'cost_cnh', 'product_name'] as $field) {
        if (! array_key_exists($field, $group->getAttributes())) {
            continue;
        }
        $value = $group->{$field};
        if ($value === null || $value === '' || $value === 0 || $value === 0.0) {
            continue;
        }
        $attrs[$field] = $value;
    }

    if ($sample === null) {
        return ensureItemParentForGroup($group);
    }

    $parent = ensureItemParentForGroup($group, $sample);
    if ($attrs !== []) {
        \App\Support\ItemCatalog::applyToGroup($group, $attrs, $sample);
    }

    return $parent;
}

/**
 * Shipped channel order that passes native post-sell KPI gates (lines, links, stock, jubeliosync customer).
 *
 * @param  array<string, mixed>  $orderAttributes
 */
function createPostSellKpiEligibleOrder(array $orderAttributes = []): \App\Models\MarketplaceChannelOrder
{
    $orderRef = (string) ($orderAttributes['order_ref'] ?? 'PSK-'.uniqid());
    $warehouse = $orderAttributes['aria_warehouse_id'] ?? null;
    if ($warehouse instanceof \App\Models\Addrbook) {
        $warehouseModel = $warehouse;
    } elseif (is_int($warehouse) && $warehouse > 0) {
        $warehouseModel = \App\Models\Addrbook::query()->find($warehouse);
    } else {
        $warehouseModel = \App\Models\Addrbook::factory()->warehouse()->create();
    }

    $customer = \App\Models\Addrbook::factory()->customer()->create();
    $item = \App\Models\Item::factory()->create([
        'code' => 'PSK-'.$orderRef,
        'shopee_item_id' => random_int(88000, 88999),
        'shopee_model_id' => random_int(99000, 99999),
    ]);

    \App\Models\WarehouseItem::query()->create([
        'warehouse_id' => $warehouseModel->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    \App\Models\Jubeliosync::query()->create([
        'warehouse_id' => $warehouseModel->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        '9001',
        (int) $warehouseModel->id,
        (int) $customer->id,
    );

    $now = now();
    \App\Models\MarketplaceOrderShadow::query()->create([
        'channel' => \App\Models\MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'shop_id' => 9001,
        'channel_status' => 'SHIPPED',
        'line_summary' => [
            'lines' => [
                [
                    'sku' => (string) $item->code,
                    'qty' => 1,
                    'amount' => 10000,
                    'shopee_item_id' => (int) $item->shopee_item_id,
                    'shopee_model_id' => (int) $item->shopee_model_id,
                ],
            ],
        ],
        'last_event_at' => $now,
    ]);

    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras(array_merge([
        'channel' => \App\Services\Marketplace\MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouseModel->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ], $orderAttributes)));

    app(\App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order->fresh());

    return $order->fresh();
}

/**
 * Stand-in for the PDF TikTok sends: compressed page content (as real labels are), barcode bars and,
 * when asked, the Seller Center item table.
 */
function tiktokOfficialLabelPdf(bool $withItemTable): string
{
    $pdf = new \FPDF('P', 'mm', [105, 148]);
    $pdf->SetCompression(true);
    $pdf->AddPage();
    $pdf->SetFont('Helvetica', 'B', 10);
    $pdf->Cell(0, 6, 'TIKTOK-OWN-LABEL JNE', 0, 1);
    for ($i = 0; $i < 40; $i++) {
        $pdf->Rect(10 + $i * 1.2, 20, ($i % 3) ? 0.4 : 0.8, 18, 'F');
    }
    $pdf->SetY(42);
    $pdf->SetFont('Helvetica', '', 7);
    if ($withItemTable) {
        $pdf->Cell(40, 5, 'Product Name', 1, 0);
        $pdf->Cell(20, 5, 'SKU', 1, 0);
        $pdf->Cell(25, 5, 'Seller SKU', 1, 0);
        $pdf->Cell(10, 5, 'Qty', 1, 1);
        $pdf->Cell(40, 5, 'CoreNation Elbow Support', 1, 0);
        $pdf->Cell(20, 5, 'GREEN ARMY', 1, 0);
        $pdf->Cell(25, 5, 'ELBOW-02-GREEN', 1, 0);
        $pdf->Cell(10, 5, '2', 1, 1);
        $pdf->Cell(0, 5, 'Qty Total: 2', 0, 1, 'R');
    } else {
        $pdf->Cell(80, 5, 'Jumlah / Barang : GREEN ARMY', 0, 1);
    }

    return $pdf->Output('S');
}

function tiktokAwbPdfText(string $binary): string
{
    return (string) preg_replace('/\s+/', ' ', (new \Smalot\PdfParser\Parser)->parseContent($binary)->getText());
}

/**
 * @param  array<string, mixed>  $orderFields
 * @param  list<string>|\ArrayObject<int, string>  $documentTypesWithLabel  document_type values TikTok answers
 *                                                                          with a doc_url; pass an ArrayObject to change them later
 */
function fakeTikTokLabelApi(string $orderId, string $packageId, array $orderFields, array|\ArrayObject $documentTypesWithLabel, string $labelBinary = ''): void
{
    \Illuminate\Support\Facades\Http::fake(function (\Illuminate\Http\Client\Request $request) use ($orderId, $packageId, $orderFields, $documentTypesWithLabel, $labelBinary) {
        $url = (string) $request->url();

        if (str_contains($url, '/order/202507/orders')) {
            return \Illuminate\Support\Facades\Http::response([
                'code' => 0,
                'data' => ['orders' => [array_merge([
                    'id' => $orderId,
                    'packages' => [['id' => $packageId]],
                    'line_items' => [[
                        'seller_sku' => 'ELBOW-02-GREEN',
                        'quantity' => 2,
                        'product_name' => 'CoreNation Elbow Support',
                        'sku_name' => 'GREEN ARMY',
                    ]],
                ], $orderFields)]],
            ]);
        }

        if (str_contains($url, '/packages/'.$packageId.'/shipping_documents')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $types = $documentTypesWithLabel instanceof \ArrayObject ? $documentTypesWithLabel->getArrayCopy() : $documentTypesWithLabel;
            $hasLabel = in_array((string) ($query['document_type'] ?? ''), $types, true);

            return \Illuminate\Support\Facades\Http::response([
                'code' => 0,
                'data' => ['doc_url' => $hasLabel ? 'https://label.tiktok.test/'.$packageId.'.pdf' : ''],
            ]);
        }

        if (str_contains($url, '/packages/'.$packageId.'/ship')) {
            return \Illuminate\Support\Facades\Http::response(['code' => 0, 'data' => []]);
        }

        if (str_contains($url, 'label.tiktok.test')) {
            return \Illuminate\Support\Facades\Http::response($labelBinary, 200, ['Content-Type' => 'application/pdf']);
        }

        return \Illuminate\Support\Facades\Http::response(['code' => 999, 'message' => 'unexpected '.$url], 400);
    });
}
