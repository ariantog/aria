<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket as OpsBucket;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus as Status;
use App\Services\Marketplace\OmnichannelOrdersWorkflowBadgeCounts as BadgeCounts;
use App\Services\PermissionGenerator;
use Illuminate\Support\Facades\DB;

/**
 * ari, 2027-01-02: "i'm wondering if belum scan should have its own tab? instead of throwing it into the error
 * tab, it will bloat the error number, usually belum scan only lasts a day. if it lasts more than 1 day, then
 * user should investigate". On the card that followed, ari picked "Own tab, with a 1-day mark".
 *
 * The "Perlu Scan" pill lists the orders that wait for the AWB scan. They are never errors, they stay in Siap
 * Proses too, and each row says how long it has waited: amber after a day.
 */
beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    $this->travelTo(now()->setTime(14, 0));
    $this->user = User::factory()->create(['id' => User::SUPERADMIN_ID]);
});

function waitingForScanOrder(string $ref, array $attributes = []): MarketplaceChannelOrder
{
    return createMarketplaceChannelOrder(array_merge([
        'channel' => 'shopee',
        'order_ref' => $ref,
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
        'awb_document_requested_at' => now()->subHours(3),
        'awb_document_ready_at' => now()->subHours(3),
        'awb_printed_at' => now()->subHours(2),
        'last_event_at' => now()->subHours(3),
        'first_received_at' => now()->subHours(5),
    ], $attributes));
}

function waitingForScanPage(string $bucket): \Illuminate\Testing\TestResponse
{
    return test()->actingAs(test()->user)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'ops_bucket' => $bucket]))
        ->assertOk();
}

function waitingForScanPillNumbers(\Illuminate\Testing\TestResponse $page): array
{
    preg_match_all('/omnichannel-pill-count-(\w+)">([\d,]+)</', $page->getContent(), $numbers);

    return array_combine($numbers[1], $numbers[2]);
}

it('lists the orders that wait for the scan in their own tab, and nothing else', function () {
    $shopee = waitingForScanOrder('SCAN-WAIT-SHOPEE');
    $tiktok = waitingForScanOrder('SCAN-WAIT-TIKTOK', [
        'channel' => 'tiktok',
        'commerce_platform' => 'tiktok',
        'order_status' => 'AWAITING_COLLECTION',
    ]);
    // Waiting is never an error, however long it lasts.
    $old = waitingForScanOrder('SCAN-WAIT-45-DAYS', [
        'awb_document_requested_at' => now()->subDays(45), 'awb_document_ready_at' => now()->subDays(45),
        'awb_printed_at' => now()->subDays(45), 'last_event_at' => now()->subDays(45), 'first_received_at' => now()->subDays(46),
    ]);
    // No AWB yet, already scanned, handed to the courier by button, shipped, closed by hand: none of them waits.
    $noAwb = waitingForScanOrder('SCAN-NO-AWB', [
        'awb_document_requested_at' => null, 'awb_document_ready_at' => null, 'awb_printed_at' => null,
    ]);
    $scanned = waitingForScanOrder('SCAN-DONE', ['awb_scanned_at' => now()->subHour()]);
    $handedOver = waitingForScanOrder('SCAN-HANDED-OVER', ['ready_to_ship_cleared_at' => now()->subHour()]);
    $shipped = waitingForScanOrder('SCAN-SHIPPED', ['order_status' => 'SHIPPED']);
    $closed = waitingForScanOrder('SCAN-CLOSED', ['ops_manually_finished_at' => now()->subHour()]);

    expect($shopee->ops_bucket_code)->toBe(OpsBucket::BUCKET_UNPROCESSED)
        ->and($shopee->error_status)->toBeNull()
        ->and($tiktok->ops_bucket_code)->toBe(OpsBucket::BUCKET_UNPROCESSED)
        ->and($tiktok->error_status)->toBeNull()
        ->and($old->ops_bucket_code)->toBe(OpsBucket::BUCKET_UNPROCESSED)
        ->and($old->error_status)->toBeNull()
        ->and($handedOver->ops_bucket_code)->not->toBe(OpsBucket::BUCKET_UNPROCESSED);

    $page = waitingForScanPage(OpsBucket::BUCKET_NEED_AWB_PRINT);
    $page->assertSee('data-testid="omnichannel-pill-need_awb_print"', false)
        ->assertSee('SCAN-WAIT-SHOPEE', false)
        ->assertSee('SCAN-WAIT-TIKTOK', false)
        ->assertSee('SCAN-WAIT-45-DAYS', false);
    foreach ([$noAwb, $scanned, $handedOver, $shipped, $closed] as $other) {
        $page->assertDontSee($other->order_ref, false);
    }

    // The number is what the tab lists, and the same orders still count in Siap Proses.
    expect($page->viewData('rows')->total())->toBe(3)
        ->and(waitingForScanPillNumbers($page))->toMatchArray(['need_awb_print' => '3', 'unprocessed' => '4']);

    $siapProses = waitingForScanPage(OpsBucket::BUCKET_UNPROCESSED);
    $siapProses->assertSee('SCAN-WAIT-SHOPEE', false)->assertSee('SCAN-WAIT-TIKTOK', false)->assertSee('SCAN-NO-AWB', false);
    expect($siapProses->viewData('rows')->total())->toBe(4);
});

it('says on the row how long the order has waited, amber after a day', function () {
    $fresh = waitingForScanOrder('SCAN-WAIT-3H');
    $minutes = waitingForScanOrder('SCAN-WAIT-20M', [
        'awb_document_requested_at' => now()->subMinutes(20), 'awb_document_ready_at' => now()->subMinutes(20),
        'awb_printed_at' => now()->subMinutes(10),
    ]);
    $late = waitingForScanOrder('SCAN-WAIT-2D', [
        'awb_document_requested_at' => now()->subHours(50), 'awb_document_ready_at' => now()->subHours(50),
        'awb_printed_at' => now()->subHours(49), 'last_event_at' => now()->subHours(2),
    ]);
    $noAwb = waitingForScanOrder('SCAN-NO-AWB', [
        'awb_document_requested_at' => null, 'awb_document_ready_at' => null, 'awb_printed_at' => null,
    ]);

    // Minta AWB done, label still on its way: the AWB column says so, the status only adds the wait.
    $labelPending = waitingForScanOrder('SCAN-LABEL-PENDING', ['awb_document_ready_at' => null, 'awb_printed_at' => null]);

    // The same row in every tab: here Siap Proses, where these orders also are.
    $html = waitingForScanPage(OpsBucket::BUCKET_UNPROCESSED)->getContent();

    expect($html)
        ->toContain('data-testid="omnichannel-order-scan-wait-'.$labelPending->id.'">Menunggu 3 jam</div>')
        ->not->toContain('data-testid="omnichannel-order-ops-chip-'.$labelPending->id.'"')
        ->toContain('data-testid="omnichannel-order-scan-wait-'.$fresh->id.'">3 jam</span>')
        ->toContain('data-testid="omnichannel-order-scan-wait-'.$minutes->id.'">20 menit</span>')
        ->toContain('data-testid="omnichannel-order-scan-wait-'.$late->id.'">2 hari</span>')
        ->not->toContain('omnichannel-order-scan-wait-'.$noAwb->id);

    // Only the late row is amber, and its hint says what to check and since when it waits.
    $chip = static function (string $html, int $id): string {
        preg_match('/<div class="([^"]*)"\s+title="([^"]*)"\s+data-testid="omnichannel-order-ops-chip-'.$id.'">Perlu scan AWB/', $html, $m);

        return ($m[1] ?? '').' | '.($m[2] ?? '');
    };
    expect($chip($html, $late->id))->toContain('text-amber-800')
        ->toContain('Sudah lebih dari 1 hari menunggu scan')
        ->toContain('Menunggu scan sejak '.now()->subHours(50)->format('d/m/Y H:i'))
        ->and($chip($html, $fresh->id))->toContain('text-gray-600')
        ->not->toContain('text-amber-800')
        ->not->toContain('Sudah lebih dari 1 hari')
        ->toContain('Menunggu scan sejak '.now()->subHours(3)->format('d/m/Y H:i'));
});

it('turns the number on the pill amber once an order has waited longer than a day', function () {
    waitingForScanOrder('SCAN-WAIT-3H');

    $badge = static function (\Illuminate\Testing\TestResponse $page): string {
        preg_match('/<span class="([^"]*)" data-testid="omnichannel-pill-count-need_awb_print">/', $page->getContent(), $m);

        return $m[1] ?? '';
    };

    $page = waitingForScanPage(OpsBucket::BUCKET_UNPROCESSED);
    expect($badge($page))->toContain('bg-gray-200')->not->toContain('bg-amber-500')
        ->and($page->viewData('workflowBadgeCounts')[BadgeCounts::KEY_WAITING_FOR_SCAN_LATE])->toBe(0);

    waitingForScanOrder('SCAN-WAIT-2D', [
        'awb_document_requested_at' => now()->subHours(50), 'awb_document_ready_at' => now()->subHours(50),
        'awb_printed_at' => now()->subHours(49),
    ]);

    $page = waitingForScanPage(OpsBucket::BUCKET_UNPROCESSED);
    expect($badge($page))->toContain('bg-amber-500')->not->toContain('bg-gray-200')
        ->and($page->viewData('workflowBadgeCounts')[BadgeCounts::KEY_WAITING_FOR_SCAN_LATE])->toBe(1)
        ->and(waitingForScanPillNumbers($page)['need_awb_print'])->toBe('2');
    $page->assertSee('1 order sudah lebih dari 1 hari menunggu scan', false);
});

it('puts the longest wait on top of the tab', function () {
    waitingForScanOrder('SCAN-WAIT-B-3H', ['last_event_at' => now()->subMinutes(5)]);
    waitingForScanOrder('SCAN-WAIT-A-2D', [
        'awb_document_requested_at' => now()->subHours(50), 'awb_document_ready_at' => now()->subHours(50),
        'awb_printed_at' => now()->subHours(49), 'last_event_at' => now()->subMinutes(1),
    ]);
    waitingForScanOrder('SCAN-WAIT-C-9H', [
        'awb_document_requested_at' => now()->subHours(9), 'awb_document_ready_at' => now()->subHours(9),
        'awb_printed_at' => now()->subHours(8), 'last_event_at' => now()->subMinutes(30),
    ]);

    waitingForScanPage(OpsBucket::BUCKET_NEED_AWB_PRINT)
        ->assertSeeInOrder(['SCAN-WAIT-A-2D', 'SCAN-WAIT-C-9H', 'SCAN-WAIT-B-3H'], false);

    // Siap Proses keeps its own order: the latest news first.
    waitingForScanPage(OpsBucket::BUCKET_UNPROCESSED)
        ->assertSeeInOrder(['SCAN-WAIT-A-2D', 'SCAN-WAIT-B-3H', 'SCAN-WAIT-C-9H'], false);
});

it('counts the wait from Minta AWB, else the label, else the last push', function () {
    $service = app(OpsBucket::class);

    $minta = waitingForScanOrder('SCAN-SINCE-MINTA', [
        'awb_document_requested_at' => now()->subHours(6), 'awb_document_ready_at' => now()->subHours(5),
        'awb_printed_at' => now()->subHours(4),
    ]);
    // A TikTok label made outside Aria: only the marketplace's last push says since when it waits.
    $outside = waitingForScanOrder('SCAN-SINCE-PUSH', [
        'channel' => 'tiktok', 'commerce_platform' => 'tiktok', 'order_status' => 'AWAITING_COLLECTION',
        'awb_document_requested_at' => null, 'awb_document_ready_at' => null, 'awb_printed_at' => null,
        'last_event_at' => now()->subHours(30),
    ]);
    $scanned = waitingForScanOrder('SCAN-SINCE-DONE', ['awb_scanned_at' => now()]);

    expect($service->waitingForScanSince($minta)?->equalTo(now()->subHours(6)))->toBeTrue()
        ->and(OpsBucket::waitingForScanIsLate($service->waitingForScanSince($minta)))->toBeFalse()
        ->and($service->waitingForScanSince($outside)?->equalTo(now()->subHours(30)))->toBeTrue()
        ->and(OpsBucket::waitingForScanIsLate($service->waitingForScanSince($outside)))->toBeTrue()
        ->and($service->waitingForScanSince($scanned))->toBeNull()
        ->and($outside->workflow_status)->toBe(Status::READY_TO_PROCESS);

    // The list and the number use the same time as the row.
    $late = MarketplaceChannelOrder::query();
    $service->applyWaitingForScanLateFilter($late);
    expect($late->pluck('order_ref')->all())->toBe(['SCAN-SINCE-PUSH']);
});

it('adds no query to the page: the number comes with the Siap Proses count', function () {
    waitingForScanOrder('SCAN-WAIT-3H');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $page = waitingForScanPage(OpsBucket::BUCKET_UNPROCESSED);
    $counts = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'marketplace_channel_orders')
        && preg_match('/count\(|sum\(/i', $q['query']) === 1)->values();
    DB::disableQueryLog();

    // Siap Proses with Perlu Scan and Request Batal, Error, and the total of the open tab: as before the pill.
    expect($counts)->toHaveCount(3)
        ->and($counts[0]['query'])->toContain('waiting_for_scan')->toContain('waiting_for_scan_late')
        ->and(waitingForScanPillNumbers($page)['need_awb_print'])->toBe('1');
});
