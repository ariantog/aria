<?php

namespace App\Http\Controllers;

use App\Models\MarketplaceChannelOrder;
use App\Models\Omnichannel;
use App\Models\Transaction;
use App\Services\Marketplace\MarketplaceListingPushTargetResolver;
use App\Services\Marketplace\MarketplaceWebhookShopWarehouseResolver;
use App\Services\Marketplace\OmnichannelChannelOrderManualSellPrefillService;
use App\Services\Marketplace\OmnichannelMarketplaceReturnWorkflow;
use App\Services\Marketplace\OmnichannelPostReturnEligibility;
use App\Services\Marketplace\OmnichannelPostSellItemMatcher;
use App\Services\Marketplace\OmnichannelPostSellLineResolver;
use App\Services\Marketplace\OmnichannelReturnLineExclusions;
use App\Services\Marketplace\OmnichannelReturnManualAllChannelsListingPush;
use App\Services\Marketplace\OmnichannelReturnManualJubelioStockPush;
use App\Services\Marketplace\OmnichannelReturnManualMarketplaceListingPush;
use App\Services\Marketplace\OmnichannelReturnManualShopeeListingPush;
use App\Services\Marketplace\OmnichannelReturnPartialPrefillService;
use App\Services\Marketplace\OmnichannelReturnQueueReconciler;
use App\Services\Marketplace\OmnichannelReturnsListFilters;
use App\Services\Marketplace\OmnichannelReturnVerifyPartialVisibility;
use App\Services\Marketplace\OmnichannelReturnVerifyPostFollowUp;
use App\Services\Marketplace\OmnichannelReturnWorkflowStatusFilter;
use App\Services\Marketplace\OmnichannelUserWarehouseScope;
use App\Services\Marketplace\TikTokOrderReturnNotices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;

class OmnichannelReturnsController extends Controller
{
    public function index(
        Request $request,
        OmnichannelMarketplaceReturnWorkflow $workflow,
        OmnichannelPostReturnEligibility $eligibility,
    ): View {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $filters = app(OmnichannelReturnsListFilters::class)->parseFilters($request);
        $viewer = $request->user();
        $statsFilterPayload = $this->returnsStatsFilterPayload($filters);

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
        $sellTxnIdByOrderId = [];
        $canPartialReturnByOrderId = [];
        $showPartialReturnByOrderId = [];
        $partialRejectReasonByOrderId = [];
        $requiresCompletedReturnConfirmByOrderId = [];
        $passesReturnGateForVerifyByOrderId = [];
        $canDismissWithoutSellByOrderId = [];
        $lineExclusionsReady = false;
        $partialPrefill = app(OmnichannelReturnPartialPrefillService::class);
        $returnVisibility = app(OmnichannelReturnVerifyPartialVisibility::class);
        $manualSellPrefill = app(OmnichannelChannelOrderManualSellPrefillService::class);
        $canReturnTransaction = Transaction::userCanAccessType($request->user(), 'return');
        $manualSellOfferByOrderId = [];
        $marketplaceReturnByOrderId = [];
        $returnNotices = app(TikTokOrderReturnNotices::class);
        $sellExistsByOrderId = [];
        $returnSubmittedByOrderId = [];
        $showVerifyPartialByOrderId = [];
        $flexiMoveBackTxnIds = [];

        $statsSkipped = $filters['invoice'] !== ''
            || filled($filters['order_ref'] ?? null)
            || (bool) config('marketplace.post_return.index_skip_tab_stats', true);

        if ($tableReady) {
            $stats = $statsSkipped
                ? $workflow->placeholderStatsCounts()
                : $workflow->statsCounts($statsFilterPayload, $viewer);
            $rows = $workflow->listQuery($filters, $viewer)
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
            $listingTargets = app(MarketplaceListingPushTargetResolver::class);
            $targetsByWarehouseId = [];

            // One query for the page: the return TikTok reported for each order (shown in "Status platform").
            $returnNotices->primeForOrders($rows);
            $marketplaceReturnByOrderId = $returnNotices->displayForOrders($rows);

            $existingReturnByOrderId = $reconciler->detectExistingReturnTransactionIdsForOrders($rows);
            $verifyColumnsReady = $workflow->verifyColumnsReady();
            // FLEXI orders without a SELL are closed by a MOVE back to the original gudang, not by a RETURN.
            $flexiMoveBackTxnIds = Transaction::query()
                ->where('type', Transaction::TYPE_MOVE)
                ->whereIn('id', $rows->pluck('posted_return_transaction_id')->filter()->all())
                ->pluck('id')
                ->all();

            foreach ($rows as $row) {
                if (! in_array($workflow->workflowStatus($row), [
                    OmnichannelMarketplaceReturnWorkflow::STATUS_POSTED,
                    OmnichannelMarketplaceReturnWorkflow::STATUS_DISMISSED,
                ], true)) {
                    $rejectByOrderId[$row->id] = $eligibility->rejectReason($row);
                }
                $warehouseId = (int) ($row->aria_warehouse_id ?? 0);
                if ($warehouseId > 0 && ! array_key_exists($warehouseId, $targetsByWarehouseId)) {
                    $targetsByWarehouseId[$warehouseId] = $listingTargets->targetsForWarehouse($warehouseId);
                }
                $warehouseTargets = $targetsByWarehouseId[$warehouseId] ?? [];

                $canPushShopeeListingByOrderId[$row->id] = $manualShopeePush->canPush($row, $warehouseTargets);
                $canPushAllChannelsListingByOrderId[$row->id] = $manualAllChannelsPush->canPush($row, $warehouseTargets);
                $canPushMarketplaceListingByOrderId[$row->id] = $manualMarketplacePush->canPush($row, $warehouseTargets);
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

                if ($workflow->passesReturnGateForVerify($row, false)) {
                    $passesReturnGateForVerifyByOrderId[$row->id] = true;
                }

                if ($reconciler->canDismissWithoutSell($row)) {
                    $canDismissWithoutSellByOrderId[$row->id] = true;
                }

                if ($workflow->requiresCompletedReturnVerifyConfirm($row)) {
                    $requiresCompletedReturnConfirmByOrderId[$row->id] = true;
                }

                $postedSellTxnId = (int) ($row->posted_transaction_id ?? 0);
                if ($postedSellTxnId > 0) {
                    $sellTxnIdByOrderId[$row->id] = $postedSellTxnId;
                } else {
                    $linkedSellInvoice = $eligibility->resolveLinkedSellInvoice($row);
                    if ($linkedSellInvoice !== '') {
                        $resolvedSellId = Transaction::query()
                            ->where('type', Transaction::TYPE_SELL)
                            ->where('invoice', $linkedSellInvoice)
                            ->orderByDesc('id')
                            ->value('id');
                        if ($resolvedSellId !== null) {
                            $sellTxnIdByOrderId[$row->id] = (int) $resolvedSellId;
                        }
                    }
                }

                $resolvedSellId = (int) ($sellTxnIdByOrderId[$row->id] ?? 0);
                $detectedReturnId = $existingReturnByOrderId[$row->id] ?? null;
                $sellExists = $returnVisibility->sellExists($row, $resolvedSellId);
                $returnSubmitted = $returnVisibility->returnAlreadySubmitted($row, $detectedReturnId);
                $dismissed = $reconciler->isDismissed($row);

                $sellExistsByOrderId[$row->id] = $sellExists;
                $returnSubmittedByOrderId[$row->id] = $returnSubmitted;

                $showVerifyPartial = $returnVisibility->mayShowVerifyOrPartial(
                    $row,
                    $resolvedSellId,
                    $detectedReturnId,
                    $verifyColumnsReady,
                );
                $showVerifyPartialByOrderId[$row->id] = $showVerifyPartial;

                $showPartial = $partialPrefill->shouldShowPartialAction(
                    $row,
                    $verifyColumnsReady,
                    $canReturnTransaction,
                    $sellExists,
                    $returnSubmitted,
                    $dismissed,
                );
                $showPartialReturnByOrderId[$row->id] = $showPartial;
                $canPartialReturnByOrderId[$row->id] = $showPartial && $partialPrefill->canOffer($row);
                if ($showPartial && ! $canPartialReturnByOrderId[$row->id]) {
                    $partialRejectReasonByOrderId[$row->id] = $partialPrefill->rejectReason($row)
                        ?? 'Partial RETURN tidak tersedia untuk baris ini.';
                }

                if (! $sellExists && ! $dismissed && ! $returnSubmitted) {
                    $detailChannel = strtolower((string) $row->channel) === 'tiktok'
                        && strtoupper((string) ($row->commerce_platform ?? '')) === 'TOKOPEDIA'
                        ? 'tokopedia'
                        : strtolower((string) $row->channel);
                    $manualSellOfferByOrderId[$row->id] = $manualSellPrefill->offerState(
                        $row,
                        $viewer,
                        $detailChannel,
                        (string) $row->order_ref,
                    );
                }
            }
        }

        $statusOptions = $tableReady
            ? $workflow->distinctPlatformOrderStatuses($filters['channel'])
            : [];

        $shopResolver = app(MarketplaceWebhookShopWarehouseResolver::class);
        $warehouseScope = app(OmnichannelUserWarehouseScope::class);
        $returnsListFilters = app(OmnichannelReturnsListFilters::class);
        $channelForShops = $filters['channel'] === 'all' ? 'all' : $filters['channel'];
        $warehouseOptions = $warehouseScope->filterWarehouseOptionsForUser(
            $shopResolver->warehouseOptions(),
            $viewer,
        );
        $shopOptions = $shopResolver->distinctMappedShopRefsForChannel($channelForShops);
        if ($shopOptions->isEmpty()) {
            $shopOptions = $shopResolver->distinctShopRefsForChannel($channelForShops);
        }
        $showShopFilter = $shopOptions->count() > 1;
        $showShippingAgentFilter = $tableReady
            && Schema::hasColumn('marketplace_channel_orders', 'shipping_agent');
        $shippingAgentOptions = $showShippingAgentFilter
            ? $returnsListFilters->distinctShippingAgentOptions($statsFilterPayload, $viewer)
            : [];

        return view('omnichannel.returns', [
            'filters' => $filters,
            'warehouseOptions' => $warehouseOptions,
            'shopOptions' => $shopOptions,
            'showShopFilter' => $showShopFilter,
            'showShippingAgentFilter' => $showShippingAgentFilter,
            'shippingAgentOptions' => $shippingAgentOptions,
            'workflowStatusOptions' => OmnichannelReturnWorkflowStatusFilter::filterSelectOptions(),
            'statusOptions' => $statusOptions,
            'rows' => $rows,
            'stats' => $stats,
            'statsSkipped' => $statsSkipped ?? false,
            'deferTabStats' => $statsSkipped && $filters['invoice'] === '' && ! filled($filters['order_ref'] ?? null),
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
            'sellTxnIdByOrderId' => $sellTxnIdByOrderId,
            'lineExclusionsReady' => $lineExclusionsReady,
            'canPartialReturnByOrderId' => $canPartialReturnByOrderId,
            'showPartialReturnByOrderId' => $showPartialReturnByOrderId,
            'partialRejectReasonByOrderId' => $partialRejectReasonByOrderId,
            'manualSellOfferByOrderId' => $manualSellOfferByOrderId,
            'sellExistsByOrderId' => $sellExistsByOrderId,
            'returnSubmittedByOrderId' => $returnSubmittedByOrderId,
            'showVerifyPartialByOrderId' => $showVerifyPartialByOrderId,
            'flexiMoveBackTxnIds' => $flexiMoveBackTxnIds,
            'canReturnTransaction' => $canReturnTransaction,
            'requiresCompletedReturnConfirmByOrderId' => $requiresCompletedReturnConfirmByOrderId,
            'passesReturnGateForVerifyByOrderId' => $passesReturnGateForVerifyByOrderId,
            'canDismissWithoutSellByOrderId' => $canDismissWithoutSellByOrderId,
            'marketplaceReturnByOrderId' => $marketplaceReturnByOrderId,
        ]);
    }

    public function stats(
        Request $request,
        OmnichannelMarketplaceReturnWorkflow $workflow,
    ): JsonResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        if (! Schema::hasTable('marketplace_channel_orders')) {
            return response()->json($workflow->placeholderStatsCounts());
        }

        $filters = app(OmnichannelReturnsListFilters::class)->parseFilters($request);
        $viewer = $request->user();

        if ($filters['invoice'] !== '' || filled($filters['order_ref'] ?? null)) {
            return response()->json($workflow->placeholderStatsCounts());
        }

        return response()->json($workflow->statsCounts(
            $this->returnsStatsFilterPayload($filters),
            $request->user(),
        ));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function returnsStatsFilterPayload(array $filters): array
    {
        return [
            'channel' => $filters['channel'],
            'date_from' => $filters['date_from'],
            'date_to' => $filters['date_to'],
            'order_status' => $filters['order_status'],
            'shop_ref' => $filters['shop_ref'] ?? null,
            'warehouse_id' => (int) ($filters['warehouse_id'] ?? 0),
            'shipping_agent' => $filters['shipping_agent'] ?? null,
            'order_ref' => null,
            'invoice' => '',
        ];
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

    public function partialReturn(
        Request $request,
        MarketplaceChannelOrder $marketplaceChannelOrder,
        OmnichannelReturnPartialPrefillService $partialPrefill,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        if (! Transaction::userCanAccessType($request->user(), 'return')) {
            return back()->with('error', 'Anda tidak punya izin membuat transaksi RETURN.');
        }

        $verifyColumnsReady = app(OmnichannelMarketplaceReturnWorkflow::class)->verifyColumnsReady();
        $visibility = app(OmnichannelReturnVerifyPartialVisibility::class);
        $reconciler = app(OmnichannelReturnQueueReconciler::class);
        $detectedReturnId = $reconciler->detectExistingReturnTransactionId($marketplaceChannelOrder);
        $sellTxnId = (int) Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->where('invoice', app(OmnichannelPostReturnEligibility::class)->resolveLinkedSellInvoice($marketplaceChannelOrder))
            ->orderByDesc('id')
            ->value('id');
        $sellExists = $visibility->sellExists($marketplaceChannelOrder, $sellTxnId);
        $returnSubmitted = $visibility->returnAlreadySubmitted($marketplaceChannelOrder, $detectedReturnId);
        if (! $partialPrefill->shouldShowPartialAction(
            $marketplaceChannelOrder,
            $verifyColumnsReady,
            Transaction::userCanAccessType($request->user(), 'return'),
            $sellExists,
            $returnSubmitted,
            $reconciler->isDismissed($marketplaceChannelOrder),
        )) {
            return back()->with('error', 'Partial RETURN tidak tersedia untuk baris ini.');
        }

        $result = $partialPrefill->build($marketplaceChannelOrder);
        if (! ($result['success'] ?? false) || empty($result['prefill'])) {
            return back()->with('error', $result['message'] ?? 'Gagal membangun prefill RETURN.');
        }

        Session::put('transaction_omnichannel_return_prefill', $result['prefill']);

        return redirect()->route('transactions.create', ['type' => 'return']);
    }

    public function verify(
        Request $request,
        MarketplaceChannelOrder $marketplaceChannelOrder,
        OmnichannelMarketplaceReturnWorkflow $workflow,
        OmnichannelReturnVerifyPostFollowUp $verifyPostFollowUp,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
            'confirm_completed_return' => ['nullable', 'boolean'],
        ]);

        $newlyVerified = false;

        try {
            $newlyVerified = $workflow->verify(
                $marketplaceChannelOrder,
                $request->user(),
                $validated['note'] ?? null,
                $request->boolean('confirm_completed_return'),
            );
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        $orderRef = (string) $marketplaceChannelOrder->order_ref;
        $parts = $newlyVerified
            ? ['Return '.$orderRef.' diverifikasi.']
            : ['Return '.$orderRef.' sudah diverifikasi; menjalankan post RETURN.'];

        $postResult = $verifyPostFollowUp->afterVerify($marketplaceChannelOrder);
        $parts = $verifyPostFollowUp->appendFlashParts($postResult, $parts);
        $level = $verifyPostFollowUp->flashLevel($postResult, 'success');

        return back()->with($level, implode(' ', $parts));
    }

    public function post(
        Request $request,
        MarketplaceChannelOrder $marketplaceChannelOrder,
        OmnichannelMarketplaceReturnWorkflow $workflow,
        OmnichannelReturnVerifyPostFollowUp $verifyPostFollowUp,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        if ((int) ($marketplaceChannelOrder->posted_return_transaction_id ?? 0) > 0) {
            return back()->with('warning', 'RETURN sudah diposting untuk '.$marketplaceChannelOrder->order_ref.'.');
        }

        if (! $workflow->isPhysicallyVerified($marketplaceChannelOrder)) {
            return back()->with('error', 'Verifikasi fisik diperlukan sebelum post RETURN.');
        }

        $orderRef = (string) $marketplaceChannelOrder->order_ref;
        $postResult = $verifyPostFollowUp->afterVerify($marketplaceChannelOrder->fresh());
        $parts = ['Post RETURN '.$orderRef.':'];
        $parts = $verifyPostFollowUp->appendFlashParts($postResult, $parts);
        $level = $verifyPostFollowUp->flashLevel($postResult, 'success');

        return back()->with($level, implode(' ', $parts));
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

    public function undismiss(
        Request $request,
        MarketplaceChannelOrder $marketplaceChannelOrder,
        OmnichannelReturnQueueReconciler $reconciler,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        try {
            $reconciler->undismiss($marketplaceChannelOrder);
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Skip dibatalkan — return '.$marketplaceChannelOrder->order_ref.' kembali ke antrian.');
    }
}
