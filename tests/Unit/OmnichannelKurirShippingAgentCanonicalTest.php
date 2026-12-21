<?php

use App\Models\User;
use App\Services\Marketplace\OmnichannelKurirFilterCatalog;
use App\Services\Marketplace\OmnichannelKurirShippingAgentCanonical;
use App\Services\Marketplace\MarketplaceWebhookInboxQuery;
use Tests\TestCase;

uses(TestCase::class);

it('maps legacy spellings to canonical kurir labels', function () {
    $canonical = app(OmnichannelKurirShippingAgentCanonical::class);

    expect($canonical->canonicalLabel('JNE Expres'))->toBe('JNE Express')
        ->and($canonical->canonicalLabel('JNT Reguler'))->toBe('J&T Reguler')
        ->and($canonical->canonicalLabel('Sicepat Reg'))->toBe('SiCepat Reg')
        ->and($canonical->canonicalLabel('Sicepat Ekonomis'))->toBe('SiCepat Ekonomis');
});

it('expands filter match values to all legacy variants', function () {
    $canonical = app(OmnichannelKurirShippingAgentCanonical::class);

    expect($canonical->filterMatchValues('JNE Express'))->toEqualCanonicalizing(['JNE Express', 'JNE Expres'])
        ->and($canonical->filterMatchValues('J&T Reguler'))->toEqualCanonicalizing(['J&T Reguler', 'JNT Reguler', 'J&T Regular', 'JNT Regular'])
        ->and($canonical->filterMatchValues('SiCepat Reg'))->toEqualCanonicalizing([
            'SiCepat Reg',
            'Sicepat Reg',
            'SiCepat Reguler',
            'Sicepat Reguler',
        ]);
});

it('has no duplicate dedupe keys in canonical kurir catalog', function () {
    $catalog = app(OmnichannelKurirFilterCatalog::class);
    $canonical = app(OmnichannelKurirShippingAgentCanonical::class);

    $keys = [];
    foreach ($catalog->canonicalLabels() as $label) {
        $key = $canonical->dedupeKey($label);
        expect(isset($keys[$key]))->toBeFalse("duplicate kurir key for label: {$label}");
        $keys[$key] = $label;
    }
});

it('collapses db distinct values into single canonical dropdown options', function () {
    $catalog = app(OmnichannelKurirFilterCatalog::class);

    $options = $catalog->optionsForDropdown([
        'JNE Express',
        'JNE Expres',
        'JNT Reguler',
        'Sicepat Reg',
        'SiCepat Reg',
        'Sicepat Ekonomis',
        'SiCepat Ekonomis',
    ]);

    expect($options)->toContain('JNE Express', 'J&T Reguler', 'SiCepat Reg', 'SiCepat Ekonomis')
        ->and($options)->not->toContain('JNE Expres', 'JNT Reguler', 'Sicepat Reg', 'Sicepat Ekonomis');
});

it('distinct shipping agent options dedupe legacy spellings from db', function () {
    if (! \Illuminate\Support\Facades\Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')) {
        $this->markTestSkipped('Run migration 2026_12_01_120000_add_shipping_agent_to_marketplace_channel_orders');
    }

    $inbox = app(MarketplaceWebhookInboxQuery::class);

    $filters = [
        'channel' => 'all',
        'date_from' => now()->subDays(7),
        'date_to' => now(),
        'warehouse_id' => 0,
        'order_ref' => null,
        'tracking' => null,
        'shop_ref' => null,
        'order_status' => null,
        'list_status' => ['mode' => 'default'],
    ];

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'DEDUPE-JNE-EXPRES',
        'order_status' => 'PROCESSED',
        'shipping_agent' => 'JNE Expres',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'DEDUPE-SICEPAT-REG',
        'order_status' => 'AWAITING_COLLECTION',
        'shipping_agent' => 'Sicepat Reg',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $options = $inbox->distinctShippingAgentOptions($filters, User::factory()->create(['id' => 1]));

    $jneExpressCount = count(array_filter($options, fn (string $o) => $o === 'JNE Express'));
    $sicepatRegCount = count(array_filter($options, fn (string $o) => $o === 'SiCepat Reg'));

    expect($jneExpressCount)->toBeLessThanOrEqual(1)
        ->and($sicepatRegCount)->toBeLessThanOrEqual(1)
        ->and($options)->not->toContain('JNE Expres', 'Sicepat Reg');
});