<?php

use App\Models\Item;
use App\Models\Setting;
use App\Models\User;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeStockApiService;
use App\Services\Shopee\ShopeeStockOpenApiService;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'services.shopee_stock.partner_id' => '2047227',
        'services.shopee_stock.partner_key' => 'test-stock-partner-key',
        'services.shopee_stock.base_url' => 'https://partner.shopeemobile.com',
        'services.shopee_stock.redirect_url' => 'https://aria3.corenationactive.com/shopee-stock/oauth/callback',
    ]);

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeStockOpenApiService::OAUTH_SETTING_SLUG],
        [
            'group' => 'shopee_stock',
            'name' => 'Shopee Stock OAuth',
            'value' => [
                'access_token' => 'stock-token',
                'refresh_token' => 'stock-refresh',
                'shop_id' => 424242,
                'expires_at' => now()->addHours(3)->toIso8601String(),
                'last_error' => null,
            ],
        ]
    );
});

it('accumulates exact model_sku matches across catalog pages', function () {
    $catalogPage = 0;

    Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$catalogPage) {
        $url = $request->url();

        if (str_contains($url, 'get_item_list')) {
            $catalogPage++;
            if ($catalogPage === 1) {
                return Http::response([
                    'error' => '',
                    'response' => [
                        'item' => [['item_id' => 6001]],
                        'has_next_page' => true,
                        'next_offset' => 100,
                    ],
                ]);
            }

            return Http::response([
                'error' => '',
                'response' => [
                    'item' => [['item_id' => 6002]],
                    'has_next_page' => false,
                    'next_offset' => 0,
                ],
            ]);
        }

        if (str_contains($url, 'get_model_list')) {
            parse_str(parse_url($url, PHP_URL_QUERY) ?: '', $query);
            $itemId = (int) ($query['item_id'] ?? 0);

            return Http::response([
                'error' => '',
                'response' => [
                    'model' => [
                        [
                            'model_id' => $itemId === 6001 ? 7001 : 7002,
                            'model_sku' => 'DUO-SKU-01-RED',
                        ],
                    ],
                ],
            ]);
        }

        if (str_contains($url, 'get_item_base_info')) {
            parse_str(parse_url($url, PHP_URL_QUERY) ?: '', $query);
            $raw = (string) ($query['item_id_list'] ?? '');
            $itemId = (int) explode(',', $raw)[0];

            return Http::response([
                'error' => '',
                'response' => [
                    'item_list' => [
                        [
                            'item_id' => $itemId,
                            'item_name' => 'Listing '.$itemId,
                            'item_sku' => 'DUO-SKU-01',
                        ],
                    ],
                ],
            ]);
        }

        if (str_contains($url, 'search_item')) {
            return Http::response([
                'error' => '',
                'response' => ['item_id_list' => [], 'total_count' => 0],
            ]);
        }

        return Http::response(['error' => 'unexpected', 'message' => $url], 500);
    });

    $rows = app(ShopeeStockApiService::class)->searchRowsForExactModelSku('DUO-SKU-01-RED');

    expect($rows)->toHaveCount(2)
        ->and(collect($rows)->pluck('item_id')->sort()->values()->all())->toBe([6001, 6002]);
});

it('bulk links multiple shopee rows from search', function () {
    User::factory()->create();
    app(PermissionGenerator::class)->generateForModule('Item');
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    app(PermissionGenerator::class)->generateForModule('ShopeeStock');

    $user = User::factory()->create();
    $user->givePermissionTo(['items-edit', 'omnichannel-view', 'shopee-stock-view']);

    $item = Item::factory()->create([
        'code' => 'BULK-SHP-01',
        'shopee_item_id' => 88001,
        'shopee_model_id' => 77001,
    ]);

    $this->actingAs($user)
        ->post(route('items.shopee-links-bulk', $item), [
            'q' => 'BULK-SHP-01',
            'links' => [
                json_encode(['shopee_item_id' => 88001, 'shopee_model_id' => 77001]),
                json_encode(['shopee_item_id' => 88002, 'shopee_model_id' => 77002]),
            ],
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    $rows = \App\Models\ItemMarketplaceLink::query()
        ->where('item_id', (int) $item->id)
        ->where('channel', \App\Services\Marketplace\MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
        ->get();

    expect($rows)->toHaveCount(2);

    app(\App\Services\Marketplace\ItemMarketplaceLinkManageService::class)
        ->createShopeeLink($item, 88001, 77001, null, '999');

    expect(\App\Models\ItemMarketplaceLink::query()
        ->where('item_id', (int) $item->id)
        ->where('channel', \App\Services\Marketplace\MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
        ->count())->toBe(2);
});

it('returns all exact model_sku matches when discover only returned one row', function () {
    User::factory()->create();
    app(PermissionGenerator::class)->generateForModule('Item');

    $user = User::factory()->create();
    $user->givePermissionTo(['items-edit']);

    $item = Item::factory()->create(['code' => 'DUO-SKU-01-RED']);

    $discoverRows = [
        [
            'item_id' => 6001,
            'model_id' => 7001,
            'item_name' => 'Listing 6001',
            'parent_item_sku' => 'DUO-SKU-01',
            'model_sku' => 'DUO-SKU-01-RED',
            'exact_match' => true,
        ],
    ];

    $catalogRows = [
        $discoverRows[0],
        [
            'item_id' => 6002,
            'model_id' => 7002,
            'item_name' => 'Listing 6002',
            'parent_item_sku' => 'DUO-SKU-01',
            'model_sku' => 'DUO-SKU-01-RED',
            'exact_match' => true,
        ],
    ];

    $this->mock(ShopeeStockApiService::class, function ($mock) use ($discoverRows, $catalogRows) {
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('discoverCandidatesForKeywords')
            ->once()
            ->with(['DUO-SKU-01-RED'], 20, false)
            ->andReturn($discoverRows);
        $mock->shouldReceive('looksLikeVariationCode')->andReturn(true);
        $mock->shouldReceive('searchRowsForExactModelSkus')
            ->once()
            ->with(['DUO-SKU-01-RED'])
            ->andReturn($catalogRows);
        $mock->shouldReceive('expandSearchResultsWithModels')->once()->andReturn([]);
        $mock->shouldReceive('mergeSearchResultRows')->once()->andReturnUsing(fn ($rows) => $rows);
    });

    $response = $this->actingAs($user)
        ->get(route('items.shopee-search', ['item' => $item, 'q' => 'DUO-SKU-01-RED']))
        ->assertOk();

    expect($response->viewData('searchResults'))->toHaveCount(2);
});

it('item search service merges catalog scan and expanded discover hits', function () {
    $catalogPage = 0;

    Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$catalogPage) {
        $url = $request->url();

        if (str_contains($url, 'get_item_list')) {
            $catalogPage++;
            if ($catalogPage === 1) {
                return Http::response([
                    'error' => '',
                    'response' => [
                        'item' => [['item_id' => 6001]],
                        'has_next_page' => true,
                        'next_offset' => 100,
                    ],
                ]);
            }

            return Http::response([
                'error' => '',
                'response' => [
                    'item' => [['item_id' => 6002]],
                    'has_next_page' => false,
                    'next_offset' => 0,
                ],
            ]);
        }

        if (str_contains($url, 'get_model_list')) {
            parse_str(parse_url($url, PHP_URL_QUERY) ?: '', $query);
            $itemId = (int) ($query['item_id'] ?? 0);

            return Http::response([
                'error' => '',
                'response' => [
                    'model' => [
                        [
                            'model_id' => $itemId === 6001 ? 7001 : 7002,
                            'model_sku' => 'DUO-SKU-01-RED',
                        ],
                    ],
                ],
            ]);
        }

        if (str_contains($url, 'get_item_base_info')) {
            parse_str(parse_url($url, PHP_URL_QUERY) ?: '', $query);
            $raw = (string) ($query['item_id_list'] ?? '');
            $itemId = (int) explode(',', $raw)[0];

            return Http::response([
                'error' => '',
                'response' => [
                    'item_list' => [
                        [
                            'item_id' => $itemId,
                            'item_name' => 'Listing '.$itemId,
                            'item_sku' => 'DUO-SKU-01',
                        ],
                    ],
                ],
            ]);
        }

        if (str_contains($url, 'search_item')) {
            return Http::response([
                'error' => '',
                'response' => ['item_id_list' => [], 'total_count' => 0],
            ]);
        }

        return Http::response(['error' => 'unexpected', 'message' => $url], 500);
    });

    $item = Item::factory()->create(['code' => 'DUO-SKU-01-RED']);
    $rows = app(\App\Services\Shopee\ShopeeItemSearchService::class)->searchForItem($item, 'DUO-SKU-01-RED');

    expect($rows)->toHaveCount(2)
        ->and(collect($rows)->pluck('item_id')->sort()->values()->all())->toBe([6001, 6002]);
});