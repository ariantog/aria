<?php

use App\Services\Marketplace\MarketplaceShippingAgentResolver;

it('normalizes common courier names', function () {
    $resolver = app(MarketplaceShippingAgentResolver::class);

    expect($resolver->normalizeForFilter('  jne express  '))->toBe('JNE')
        ->and($resolver->normalizeForFilter('jnt'))->toBe('JNT')
        ->and($resolver->normalizeForFilter('SPX EXPRESS'))->toBe('SPX Express')
        ->and($resolver->normalizeForFilter('sameday instant'))->toBe('Instant');
});

it('extracts shopee shipping_carrier from detail row', function () {
    $resolver = app(MarketplaceShippingAgentResolver::class);

    $agent = $resolver->extractFromShopeeDetail([
        'shipping_carrier' => 'J&T Express',
        'package_list' => [
            ['shipping_carrier' => 'Ninja Van'],
        ],
    ]);

    expect($agent)->toBe('JNT');
});

it('detects instant or same-day shipping agents', function () {
    $resolver = app(MarketplaceShippingAgentResolver::class);

    expect($resolver->isInstantOrSameDay('Instant'))->toBeTrue()
        ->and($resolver->isInstantOrSameDay('Shopee Instant Kurir'))->toBeTrue()
        ->and($resolver->isInstantOrSameDay('JNE'))->toBeFalse()
        ->and($resolver->isInstantOrSameDay(null))->toBeFalse();
});

it('extracts tiktok shipping provider and instant delivery', function () {
    $resolver = app(MarketplaceShippingAgentResolver::class);

    expect($resolver->extractFromTikTokDetail([
        'shipping_provider_name' => 'JNE',
    ]))->toBe('JNE')
        ->and($resolver->extractFromTikTokDetail([
            'delivery_option' => 'INSTANT_DELIVERY',
        ]))->toBe('Instant');
});

it('keeps full courier wording for export while filters stay normalized', function () {
    $resolver = app(MarketplaceShippingAgentResolver::class);

    $row = ['shipping_carrier' => 'SPX Instant'];

    expect($resolver->extractDisplayFromShopeeDetail($row))->toBe('SPX Instant')
        ->and($resolver->extractFromShopeeDetail($row))->toBe('Instant')
        ->and($resolver->resolveKurirForExport('shopee', $row, null, 'Instant'))->toBe('SPX Instant')
        ->and($resolver->resolveKurirForExport('shopee', null, null, 'JNE'))->toBe('JNE');
});