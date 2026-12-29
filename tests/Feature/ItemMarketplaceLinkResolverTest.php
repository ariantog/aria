<?php

use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use App\Services\Marketplace\ItemMarketplaceLinkResolver;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelPostSellItemMatcher;
use App\Services\Shopee\ShopeeItemLinkApplier;
use App\Services\TikTokShop\TikTokShopItemLinkApplier;

it('resolves the correct aria sku when one item has two shopee link rows', function () {
    $item = Item::factory()->create([
        'code' => 'PROMO-SAME-SKU',
        'shopee_item_id' => 50001,
        'shopee_model_id' => 60001,
    ]);

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 50001,
        'shopee_model_id' => 60001,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);
    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 50002,
        'shopee_model_id' => 60002,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $matcher = app(OmnichannelPostSellItemMatcher::class);

    $main = $matcher->match(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, [[
        'shopee_item_id' => 50001,
        'shopee_model_id' => 60001,
        'qty' => 1,
    ]]);
    $promo = $matcher->match(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, [[
        'shopee_item_id' => 50002,
        'shopee_model_id' => 60002,
        'qty' => 1,
    ]]);

    expect($main['error'])->toBeNull()
        ->and($main['items'][0]['itemId'])->toBe((int) $item->id)
        ->and($promo['error'])->toBeNull()
        ->and($promo['items'][0]['itemId'])->toBe((int) $item->id);
});

it('prefers order line shopee ids over reservation item_id when both are present', function () {
    $item = Item::factory()->create([
        'code' => 'PROMO-LINE-WINS',
        'shopee_item_id' => 50001,
        'shopee_model_id' => 60001,
    ]);

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 50001,
        'shopee_model_id' => 60001,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);
    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 50002,
        'shopee_model_id' => 60002,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'label' => 'promo',
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $result = app(OmnichannelPostSellItemMatcher::class)->match(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, [[
        'item_id' => (int) $item->id,
        'shopee_item_id' => 50002,
        'shopee_model_id' => 60002,
        'qty' => 1,
    ]]);

    expect($result['error'])->toBeNull()
        ->and($result['items'][0]['itemId'])->toBe((int) $item->id);
});

it('accepts on_order reservation item_id when sku has any shopee link row', function () {
    $item = Item::factory()->create([
        'code' => 'RES-ANY-LINK',
        'shopee_item_id' => 61001,
        'shopee_model_id' => 62001,
    ]);

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 61001,
        'shopee_model_id' => 62001,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $result = app(OmnichannelPostSellItemMatcher::class)->match(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, [[
        'item_id' => (int) $item->id,
        'sku' => 'RES-ANY-LINK',
        'qty' => 1,
    ]]);

    expect($result['error'])->toBeNull()
        ->and($result['items'][0]['itemId'])->toBe((int) $item->id);
});

it('matches shopee native post lines with catalog item_id only and null model_id', function () {
    $shopeeCatalogItemId = 42831947179;
    $item = Item::factory()->create([
        'code' => 'KNEESTRAP-01-BLACK',
        'shopee_item_id' => $shopeeCatalogItemId,
        'shopee_model_id' => null,
    ]);

    $lineSummaryShape = [
        'sku' => 'KNEESTRAP-01-BLACK',
        'qty' => 1,
        'amount' => 125000.0,
        'shopee_item_id' => $shopeeCatalogItemId,
        'shopee_model_id' => null,
    ];

    $result = app(OmnichannelPostSellItemMatcher::class)->match(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        [$lineSummaryShape],
    );

    expect($result['error'])->toBeNull()
        ->and($result['items'])->toHaveCount(1)
        ->and($result['items'][0]['itemId'])->toBe((int) $item->id)
        ->and($result['items'][0]['code'])->toBe('KNEESTRAP-01-BLACK');
});

it('resolves shopee order line with model_id zero when catalog links use real model_ids', function () {
    $shopeeCatalogItemId = 42831947179;
    $primaryModelId = 371832093519;
    $extraModelId = 287722653301;

    $item = Item::factory()->create([
        'code' => 'KNEESTRAP-01-BLACK',
        'shopee_item_id' => $shopeeCatalogItemId,
        'shopee_model_id' => $primaryModelId,
    ]);

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => $shopeeCatalogItemId,
        'shopee_model_id' => $primaryModelId,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);
    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => $shopeeCatalogItemId,
        'shopee_model_id' => $extraModelId,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'label' => 'utama',
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $result = app(OmnichannelPostSellItemMatcher::class)->match(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        [[
            'sku' => 'KNEESTRAP-01-BLACK',
            'qty' => 1,
            'shopee_item_id' => $shopeeCatalogItemId,
            'shopee_model_id' => 0,
        ]],
    );

    expect($result['error'])->toBeNull()
        ->and($result['items'])->toHaveCount(1)
        ->and($result['items'][0]['itemId'])->toBe((int) $item->id)
        ->and($result['items'][0]['code'])->toBe('KNEESTRAP-01-BLACK');
});

it('disambiguates shopee model_id zero on shared item_id via seller sku across colorways', function () {
    $shopeeCatalogItemId = 42831947180;
    $blackModelId = 371832093520;
    $whiteModelId = 371832093521;

    $black = Item::factory()->create([
        'code' => 'KNEESTRAP-01-BLACK',
        'shopee_item_id' => $shopeeCatalogItemId,
        'shopee_model_id' => $blackModelId,
    ]);
    $white = Item::factory()->create([
        'code' => 'KNEESTRAP-01-WHITE',
        'shopee_item_id' => $shopeeCatalogItemId,
        'shopee_model_id' => $whiteModelId,
    ]);

    foreach ([[$black, $blackModelId], [$white, $whiteModelId]] as [$linkedItem, $modelId]) {
        ItemMarketplaceLink::query()->create([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'shop_ref' => '',
            'shopee_item_id' => $shopeeCatalogItemId,
            'shopee_model_id' => $modelId,
            'tiktok_shop_product_id' => '',
            'tiktok_shop_sku_id' => '',
            'item_id' => (int) $linkedItem->id,
            'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
        ]);
    }

    $result = app(OmnichannelPostSellItemMatcher::class)->match(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        [[
            'sku' => 'KNEESTRAP-01-WHITE',
            'qty' => 1,
            'shopee_item_id' => $shopeeCatalogItemId,
            'shopee_model_id' => 0,
        ]],
    );

    expect($result['error'])->toBeNull()
        ->and($result['items'][0]['itemId'])->toBe((int) $white->id);
});

it('falls back to legacy items columns when link row is missing', function () {
    $item = Item::factory()->create([
        'code' => 'LEGACY-ONLY-LINK',
        'shopee_item_id' => 71001,
        'shopee_model_id' => 72001,
    ]);

    ItemMarketplaceLink::query()
        ->where('item_id', (int) $item->id)
        ->delete();

    $result = app(OmnichannelPostSellItemMatcher::class)->match(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        [[
            'shopee_item_id' => 71001,
            'shopee_model_id' => 72001,
            'qty' => 1,
        ]],
    );

    expect($result['error'])->toBeNull()
        ->and($result['items'][0]['itemId'])->toBe((int) $item->id);
});

it('blocks duplicate shopee pair on link table across different skus', function () {
    $owner = Item::factory()->create([
        'code' => 'LINK-OWNER',
        'shopee_item_id' => 88010,
        'shopee_model_id' => 99010,
    ]);
    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 88010,
        'shopee_model_id' => 99010,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $owner->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $candidate = Item::factory()->create([
        'code' => 'LINK-CANDIDATE',
        'shopee_item_id' => null,
        'shopee_model_id' => null,
    ]);

    $candidate->shopee_item_id = null;
    $candidate->shopee_model_id = null;
    $candidate->save();

    $result = app(ShopeeItemLinkApplier::class)->apply($candidate, 88010, 99010, []);

    expect($result['ok'])->toBeFalse()
        ->and($result['message'] ?? '')->toContain('LINK-OWNER');
});

it('upserts link row on successful shopee manual link', function () {
    $item = Item::factory()->create([
        'code' => 'UPSERT-SHP',
        'shopee_item_id' => null,
        'shopee_model_id' => null,
    ]);

    $result = app(ShopeeItemLinkApplier::class)->apply($item, 55001, 66001, []);

    expect($result['ok'])->toBeTrue();

    $row = ItemMarketplaceLink::query()
        ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
        ->where('shopee_item_id', 55001)
        ->where('shopee_model_id', 66001)
        ->first();

    expect($row)->not->toBeNull()
        ->and((int) $row->item_id)->toBe((int) $item->id);
});

it('merges tiktok upsert for same item pair regardless of shop_ref', function () {
    $item = Item::factory()->create([
        'code' => 'TT-SHOPREF-MERGE',
        'tiktok_shop_product_id' => 'PROD-MERGE-1',
        'tiktok_shop_sku_id' => 'SKU-MERGE-1',
    ]);

    $resolver = app(ItemMarketplaceLinkResolver::class);

    $resolver->upsertTikTokLink($item, 'PROD-MERGE-1', 'SKU-MERGE-1', '', null);
    $resolver->upsertTikTokLink($item, 'PROD-MERGE-1', 'SKU-MERGE-1', 'cipher-x', null);

    $rows = ItemMarketplaceLink::query()
        ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
        ->where('item_id', (int) $item->id)
        ->where('tiktok_shop_product_id', 'PROD-MERGE-1')
        ->where('tiktok_shop_sku_id', 'SKU-MERGE-1')
        ->orderBy('id')
        ->get();

    expect($rows)->toHaveCount(1)
        ->and((string) $rows->first()->shop_ref)->toBe('cipher-x');
});

it('merges shopee upsert for same item pair regardless of shop_ref', function () {
    $item = Item::factory()->create([
        'code' => 'SHP-SHOPREF-MERGE',
        'shopee_item_id' => 77001,
        'shopee_model_id' => 88001,
    ]);

    $resolver = app(ItemMarketplaceLinkResolver::class);

    $resolver->upsertShopeeLink($item, 77001, 88001, '', null);
    $resolver->upsertShopeeLink($item, 77001, 88001, 'shop-ref-9', null);

    $rows = ItemMarketplaceLink::query()
        ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
        ->where('item_id', (int) $item->id)
        ->where('shopee_item_id', 77001)
        ->where('shopee_model_id', 88001)
        ->orderBy('id')
        ->get();

    expect($rows)->toHaveCount(1)
        ->and((string) $rows->first()->shop_ref)->toBe('shop-ref-9');
});

it('resolves distinct colorways on the same shopee item_id via model_id and shop_ref', function () {
    $shopeeItemId = 5_153_743_876;
    $toscaModelId = 376_369_576_516;
    $oceanModelId = 376_369_576_517;

    $tosca = Item::factory()->create([
        'code' => 'FABRICBAND-03-TOSCA-MEDIUM',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $toscaModelId,
    ]);
    $ocean = Item::factory()->create([
        'code' => 'FABRICBAND-03-OCEANBLUE-MEDIUM',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $oceanModelId,
    ]);

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $toscaModelId,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $ocean->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);
    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => 'aria3-shop',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $toscaModelId,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $tosca->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);
    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => 'aria3-shop',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $oceanModelId,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $ocean->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $matcher = app(OmnichannelPostSellItemMatcher::class);

    $line = [
        'sku' => 'FABRICBAND-03-TOSCA-MEDIUM',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $toscaModelId,
        'qty' => 1,
    ];

    $withoutShop = $matcher->match(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, [$line]);

    expect($withoutShop['error'])->toBeNull()
        ->and($withoutShop['items'][0]['itemId'])->toBe((int) $tosca->id);

    $withShop = $matcher->match(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, [$line], 'aria3-shop');

    expect($withShop['error'])->toBeNull()
        ->and($withShop['items'][0]['itemId'])->toBe((int) $tosca->id)
        ->and($withShop['items'][0]['code'])->toBe('FABRICBAND-03-TOSCA-MEDIUM');

    $oceanMatch = $matcher->match(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, [[
        'sku' => 'FABRICBAND-03-OCEANBLUE-MEDIUM',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $oceanModelId,
        'qty' => 1,
    ]], 'aria3-shop');

    expect($oceanMatch['error'])->toBeNull()
        ->and($oceanMatch['items'][0]['itemId'])->toBe((int) $ocean->id);
});

it('resolves tiktok etalase link when link shop_ref differs from order shop_ref', function () {
    $item = Item::factory()->create([
        'code' => 'ANKLESTRAP-03-BLACK',
        'tiktok_shop_product_id' => 'PRIMARY-PROD-1',
        'tiktok_shop_sku_id' => 'PRIMARY-SKU-1',
    ]);

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'etalase-shop-cipher',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
        'tiktok_shop_product_id' => '1731162595051210247',
        'tiktok_shop_sku_id' => '1731317803947230727',
        'item_id' => (int) $item->id,
        'label' => 'etalase',
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $matcher = app(OmnichannelPostSellItemMatcher::class);

    $result = $matcher->match(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, [[
        'tiktok_shop_product_id' => '1731162595051210247',
        'tiktok_shop_sku_id' => '1731317803947230727',
        'sku' => 'ANKLESTRAP-03-BLACK',
        'qty' => 1,
    ]], 'order-tiktok-shop-cipher');

    expect($result['error'])->toBeNull()
        ->and($result['items'][0]['itemId'])->toBe((int) $item->id)
        ->and($result['items'][0]['code'])->toBe('ANKLESTRAP-03-BLACK');
});

it('resolves tiktok link with empty shop_ref when order supplies shop_ref', function () {
    $item = Item::factory()->create([
        'code' => 'EMPTY-SHOPREF-LINK',
        'tiktok_shop_product_id' => 'PROD-EMPTY-REF',
        'tiktok_shop_sku_id' => 'SKU-EMPTY-REF',
    ]);

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => '',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
        'tiktok_shop_product_id' => 'PROD-EMPTY-REF',
        'tiktok_shop_sku_id' => 'SKU-EMPTY-REF',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $result = app(OmnichannelPostSellItemMatcher::class)->match(
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        [[
            'tiktok_shop_product_id' => 'PROD-EMPTY-REF',
            'tiktok_shop_sku_id' => 'SKU-EMPTY-REF',
            'qty' => 1,
        ]],
        'some-order-shop-cipher',
    );

    expect($result['error'])->toBeNull()
        ->and($result['items'][0]['itemId'])->toBe((int) $item->id);
});

it('resolves secondary tiktok etalase link when primary item columns use another pair', function () {
    $item = Item::factory()->create([
        'code' => 'ANKLESTRAP-03-BLACK',
        'tiktok_shop_product_id' => 'PRIMARY-PROD-1',
        'tiktok_shop_sku_id' => 'PRIMARY-SKU-1',
    ]);

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => '',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
        'tiktok_shop_product_id' => '1731162595051210247',
        'tiktok_shop_sku_id' => '1731317803947230727',
        'item_id' => (int) $item->id,
        'label' => 'etalase',
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $result = app(OmnichannelPostSellItemMatcher::class)->match(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, [[
        'tiktok_shop_product_id' => '1731162595051210247',
        'tiktok_shop_sku_id' => '1731317803947230727',
        'sku' => 'ANKLESTRAP-03-BLACK',
        'qty' => 1,
    ]]);

    expect($result['error'])->toBeNull()
        ->and($result['items'][0]['itemId'])->toBe((int) $item->id)
        ->and($result['items'][0]['code'])->toBe('ANKLESTRAP-03-BLACK');
});

it('accepts shopee seller sku token order mismatch when model_id catalog link resolves', function () {
    $shopeeItemId = 9_501_128_291;
    $modelId = 376_369_576_600;

    $item = Item::factory()->create([
        'code' => 'FABRICBAND-03-BABYPINK-MEDIUM',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $modelId,
    ]);

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $modelId,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $result = app(OmnichannelPostSellItemMatcher::class)->match(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        [[
            'sku' => 'FABRICBAND-03-MEDIUM-BABYPINK',
            'shopee_item_id' => $shopeeItemId,
            'shopee_model_id' => $modelId,
            'qty' => 1,
        ]],
    );

    expect($result['error'])->toBeNull()
        ->and($result['items'][0]['itemId'])->toBe((int) $item->id)
        ->and($result['items'][0]['code'])->toBe('FABRICBAND-03-BABYPINK-MEDIUM');
});

it('accepts tiktok seller sku token order mismatch when product sku catalog link resolves', function () {
    $productId = '1731162595051210999';
    $skuId = '1731317803947230999';

    $item = Item::factory()->create([
        'code' => 'FABRICBAND-03-BABYPINK-MEDIUM',
        'tiktok_shop_product_id' => $productId,
        'tiktok_shop_sku_id' => $skuId,
    ]);

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => '',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
        'tiktok_shop_product_id' => $productId,
        'tiktok_shop_sku_id' => $skuId,
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $result = app(OmnichannelPostSellItemMatcher::class)->match(
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        [[
            'sku' => 'FABRICBAND-03-MEDIUM-BABYPINK',
            'tiktok_shop_product_id' => $productId,
            'tiktok_shop_sku_id' => $skuId,
            'qty' => 1,
        ]],
    );

    expect($result['error'])->toBeNull()
        ->and($result['items'][0]['itemId'])->toBe((int) $item->id)
        ->and($result['items'][0]['code'])->toBe('FABRICBAND-03-BABYPINK-MEDIUM');
});

it('blocks duplicate tiktok pair on link table across different skus', function () {
    Item::factory()->create([
        'code' => 'TT-LINK-OWNER',
        'tiktok_shop_product_id' => 'PROD-LINK-1',
        'tiktok_shop_sku_id' => 'SKU-LINK-1',
    ]);
    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => '',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
        'tiktok_shop_product_id' => 'PROD-LINK-1',
        'tiktok_shop_sku_id' => 'SKU-LINK-1',
        'item_id' => (int) Item::query()->where('code', 'TT-LINK-OWNER')->value('id'),
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $candidate = Item::factory()->create([
        'code' => 'TT-LINK-CAND',
        'tiktok_shop_product_id' => null,
        'tiktok_shop_sku_id' => null,
    ]);

    $result = app(TikTokShopItemLinkApplier::class)->apply($candidate, 'PROD-LINK-1', 'SKU-LINK-1', []);

    expect($result['ok'])->toBeFalse()
        ->and($result['message'] ?? '')->toContain('TT-LINK-OWNER');
});