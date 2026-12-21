<?php

use App\Services\Marketplace\MarketplaceShippingAgentResolver;
use Tests\TestCase;

uses(TestCase::class);

it('normalizes carrier plus service for filter labels', function () {
    $resolver = app(MarketplaceShippingAgentResolver::class);

    expect($resolver->normalizeForFilter('JNE Regular'))->toBe('JNE Reguler')
        ->and($resolver->normalizeForFilter('J&T Express'))->toBe('J&T Express')
        ->and($resolver->normalizeForFilter('J&T Cargo'))->toBe('J&T Cargo')
        ->and($resolver->normalizeForFilter('SPX Instant'))->toBe('SPX Instant / Sameday')
        ->and($resolver->normalizeForFilter('Anteraja Sameday'))->toBe('Anteraja Sameday')
        ->and($resolver->normalizeForFilter('JNE Expres'))->toBe('JNE Express')
        ->and($resolver->normalizeForFilter('JNT Reguler'))->toBe('J&T Reguler')
        ->and($resolver->normalizeForFilter('IDX'))->toBe('IDX')
        ->and($resolver->normalizeForFilter('Paxel'))->toBe('Paxel');
});

it('extracts shopee allocated carrier before checkout placeholder', function () {
    $resolver = app(MarketplaceShippingAgentResolver::class);

    $agent = $resolver->extractFromShopeeDetail([
        'checkout_shipping_carrier' => 'Reguler (Cashless)',
        'shipping_carrier' => 'Reguler (Cashless)',
        'package_list' => [
            ['shipping_carrier' => 'J&T Express'],
        ],
    ]);

    expect($agent)->toBe('J&T Express');
});

it('labels shopee checkout placeholder without 3pl allocation', function () {
    $resolver = app(MarketplaceShippingAgentResolver::class);

    $agent = $resolver->extractFromShopeeDetail([
        'checkout_shipping_carrier' => 'Reguler (Cashless)',
        'package_list' => [],
    ]);

    expect($agent)->toBe('Reguler (Belum Alokasi)');
});

it('combines tiktok shipping provider and delivery option', function () {
    $resolver = app(MarketplaceShippingAgentResolver::class);

    expect($resolver->extractFromTikTokDetail([
        'shipping_provider_name' => 'JNE',
        'delivery_option_name' => 'Reguler',
    ]))->toBe('JNE Reguler')
        ->and($resolver->extractFromTikTokDetail([
            'delivery_option_name' => 'Reguler',
            'shipping_provider_name' => 'J&T Express',
        ]))->toBe('J&T Express')
        ->and($resolver->extractFromTikTokDetail([
            'shipping_provider_name' => 'J&T Express Hemat',
        ]))->toBe('J&T Express Hemat');
});

it('detects instant or same-day shipping agents', function () {
    $resolver = app(MarketplaceShippingAgentResolver::class);

    expect($resolver->isInstantOrSameDay('SPX Instant / Sameday'))->toBeTrue()
        ->and($resolver->isInstantOrSameDay('Anteraja Sameday'))->toBeTrue()
        ->and($resolver->isInstantOrSameDay('JNE Reguler'))->toBeFalse()
        ->and($resolver->isInstantOrSameDay(null))->toBeFalse();
});

it('keeps full courier wording for export while filters stay composite', function () {
    $resolver = app(MarketplaceShippingAgentResolver::class);

    $row = ['shipping_carrier' => 'SPX Instant'];

    expect($resolver->extractDisplayFromShopeeDetail($row))->toBe('SPX Instant')
        ->and($resolver->extractFromShopeeDetail($row))->toBe('SPX Instant / Sameday')
        ->and($resolver->resolveKurirForExport('shopee', $row, null, 'Instant'))->toBe('SPX Instant');
});

it('treats bare stored labels as incomplete and prefers richer replacements', function () {
    $resolver = app(MarketplaceShippingAgentResolver::class);

    expect($resolver->storedLabelLooksIncomplete('Reguler'))->toBeTrue()
        ->and($resolver->storedLabelLooksIncomplete('JNE Reguler'))->toBeFalse()
        ->and($resolver->shouldReplaceStoredAgent('Reguler', 'JNE Reguler'))->toBeTrue()
        ->and($resolver->shouldReplaceStoredAgent('JNE Reguler', 'JNE'))->toBeFalse();
});