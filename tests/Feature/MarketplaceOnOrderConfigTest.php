<?php

it('enables marketplace on_order reserve by default', function () {
    expect((bool) config('marketplace.on_order.enabled'))->toBeTrue();
});

it('allows disabling marketplace on_order via config', function () {
    config(['marketplace.on_order.enabled' => false]);

    expect(app(\App\Services\Marketplace\ShopeePushWebhookOnOrderApplicator::class)->enabled())->toBeFalse();
});