<?php

use App\Services\Marketplace\OmnichannelKurirFilterCatalog;
use Tests\TestCase;

uses(TestCase::class);

it('includes canonical kurir labels in fixed ops order', function () {
    $catalog = app(OmnichannelKurirFilterCatalog::class);
    $labels = $catalog->canonicalLabels();

    expect($labels)->toContain('JNE Reguler', 'J&T Reguler', 'SPX Instant / Sameday', 'J&T Cargo')
        ->and($labels)->not->toContain('JNE Expres', 'JNT Reguler')
        ->and($labels[0])->toBe('SPX')
        ->and(array_search('JNE Reguler', $labels, true))->toBeLessThan(array_search('SiCepat', $labels, true));
});

it('merges db distinct values and drops incomplete bare labels from dropdown', function () {
    $catalog = app(OmnichannelKurirFilterCatalog::class);

    $options = $catalog->optionsForDropdown([
        'Reguler',
        'JNE',
        'Custom Courier XYZ',
        'JNE Reguler',
    ]);

    expect($options)->toContain('JNE Reguler', 'Custom Courier XYZ')
        ->and($options)->not->toContain('Reguler', 'JNE')
        ->and($options)->toContain('SPX', 'Anteraja Sameday');
});