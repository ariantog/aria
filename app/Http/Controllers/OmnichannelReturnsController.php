<?php

namespace App\Http\Controllers;

use App\Models\MarketplaceChannelOrder;
use App\Models\Omnichannel;
use App\Services\Marketplace\OmnichannelMarketplaceReturnWorkflow;
use App\Services\Marketplace\OmnichannelPostReturnEligibility;
use App\Services\Marketplace\OmnichannelReturnOrderPoster;
use App\Services\Marketplace\OmnichannelReturnManualAllChannelsListingPush;
use App\Services\Marketplace\OmnichannelReturnManualJubelioStockPush;
use App\Services\Marketplace\OmnichannelReturnManualMarketplaceListingPush;
use App\Services\Marketplace\OmnichannelReturnManualShopeeListingPush;
use App\Services\Marketplace\OmnichannelReturnVerifyBundleFollowUp;
use App\Services\Marketplace\OmnichannelReturnVerifyListingPush;
use App\Services\Marketplace\OmnichannelReturnVerifyPostFollowUp;
use App\Services\Marketplace\OmnichannelReturnQueueReconciler;
use App\Services\Marketplace\OmnichannelReturnLineExclusions;
use App\Services\Marketplace\OmnichannelPostSellLineResolver;
use App\Services\Marketplace\OmnichannelPostSellItemMatcher;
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
        $manualMarketplacePush = app(OmnichannelReturnManualMarketplaceListingPush::class);
        $manualJubelioPush = app(OmnichannelReturnManualJubelioStockPush::class);
        $auditSummary = app(\App\Services\Marketplace\MarketplaceListingPushAuditSummary::class);
        $jubelioAuditSummary = app(\App\Services\Marketplace\OmnichannelReturnJubelioStockPushAuditSummary::class);
        $canPushShopeeListingByOrderId = [];
        $canPushAllChannelsListingByOrderId = [];
        $canPushMarketplaceListingByOrderId = [];
        $canPushJubelioStockByOrderId = [];
        $shopeeListingStatusByOrderId = [];
        $marketplaceListingStatusByOrderId = [];
        $jubelioStockStatusByOrderId = [];
        $returnLinesByOrderId = [];
        $lineExclusionsReady = false;

        $statsSkipped = $filters['invoice'] !== '';

        if ($tableReady) {
            $stats = $statsSkipped
                ? $workflow->placeholderStatsCounts()
                : $workflow->statsCounts();
            $rows = $workflow->listQuery($filters)
                ->paginate($filters['per_page'])
                ->withQueryString();

            if ($workflow->verifyColumnsReady()) {
                $rows->load('returnVerifiedBy:id,username');
            }
            if ($workflow->dismissColumnsReady()) {
                $rows->load('returnDismissedBy:id,username');
            }

            $lineExclusions = app(OmnichannelReturnLineExclusions::class);
            $lineResolver = app(OmnichannelPostSellLineResolver::class);
            $itemMatcher = app(OmnichannelPostSellItemMatcher::class);
            $lineExclusionsReady = $lineExclusions->columnReady();

            foreach ($rows as $row) {
                $rejectByOrderId[$row->id] = $eligibility->rejectReason($row);
                $txnId = $reconciler->detectExistingReturnTransactionId($row);
                if ($txnId !== null) {
                    $existingReturnByOrderId[$row->id] = $txnId;
                }
                $canPushShopeeListingByOrderId[$row->id] = $manualShopeePush->canPush($row);
                $canPushAllChannelsListingByOrderId[$row->id] = $manualAllChannelsPush->canPush($row);
                $canPushMarketplaceListingByOrderId[$row->id] = $manualMarketplacePush->canPush($row);
                $canPushJubelioStockByOrderId[$row->id] = $manualJubelioPush->canPush($row);
                if ((int) ($row->posted_return_transaction_id ?? 0) > 0) {
                    $jubelioStockStatusByOrderId[$row->id] = $jubelioAuditSummary->summarizeForOrder($row);
                }
                if ($canPushMarketplaceListingByOrderId[$row->id]) {
                    $marketplaceListingStatusByOrderId[$row->id] = $auditSummary->summarizeTriggerBatch(
                        (string) $row->order_ref,
                        \App\Services\Marketplace\MarketplaceListingStockPusher::TRIGGER_RETURN_MANUAL_MARKETPLACE,
                    );
                }
                if ($canPushShopeeListingByOrderId[$row->id]) {
                    $shopeeListingStatusByOrderId[$row->id] = $auditSummary->summarizeChannelBatch(
                        (string) $row->order_ref,
                        \App\Services\Marketplace\MarketplaceListingStockPusher::TRIGGER_RETURN_MANUAL_SHOPEE,
                        'shopee',
                    );
                }

                if ($lineExclusionsReady && $workflow->workflowStatus($row) === OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION) {
                    $returnLinesByOrderId[$row->id] = $lineExclusions->previewLines($row, $lineResolver, $itemMatcher);
                }
            }
        }

        return view('omnichannel.returns', [
            'filters' => $filters,
            'rows' => $rows,
            'stats' => $stats,
            'statsSkipped' => $statsSkipped ?? false,
            'tableReady' => $tableReady,
            'verifyReady' => $workflow->verifyColumnsReady(),
            'dismissReady' => $workflow->dismissColumnsReady(),
            'rejectByOrderId' => $rejectByOrderId,
            'existingReturnByOrderId' => $existingReturnByOrderId,
            'workflow' => $workflow,
            'eligibility' => $eligibility,
            'canPushShopeeListingByOrderId' => $canPushShopeeListingByOrderId,
            'canPushAllChannelsListingByOrderId' => $canPushAllChannelsListingByOrderId,
            'canPushMarketplaceListingByOrderId' => $canPushMarketplaceListingByOrderId,
            'canPushJubelioStockByOrderId' => $canPushJubelioStockByOrderId,
            'shopeeListingStatusByOrderId' => $shopeeListingStatusByOrderId,
            'marketplaceListingStatusByOrderId' => $marketplaceListingStatusByOrderId,
            'jubelioStockStatusByOrderId' => $jubelioStockStatusByOrderId,
            'returnLinesByOrderId' => $returnLinesByOrderId,
            'lineExclusionsReady' => $lineExclusionsReady,
        ]);
    }

    public function updateLineExclusions(
        Request $request,
        MarketplaceChannelOrder $marketplaceChannelOrder,
        OmnichannelMarketplaceReturnWorkflow $workflow,
        OmnichannelReturnLineExclusions $lineExclusions,
        OmnichannelPostSellLineResolver $lineResolver,
        OmnichannelPostSellItemMatcher $itemMatcher,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        if ($workflow->workflowStatus($marketplaceChannelOrder) !== OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION) {
            return back()->with('error', 'Line exclusions can only be edited before Verify.');
        }

        if (! $lineExclusions->columnReady()) {
            return back()->with('error', 'Line exclusions are not available (run migrations).');
        }

        $validated = $request->validate([
            'excluded_keys' => ['nullable', 'array'],
            'excluded_keys.*' => ['string', 'max:191'],
        ]);

        $preview = $lineExclusions->previewLines($marketplaceChannelOrder, $lineResolver, $itemMatcher);
        $allowed = array_column($preview, 'key');
        $requested = array_values(array_unique(array_map(
            static fn ($key) => trim((string) $key),
            $validated['excluded_keys'] ?? [],
        )));

        $invalid = array_diff($requested, $allowed);
        if ($invalid !== []) {
            return back()->with('error', 'One or more line keys are invalid for this return.');
        }

        if ($allowed !== [] && count($requested) >= count($allowed)) {
            return back()->with('error', 'At least one line must remain included for Verify RETURN.');
        }

        try {
            $lineExclusions->saveExcludedKeys($marketplaceChannelOrder, $requested);
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        $count = count($requested);

        return back()->with('success', $count === 0
            ? 'All lines included for Verify RETURN.'
            : $count.' line(s) excluded from Verify (handle via Jubelio).');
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

    public function pushJubelioStock(
        Request $request,
        MarketplaceChannelOrder $marketplaceChannelOrder,
        OmnichannelReturnManualJubelioStockPush $manualPush,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        if (! $manualPush->canPush($marketplaceChannelOrder)) {
            return back()->with('error', 'Push Jubelio stock is not available for this return (posted RETURN and mapped Jubelio gudang required).');
        }

        $stats = $manualPush->push($marketplaceChannelOrder, (int) $request->user()?->id);
        $message = $manualPush->flashMessage($stats, (string) $marketplaceChannelOrder->order_ref);
        $level = $manualPush->flashLevel($stats);

        return back()->with($level, $message);
    }

    public function pushMarketplaceListing(
        Request $request,
        MarketplaceChannelOrder $marketplaceChannelOrder,
        OmnichannelReturnManualMarketplaceListingPush $manualPush,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        if (! $manualPush->canPush($marketplaceChannelOrder)) {
            return back()->with('error', 'Push marketplace listing is not available for this return (line SKUs and Shopee/TikTok warehouse mapping required).');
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