<?php

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\OmnichannelAwbPdfStorage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

it('purges aged omnichannel awb cache files and db pointers', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_stored_path')) {
        $this->markTestSkipped('awb_stored_path column required');
    }

    Storage::fake(OmnichannelAwbPdfStorage::DISK);

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => 'OLD-AWB-ORDER',
        'shop_ref' => '100',
        'order_status' => 'READY_TO_SHIP',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $storage = app(OmnichannelAwbPdfStorage::class);
    $storage->store('shopee', 'OLD-AWB-ORDER', '%PDF-1.4'.PHP_EOL.'test');

    $order = MarketplaceChannelOrder::query()->where('order_ref', 'OLD-AWB-ORDER')->firstOrFail();
    $order->awb_stored_at = now()->subDays(10);
    $order->save();

    Artisan::call('app:cleanup-omnichannel-awb-storage', ['--days' => 7]);
    expect(Artisan::output())->toContain('Omnichannel AWB cache cleanup complete');

    $order->refresh();
    expect($order->awb_stored_path)->toBeNull()
        ->and($order->awb_stored_at)->toBeNull();
});