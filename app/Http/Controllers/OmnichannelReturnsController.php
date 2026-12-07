<?php

namespace App\Http\Controllers;

use App\Models\MarketplaceChannelOrder;
use App\Models\Omnichannel;
use App\Services\Marketplace\OmnichannelMarketplaceReturnWorkflow;
use App\Services\Marketplace\OmnichannelPostReturnEligibility;
use App\Services\Marketplace\OmnichannelReturnOrderPoster;
use App\Services\Marketplace\OmnichannelReturnManualAllChannelsListingPush;
use App\Services\Marketplace\OmnichannelReturnManualShopeeListingPush;
use App\Services\Marketplace\OmnichannelReturnVerifyBundleFollowUp;
use App\Services\Marketplace\OmnichannelReturnVerifyListingPush;
use App\Services\Marketplace\OmnichannelReturnVerifyPostFollowUp;
use App\Services\Marketplace\OmnichannelReturnQueueReconciler;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class OmnichannelReturnsController extends Controller
{
    public function index(
        Request $request,
        OmnichannelMarketplaceReturnWorkflow $workflow,
        OmnichannelPostReturnEligibility $eligibility,
    ): View {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $filters = [
            'channel' => strtolower(trim((string) $request->query('channel', 'all'))),
            'status' => strtolower(trim((string) $request->query('status', OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION))),
            'invoice' => trim((string) $request->query('invoice', '')),
            'date_from' => trim((string) $request->query('date_from', '')),
            'date_to' => trim((string) $request->query('date_to', '')),
            'per_page' => max(5, min(100, (int) $request->query('per_page', 20))),
        ];

        if (! in_array($filters['status'], OmnichannelMarketplaceReturnWorkflow::WORKFLOW_STATUSES, true)) {
            $filters['status'] = OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION;
        }

        $tableReady = Schema::hasTable('marketplace_channel_orders');
        $rows = null;
        $stats = [];
        $rejectByOrderId = [];
        $existingReturnByOrderId = [];

        $reconciler = app(OmnichannelReturnQueueReconciler::class);
        $manualShopeePush = app(OmnichannelReturnManualShopeeListingPush::class);
        $manualAllChannelsPush = app(OmnichannelReturnManualAllChannelsListingPush::class);
        $auditSummary = app(\App\Services\Marketplace\MarketplaceListingPushAuditSummary::class);
        $canPushShopeeListingByOrderId = [];
        $canPushAllChannelsListingByOrderId = [];
        $shopeeListingStatusByOrderId = [];

        if ($tableReady) {
            $stats = $workflow->statsCounts();
            $rows = $workflow->listQuery($filters)
                ->paginate($filters['per_page'])
                ->withQueryString();

            if ($workflow->verifyColumnsReady()) {
                $rows->load('returnVerifiedBy:id,username');
            }
            if ($workflow->dismissColumnsReady()) {
                $rows->load('returnDismissedBy:id,username');
            }

            foreach ($rows as $row) {
                $rejectByOrderId[$row->id] = $eligibility->rejectReason($row);
                $txnId = $reconciler->detectExistingReturnTransactionId($row);
                if ($txnId !== null) {
                    $existingReturnByOrderId[$row->id] = $txnId;
                }
                $canPushShopeeListingByOrderId[$row->id] = $manualShopeePush->canPush($row);
                $canPushAllChannelsListingByOrderId[$row->id] = $manualAllChannelsPush->canPush($row);
                if ($canPushShopeeListingByOrderId[$row->id]) {
                    $shopeeListingStatusByOrderId[$row->id] = $auditSummary->summarizeChannelBatch(
                        (string) $row->order_ref,
                        \App\Services\Marketplace\MarketplaceListingStockPusher::TRIGGER_RETURN_MANUAL_SHOPEE,
                        'shopee',
                    );
                }
            }
        }

        return view('omnichannel.returns', [
            'filters' => $filters,
            'rows' => $rows,
            'stats' => $stats,
            'tableReady' => $tableReady,
            'verifyReady' => $workflow->verifyColumnsReady(),
            'dismissReady' => $workflow->dismissColumnsReady(),
            'rejectByOrderId' => $rejectByOrderId,
            'existingReturnByOrderId' => $existingReturnByOrderId,
            'workflow' => $workflow,
            'eligibility' => $eligibility,
            'canPushShopeeListingByOrderId' => $canPushShopeeListingByOrderId,
            'canPushAllChannelsListingByOrderId' => $canPushAllChannelsListingByOrderId,
            'shopeeListingStatusByOrderId' => $shopeeListingStatusByOrderId,
        ]);
    }

    public function pushAllChannelsListing(
        Request $request,
        MarketplaceChannelOrder $marketplaceChannelOrder,
        OmnichannelReturnManualAllChannelsListingPush $manualPush,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        if (! $manualPush->canPush($marketplaceChannelOrder)) {
            return back()->with('error', 'Push semua channel tidak tersedia untuk return ini (baris SKU dan gudang terpetakan diperlukan).');
        }

        $stats = $manualPush->push($marketplaceChannelOrder);
        $message = $manualPush->flashMessage($stats, (string) $marketplaceChannelOrder->order_ref);
        $level = $manualPush->flashLevel($stats);

        return back()->with($level, $message);
    }

    public function pushShopeeListing(
        Request $request,
        MarketplaceChannelOrder $marketplaceChannelOrder,
        OmnichannelReturnManualShopeeListingPush $manualPush,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        if (! $manualPush->canPush($marketplaceChannelOrder)) {
            return back()->with('error', 'Push Shopee listing is not available for this return (Shopee channel, lines, and mapped warehouse required).');
        }

        $stats = $manualPush->push($marketplaceChannelOrder);
        $message = $manualPush->flashMessage($stats, (string) $marketplaceChannelOrder->order_ref);
        $level = $manualPush->flashLevel($stats);

        return back()->with($level, $message);
    }

    public function verify(
        Request $request,
        MarketplaceChannelOrder $marketplaceChannelOrder,
        OmnichannelMarketplaceReturnWorkflow $workflow,
        OmnichannelReturnVerifyPostFollowUp $verifyPostFollowUp,
        OmnichannelReturnVerifyListingPush $verifyListingPush,
        OmnichannelReturnVerifyBundleFollowUp $verifyBundle,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $workflow->verify(
                $marketplaceChannelOrder,
                $request->user(),
                $validated['note'] ?? null,
            );
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        $orderRef = (string) $marketplaceChannelOrder->order_ref;
        $parts = ['Return '.$orderRef.' diverifikasi.'];

        $postResult = $verifyPostFollowUp->afterVerify($marketplaceChannelOrder);
        $parts = $verifyPostFollowUp->appendFlashParts($postResult, $parts);
        $level = $verifyPostFollowUp->flashLevel($postResult, 'success');

        if ($verifyBundle->shouldRunListing()) {
            $bundle = $verifyBundle->afterVerifyListing($marketplaceChannelOrder);
            $parts = $verifyBundle->appendListingFlashParts($bundle, $parts);
            if (($bundle['listing']['pushed'] ?? 0) === 0 && ($bundle['listing']['errors'] ?? []) !== []) {
                $level = $level === 'success' ? 'warning' : $level;
            }
        } elseif ($verifyListingPush->verifyPushEnabled()) {
            $followUp = $verifyListingPush->afterVerify($marketplaceChannelOrder, $request->user());
            if (($followUp['listing']['pushed'] ?? 0) > 0) {
                $parts[] = 'Listing push: '.$followUp['listing']['pushed'].' lokasi.';
            }
        }

        return back()->with($level, implode(' ', $parts));
    }

    public function post(
        Request $request,
        MarketplaceChannelOrder $marketplaceChannelOrder,
        OmnichannelReturnOrderPoster $poster,
        OmnichannelPostReturnEligibility $eligibility,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        if (! $eligibility->masterEnabled()) {
            return back()->with('error', 'OMNICHANNEL_POST_RETURNS belum diaktifkan.');
        }

        $result = $poster->postOrder($marketplaceChannelOrder, false);

        if ($result['posted']) {
            return back()->with('success', 'RETURN diposting untuk '.$marketplaceChannelOrder->order_ref.'.');
        }

        if ($result['skipped']) {
            return back()->with('warning', $result['error'] ?? 'Return dilewati.');
        }

        if ($result['dry_run']) {
            return back()->with('warning', 'Dry-run — tidak ada transaksi dibuat.');
        }

        return back()->with('error', $result['error'] ?? 'Posting gagal.');
    }

    public function linkExisting(
        Request $request,
        MarketplaceChannelOrder $marketplaceChannelOrder,
        OmnichannelReturnQueueReconciler $reconciler,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        try {
            $transactionId = $reconciler->linkExistingReturn($marketplaceChannelOrder);
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Return ditandai sudah diposting (RETURN #'.$transactionId.') — tanpa transaksi baru.');
    }

    public function dismiss(
        Request $request,
        MarketplaceChannelOrder $marketplaceChannelOrder,
        OmnichannelReturnQueueReconciler $reconciler,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $reconciler->dismiss($marketplaceChannelOrder, $request->user(), $validated['note'] ?? null);
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Return '.$marketplaceChannelOrder->order_ref.' di-skip dari antrian.');
    }
}