<?php

use App\Models\Transaction;
use App\Services\Jubelio\JubelioResiScanService;
use Illuminate\Support\Facades\Artisan;

it('normalizes tiktok suffixed and bare invoices to the same group key', function () {
    $orderRef = '587480464896329306';
    $service = app(JubelioResiScanService::class);

    expect($service->omnichannelDuplicateSellGroupKey('TT-'.$orderRef))
        ->toBe('TT-'.$orderRef)
        ->and($service->omnichannelDuplicateSellGroupKey('TT-'.$orderRef.'-32327'))
        ->toBe('TT-'.$orderRef);
});

it('lists duplicate sell groups via omnichannel audit command', function () {
    $orderRef = '588444555666777888';
    $bare = 'TT-'.$orderRef;
    $suffixed = 'TT-'.$orderRef.'-32327';

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $bare,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'date' => now()->toDateString(),
    ]);

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $suffixed,
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
        'date' => now()->toDateString(),
    ]);

    Artisan::call('omnichannel:audit-duplicate-sells', ['--json' => true]);

    $payload = json_decode(Artisan::output(), true);

    expect($payload)->toBeArray()
        ->and($payload['duplicate_group_count'])->toBeGreaterThanOrEqual(1);

    $keys = array_column($payload['duplicate_groups'], 'group_key');
    expect($keys)->toContain('TT-'.$orderRef);
});