<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Physical-verify workflow for Shopee / TikTok / Tokopedia native returns (not Jubelio queue).
 */
class OmnichannelMarketplaceReturnWorkflow
{
    public const STATUS_PENDING_VERIFICATION = 'pending_verification';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_POSTED = 'posted';

    public const STATUS_DISMISSED = 'dismissed';

    public const STATUS_ALL = 'all';

    /** Stamped in return_verify_note when ops confirms COMPLETED TikTok physical return without webhook gate. */
    public const COMPLETED_TIKTOK_OPS_VERIFY_NOTE_PREFIX = '[completed_tiktok_ops_confirm]';

    /** @var list<string> */
    public const WORKFLOW_STATUSES = [
        self::STATUS_ALL,
        self::STATUS_PENDING_VERIFICATION,
        self::STATUS_VERIFIED,
        self::STATUS_POSTED,
        self::STATUS_DISMISSED,
    ];

    public function __construct(
        private OmnichannelPostReturnEligibility $eligibility,
        private MarketplaceChannelOrderOpsBucket $opsBucket,
        private TikTokPostShipReturnDetector $tikTokPostShipReturnDetector,
        private OmnichannelReturnsListFilters $returnsListFilters,
        private OmnichannelFlexiSellWarehouseResolver $flexiSellWarehouseResolver,
        private MarketplaceWebhookStatusPresenter $statusPresenter,
    ) {}

    public function requirePhysicalVerify(): bool
    {
        return (bool) config('marketplace.post_return.require_physical_verify', true);
    }

    public function verifyColumnsReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'return_verified_at');
    }

    public function isPhysicallyVerified(MarketplaceChannelOrder $order): bool
    {
        if (! $this->verifyColumnsReady()) {
            return ! $this->requirePhysicalVerify();
        }

        return $order->return_verified_at !== null;
    }

    public function dismissColumnsReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'return_dismissed_at');
    }

    public function isDismissed(MarketplaceChannelOrder $order): bool
    {
        if (! $this->dismissColumnsReady()) {
            return false;
        }

        return $order->return_dismissed_at !== null;
    }

    public function workflowStatus(MarketplaceChannelOrder $order): string
    {
        if (Schema::hasColumn('marketplace_channel_orders', 'posted_return_transaction_id')
            && (int) ($order->posted_return_transaction_id ?? 0) > 0) {
            return self::STATUS_POSTED;
        }

        if ($this->isDismissed($order)) {
            return self::STATUS_DISMISSED;
        }

        if ($this->isPhysicallyVerified($order)) {
            return self::STATUS_VERIFIED;
        }

        if ($this->hasReturnSignal($order)) {
            return self::STATUS_PENDING_VERIFICATION;
        }

        return self::STATUS_PENDING_VERIFICATION;
    }

    public function hasReturnSignal(MarketplaceChannelOrder $order): bool
    {
        if (! $this->eligibility->passesChannelAllowlist($order)) {
            return false;
        }

        return $this->eligibility->passesReturnGate($order);
    }

    public function tikTokPostShipReturnDetectorSignal(MarketplaceChannelOrder $order): bool
    {
        return $this->tikTokPostShipReturnDetector->orderHasPostShipReturnSignal($order);
    }

    /**
     * TikTok in-flight/COMPLETED header without webhook/API return hints — verify-only ops attestation.
     */
    public function requiresCompletedReturnVerifyConfirm(MarketplaceChannelOrder $order): bool
    {
        return $this->allowCompletedTikTokVerifyOverride($order);
    }

    public function passesReturnGateForVerify(MarketplaceChannelOrder $order, bool $confirmCompletedReturn = false): bool
    {
        if ($this->hasReturnSignal($order)) {
            return true;
        }

        return $confirmCompletedReturn && $this->allowCompletedTikTokVerifyOverride($order);
    }

    public static function orderHasCompletedTikTokOpsVerifyOverride(MarketplaceChannelOrder $order): bool
    {
        $note = trim((string) ($order->return_verify_note ?? ''));

        return $note !== ''
            && str_starts_with($note, self::COMPLETED_TIKTOK_OPS_VERIFY_NOTE_PREFIX);
    }

    private function allowCompletedTikTokVerifyOverride(MarketplaceChannelOrder $order): bool
    {
        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            return false;
        }

        if (! $this->tikTokPostShipReturnDetector->headerStatusAllowsStoredReturnSignal((string) $order->order_status)) {
            return false;
        }

        if (! $this->eligibility->passesChannelAllowlist($order)) {
            return false;
        }

        if ($this->eligibility->passesReturnGate($order)) {
            return false;
        }

        return true;
    }

    /**
     * @return bool True when this call newly stamped physical verify; false when already verified (no re-stamp).
     */
    public function verify(
        MarketplaceChannelOrder $order,
        User $user,
        ?string $note = null,
        bool $confirmCompletedReturn = false,
    ): bool {
        if (! $this->verifyColumnsReady()) {
            throw new \RuntimeException('Kolom verifikasi retur belum dimigrasi.');
        }

        if (! $this->passesReturnGateForVerify($order, $confirmCompletedReturn)) {
            throw new \RuntimeException('Order belum memenuhi sinyal return marketplace.');
        }

        if ((int) ($order->posted_return_transaction_id ?? 0) > 0) {
            throw new \RuntimeException('Return sudah diposting.');
        }

        if ($this->isDismissed($order)) {
            throw new \RuntimeException('Return sudah di-skip.');
        }

        if ($order->return_verified_at !== null) {
            if ($confirmCompletedReturn
                && $this->allowCompletedTikTokVerifyOverride($order)
                && ! self::orderHasCompletedTikTokOpsVerifyOverride($order)) {
                $order->forceFill([
                    'return_verify_note' => $this->buildReturnVerifyNote($order, $note, true),
                ])->save();
            }

            return false;
        }

        $verifyNote = $this->buildReturnVerifyNote($order, $note, $confirmCompletedReturn);

        $order->forceFill([
            'return_verified_at' => Carbon::now(),
            'return_verified_by' => (int) $user->id,
            'return_verify_note' => $verifyNote,
        ])->save();

        return true;
    }

    private function buildReturnVerifyNote(
        MarketplaceChannelOrder $order,
        ?string $note,
        bool $confirmCompletedReturn,
    ): ?string {
        $userNote = filled($note) ? mb_substr(trim($note), 0, 255) : '';

        if ($confirmCompletedReturn && $this->allowCompletedTikTokVerifyOverride($order)) {
            $prefix = self::COMPLETED_TIKTOK_OPS_VERIFY_NOTE_PREFIX;
            if ($userNote === '') {
                return $prefix;
            }

            $maxUser = max(0, 255 - strlen($prefix) - 1);

            return $prefix.' '.mb_substr($userNote, 0, $maxUser);
        }

        return $userNote !== '' ? $userNote : null;
    }

    /**
     * Return-eligible rows with list filters except workflow tab / invoice search (stats + kurir catalog).
     *
     * @param  array<string, mixed>  $filters
     */
    public function baseReturnRowsQuery(array $filters, ?User $viewer = null): Builder
    {
        $query = MarketplaceChannelOrder::query()
            ->whereIn('channel', [MarketplaceWebhookRecorder::CHANNEL_SHOPEE, MarketplaceWebhookRecorder::CHANNEL_TIKTOK]);

        $this->returnsListFilters->applyWarehouseShopAndKurir($query, $filters, $viewer);
        $this->applyNativeChannelScope($query, $filters['channel'] ?? 'all');
        $this->applyOnReturnsPageScope($query);
        $this->applyListDateFilters($query, $filters);
        $this->applyPlatformOrderStatusFilter($query, $filters);

        return $query;
    }

    /**
     * Orders that belong in "Menunggu verifikasi", found the slow way: a return signal on the order, its
     * webhook events, its shadow payload or its reservations, and not yet verified, skipped or posted.
     *
     * This is the definition. {@see OmnichannelReturnQueueStatus} runs it for one order when that order
     * changes and stores the answer in `return_queue_status`; the Returns page reads the stored value.
     * Do not call this for a page: on a year of orders it takes seconds.
     */
    public function pendingVerificationSignalQuery(): Builder
    {
        $query = MarketplaceChannelOrder::query();
        $this->applyReturnSignalScope($query, includeLinkedReturnTxn: false);
        $this->applyWorkflowStatusFilter($query, self::STATUS_PENDING_VERIFICATION);

        return $query;
    }

    public function queueStatusColumnReady(): bool
    {
        return Schema::hasTable(OmnichannelReturnQueueStatus::TABLE)
            && Schema::hasColumn(OmnichannelReturnQueueStatus::TABLE, OmnichannelReturnQueueStatus::COLUMN);
    }

    /**
     * Every order on the Returns page, whatever its tab.
     */
    private function applyOnReturnsPageScope(Builder $query): void
    {
        if ($this->queueStatusColumnReady()) {
            $query->whereNotNull(OmnichannelReturnQueueStatus::COLUMN);

            return;
        }

        // Column not migrated yet: the slow definition, as before.
        $this->applyReturnSignalScope($query, includeLinkedReturnTxn: false);
    }

    /**
     * The tabs picked in the list filters, read from the stored column.
     *
     * @param  list<string>  $statuses  empty = every tab
     */
    private function applyStoredQueueStatuses(Builder $query, array $statuses): void
    {
        if ($statuses === []) {
            $query->whereNotNull(OmnichannelReturnQueueStatus::COLUMN);
        } elseif (count($statuses) === 1) {
            $query->where(OmnichannelReturnQueueStatus::COLUMN, $statuses[0]);
        } else {
            $query->whereIn(OmnichannelReturnQueueStatus::COLUMN, $statuses);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function listQuery(array $filters, ?User $viewer = null): Builder
    {
        $query = MarketplaceChannelOrder::query()
            ->whereIn('channel', [MarketplaceWebhookRecorder::CHANNEL_SHOPEE, MarketplaceWebhookRecorder::CHANNEL_TIKTOK]);

        $this->returnsListFilters->applyWarehouseShopAndKurir($query, $filters, $viewer);

        $invoice = trim((string) ($filters['invoice'] ?? ''));
        $orderRef = trim((string) ($filters['order_ref'] ?? ''));

        $this->applyNativeChannelScope($query, $filters['channel'] ?? 'all');

        if ($invoice !== '') {
            $this->applyInvoiceFilter($query, $invoice);
        } elseif ($orderRef !== '') {
            $query->where('order_ref', 'like', '%'.$orderRef.'%');
        } elseif ($this->queueStatusColumnReady()) {
            $this->applyStoredQueueStatuses(
                $query,
                app(OmnichannelReturnWorkflowStatusFilter::class)->statusesForList($filters),
            );
        } else {
            // Column not migrated yet: the slow definition, as before.
            $this->applyReturnSignalScope($query, includeLinkedReturnTxn: false);
            app(OmnichannelReturnWorkflowStatusFilter::class)->applyToListQuery($query, $filters);
        }

        $this->applyListDateFilters($query, $filters);
        $this->applyPlatformOrderStatusFilter($query, $filters);

        return $query->orderByDesc('last_event_at')->orderByDesc('id');
    }

    /**
     * Distinct marketplace order_status values on return-eligible rows (datalist hints).
     *
     * @return list<string>
     */
    public function distinctPlatformOrderStatuses(string $channelFilter = 'all'): array
    {
        $base = MarketplaceChannelOrder::query()
            ->whereIn('channel', [MarketplaceWebhookRecorder::CHANNEL_SHOPEE, MarketplaceWebhookRecorder::CHANNEL_TIKTOK]);
        $this->applyNativeChannelScope($base, $channelFilter);
        $this->applyOnReturnsPageScope($base);

        return $base
            ->whereNotNull('order_status')
            ->where('order_status', '!=', '')
            ->select('order_status')
            ->groupBy('order_status')
            ->orderBy('order_status')
            ->limit(100)
            ->pluck('order_status')
            ->map(static fn ($status) => trim((string) $status))
            ->filter(static fn (string $status) => $status !== '')
            ->values()
            ->all();
    }

    /**
     * The tabs that show a number: the two where a return still waits for someone. The other tabs show
     * their number only while they are open (the list total).
     *
     * @var list<string>
     */
    public const COUNTED_STATUSES = [
        self::STATUS_PENDING_VERIFICATION,
        self::STATUS_VERIFIED,
    ];

    /**
     * Numbers for "Menunggu verifikasi" and "Terverifikasi" only (null for the other tabs), from one
     * grouped query over the stored column. They follow the list filters, not the open tab or a search.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, int|null>
     */
    public function statsCounts(array $filters = [], ?User $viewer = null): array
    {
        $counts = [];
        foreach ([self::STATUS_PENDING_VERIFICATION, self::STATUS_VERIFIED, self::STATUS_POSTED, self::STATUS_DISMISSED, self::STATUS_ALL] as $status) {
            $counts[$status] = null;
        }

        $base = $this->baseReturnRowsQuery($filters, $viewer);

        if ($this->queueStatusColumnReady()) {
            $column = OmnichannelReturnQueueStatus::COLUMN;
            $totals = $base
                ->whereIn($column, self::COUNTED_STATUSES)
                ->selectRaw($column.' AS status, COUNT(*) AS total')
                ->groupBy($column)
                ->toBase()
                ->pluck('total', 'status');
            foreach (self::COUNTED_STATUSES as $status) {
                $counts[$status] = (int) ($totals[$status] ?? 0);
            }

            return $counts;
        }

        // Column not migrated yet: the slow definition, as before.
        foreach (self::COUNTED_STATUSES as $status) {
            $scoped = clone $base;
            $this->applyWorkflowStatusFilter($scoped, $status);
            $counts[$status] = $scoped->count();
        }

        return $counts;
    }

    /**
     * @param  array{order_status?: string}  $filters
     */
    private function applyPlatformOrderStatusFilter(Builder $query, array $filters): void
    {
        $needle = trim((string) ($filters['order_status'] ?? ''));
        if ($needle === '') {
            return;
        }

        $upperNeedle = strtoupper($needle);
        $query->whereRaw('INSTR(UPPER(TRIM(order_status)), ?) > 0', [$upperNeedle]);
    }

    /**
     * @param  array{date_from?: string, date_to?: string}  $filters
     */
    private function applyListDateFilters(Builder $query, array $filters): void
    {
        if (trim((string) ($filters['invoice'] ?? '')) !== ''
            || trim((string) ($filters['order_ref'] ?? '')) !== '') {
            return;
        }

        $from = trim((string) ($filters['date_from'] ?? ''));
        if ($from !== '') {
            $query->where(function (Builder $inner) use ($from) {
                $inner->whereDate('marketplace_ordered_at', '>=', $from)
                    ->orWhereDate('last_event_at', '>=', $from);
            });
        }

        $to = trim((string) ($filters['date_to'] ?? ''));
        if ($to !== '') {
            $query->where(function (Builder $inner) use ($to) {
                $inner->whereDate('marketplace_ordered_at', '<=', $to)
                    ->orWhereDate('last_event_at', '<=', $to);
            });
        }
    }

    private function applyNativeChannelScope(Builder $query, string $channelFilter): void
    {
        $channelFilter = strtolower(trim($channelFilter));
        if ($channelFilter === '' || $channelFilter === 'all') {
            $allowed = $this->eligibility->allowedChannels();
            $query->where(function (Builder $inner) use ($allowed) {
                if (in_array('shopee', $allowed, true)) {
                    $inner->orWhere('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE);
                }
                if (in_array('tiktok', $allowed, true)) {
                    $inner->orWhere(function (Builder $tiktok) {
                        $tiktok->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                            ->where(function (Builder $plat) {
                                $plat->whereNull('commerce_platform')
                                    ->orWhere('commerce_platform', '')
                                    ->orWhereRaw('UPPER(commerce_platform) != ?', ['TOKOPEDIA']);
                            });
                    });
                }
                if (in_array('tokopedia', $allowed, true)) {
                    $inner->orWhere(function (Builder $tok) {
                        $tok->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                            ->whereRaw('UPPER(COALESCE(commerce_platform, "")) = ?', ['TOKOPEDIA']);
                    });
                }
            });

            return;
        }

        if ($channelFilter === 'shopee') {
            $query->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE);

            return;
        }

        if ($channelFilter === 'tiktok') {
            $query->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                ->where(function (Builder $inner) {
                    $inner->whereNull('commerce_platform')
                        ->orWhere('commerce_platform', '')
                        ->orWhereRaw('UPPER(commerce_platform) != ?', ['TOKOPEDIA']);
                });

            return;
        }

        if ($channelFilter === 'tokopedia') {
            $query->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                ->whereRaw('UPPER(COALESCE(commerce_platform, "")) = ?', ['TOKOPEDIA']);
        }
    }

    /**
     * Which orders belong on the Returns page. A buyer return in progress (Shopee TO_RETURN) always does. A
     * cancelled order only when something has to come back; an open cancel request (Shopee IN_CANCEL) is
     * answered in Request Batal, not here.
     */
    private function applyReturnSignalScope(Builder $query, bool $includeLinkedReturnTxn = true): void
    {
        [$returnStatuses, $cancelledStatuses] = $this->returnAndCancelledCandidateStatuses();

        $query->where(function (Builder $outer) use ($returnStatuses, $cancelledStatuses, $includeLinkedReturnTxn) {
            $outer->where(function (Builder $signal) use ($returnStatuses, $cancelledStatuses) {
                $signal->where(function (Builder $inner) use ($returnStatuses) {
                    if ($returnStatuses === []) {
                        $inner->whereRaw('0 = 1');
                    }
                    foreach ($returnStatuses as $status) {
                        $inner->orWhereRaw('UPPER(TRIM(order_status)) = ?', [$status]);
                    }
                });

                $signal->orWhere(function (Builder $cancelled) use ($cancelledStatuses) {
                    $cancelled->where(function (Builder $status) use ($cancelledStatuses) {
                        foreach ($cancelledStatuses as $cancelledStatus) {
                            $status->orWhereRaw('UPPER(TRIM(order_status)) = ?', [$cancelledStatus]);
                        }
                        $status->orWhere(function (Builder $bucket) {
                            $this->opsBucket->applyOpsBucketFilter($bucket, MarketplaceChannelOrderOpsBucket::BUCKET_CANCELLED);
                        });
                    });
                    $cancelled->where(function (Builder $needsReturn) {
                        $this->applyCancelledOrderNeedsReturnScope($needsReturn);
                    });
                });
            });

            app(OmnichannelReturnsPostShipListScope::class)->applyOrExists($outer);

            $outer->orWhere(function (Builder $workflow) use ($includeLinkedReturnTxn) {
                $this->applyWorkflowEnteredReturnScope($workflow, $includeLinkedReturnTxn);
            });
        });
    }

    /**
     * The configured return statuses, split: [buyer return in progress, terminal cancel]. Buyer cancel
     * requests (Shopee IN_CANCEL) are left out of both.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function returnAndCancelledCandidateStatuses(): array
    {
        $requestStatuses = array_map(
            'strtoupper',
            $this->opsBucket->statusesForBucket('shopee', MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL),
        );

        $return = [];
        $cancelled = [];
        foreach ($this->eligibility->candidateStatuses() as $status) {
            $status = strtoupper(trim((string) $status));
            if ($status === '' || in_array($status, $requestStatuses, true)) {
                continue;
            }

            $isCancelled = $this->statusPresenter->isTerminalCancelledStatus(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, $status)
                || $this->statusPresenter->isTerminalCancelledStatus(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, $status);
            if ($isCancelled) {
                $cancelled[] = $status;
            } else {
                $return[] = $status;
            }
        }

        return [array_values(array_unique($return)), array_values(array_unique($cancelled))];
    }

    /**
     * A cancelled order has something to bring back when its parcel left the gudang (same signals as
     * {@see MarketplaceOnOrderCancelRelease::parcelLeft()}: "Sudah diserahkan kurir", or the marketplace
     * reported it shipped), when a SELL exists (the pending tab then shows it until its RETURN exists),
     * when its units are still reserved, or when it is a FLEXI order whose units were moved at Minta AWB.
     * An order cancelled before it was paid, packed or picked up needs nothing: its units came back by
     * themselves ({@see MarketplaceCancelBeforePickup}).
     */
    private function applyCancelledOrderNeedsReturnScope(Builder $query): void
    {
        $table = 'marketplace_channel_orders';

        $query->whereRaw('0 = 1');

        if (Schema::hasColumn($table, 'ready_to_ship_cleared_at')) {
            $query->orWhereNotNull($table.'.ready_to_ship_cleared_at');
        }

        if (Schema::hasColumn($table, 'posted_transaction_id')) {
            $query->orWhere($table.'.posted_transaction_id', '>', 0);
        }

        // A SELL that exists without the link: posted by hand, or before the native posting.
        foreach (['native_marketplace_posted', 'has_sell_invoice'] as $sellFlag) {
            if (Schema::hasColumn($table, $sellFlag)) {
                $query->orWhere($table.'.'.$sellFlag, true);
            }
        }

        if (Schema::hasTable('marketplace_webhook_events')) {
            foreach ([MarketplaceWebhookRecorder::CHANNEL_SHOPEE, MarketplaceWebhookRecorder::CHANNEL_TIKTOK] as $channel) {
                $shipped = MarketplaceOrderShippedEvidence::shippedStatuses($channel);
                $query->orWhere(function (Builder $reported) use ($table, $channel, $shipped) {
                    $reported->where($table.'.channel', $channel)
                        ->whereExists(function ($sub) use ($table, $channel, $shipped) {
                            $sub->selectRaw('1')
                                ->from('marketplace_webhook_events')
                                ->whereColumn('marketplace_webhook_events.order_ref', $table.'.order_ref')
                                ->where('marketplace_webhook_events.channel', $channel)
                                ->whereIn('marketplace_webhook_events.order_status', $shipped);
                        });
                });
            }
        }

        if (Schema::hasTable('marketplace_on_order_reservations')) {
            $query->orWhereExists(function ($sub) use ($table) {
                $sub->selectRaw('1')
                    ->from('marketplace_on_order_reservations')
                    ->whereColumn('marketplace_on_order_reservations.channel', $table.'.channel')
                    ->whereColumn('marketplace_on_order_reservations.order_ref', $table.'.order_ref');
            });
        }

        $flexiShopRefs = $this->flexiSellWarehouseResolver->flexiShopRefs();
        if ($flexiShopRefs !== [] && Schema::hasColumn($table, 'awb_document_requested_at')) {
            // FLEXI: Minta AWB moved the units to the FLEXI gudang; they come back on Verify, or by themselves
            // when the parcel never left (a scan counts as left there). Listed either way, as before.
            $query->orWhere(function (Builder $flexi) use ($table, $flexiShopRefs) {
                $flexi->where($table.'.channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                    ->where(function (Builder $minta) use ($table) {
                        $minta->whereNotNull($table.'.awb_document_requested_at')
                            ->orWhereNotNull($table.'.awb_document_ready_at');
                    })
                    ->where(function (Builder $shop) use ($table, $flexiShopRefs) {
                        $shop->whereIn($table.'.shop_ref', $flexiShopRefs);
                        if (Schema::hasTable('marketplace_webhook_events')) {
                            // The row may carry the Indonesian shop: both shops can push the same order_sn.
                            $shop->orWhereExists(function ($sub) use ($table, $flexiShopRefs) {
                                $sub->selectRaw('1')
                                    ->from('marketplace_webhook_events')
                                    ->whereColumn('marketplace_webhook_events.order_ref', $table.'.order_ref')
                                    ->where('marketplace_webhook_events.channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                                    ->whereIn('marketplace_webhook_events.shop_ref', $flexiShopRefs);
                            });
                        }
                    });
            });
        }
    }

    private function applyWorkflowEnteredReturnScope(Builder $query, bool $includeLinkedReturnTxn = true): void
    {
        $query->where(function (Builder $inner) use ($includeLinkedReturnTxn) {
            $matched = false;

            if ($this->verifyColumnsReady()) {
                $inner->orWhereNotNull('return_verified_at');
                $matched = true;
            }

            if (Schema::hasColumn('marketplace_channel_orders', 'posted_return_transaction_id')) {
                $inner->orWhere('posted_return_transaction_id', '>', 0);
                $matched = true;
            }

            if ($this->dismissColumnsReady()) {
                $inner->orWhereNotNull('return_dismissed_at');
                $matched = true;
            }

            if ($includeLinkedReturnTxn) {
                $inner->orWhere(function (Builder $existingReturn) {
                    $this->applyExistingNativeReturnTransactionScope($existingReturn);
                });
                $matched = true;
            }

            if (! $matched) {
                $inner->whereRaw('0 = 1');
            }
        });
    }

    private function applyInvoiceFilter(Builder $query, string $invoice): void
    {
        $candidates = $this->buildInvoiceFilterCandidates($invoice);
        $returnTxnLinks = $this->linkedOrdersFromReturnTransactionLookup($candidates);

        $query->where(function (Builder $inner) use ($candidates, $invoice, $returnTxnLinks) {
            if ($candidates['order_refs'] !== []) {
                $inner->orWhereIn('order_ref', $candidates['order_refs']);
            }

            if (Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice')
                && $candidates['sell_invoices'] !== []) {
                $inner->orWhereIn('expected_sell_invoice', $candidates['sell_invoices']);
            }

            if (ctype_digit(trim($invoice))) {
                $inner->orWhere('id', (int) trim($invoice));
            }

            if ($returnTxnLinks['transaction_ids'] !== []
                && Schema::hasColumn('marketplace_channel_orders', 'posted_return_transaction_id')) {
                $inner->orWhereIn('posted_return_transaction_id', $returnTxnLinks['transaction_ids']);
            }

            if ($returnTxnLinks['order_refs'] !== []) {
                $inner->orWhereIn('order_ref', $returnTxnLinks['order_refs']);
            }

            if (Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice')
                && $returnTxnLinks['sell_invoices'] !== []) {
                $inner->orWhereIn('expected_sell_invoice', $returnTxnLinks['sell_invoices']);
            }
        });
    }

    /**
     * @return array{order_refs: list<string>, sell_invoices: list<string>, return_invoices: list<string>}
     */
    private function buildInvoiceFilterCandidates(string $invoice): array
    {
        $orderRefs = [];
        $sellInvoices = [];
        $returnInvoices = [];

        $needles = array_values(array_unique(array_filter([
            trim($invoice),
            $this->invoiceSearchNeedleWithoutReturnPrefix($invoice),
        ])));

        foreach ($needles as $needle) {
            $upper = strtoupper($needle);

            if (preg_match('/^(RT|SR)-(.+)$/i', $needle, $returnMatch)) {
                $suffix = trim((string) ($returnMatch[2] ?? ''));
                $returnInvoices[] = $upper;
                if ($suffix !== '') {
                    $sellInvoices[] = $suffix;
                    if (preg_match('/^(SP|TT|TP|LZ)-(.+)$/i', $suffix, $sellMatch)) {
                        $orderRefs[] = trim((string) ($sellMatch[2] ?? ''));
                        $sellInvoices[] = strtoupper((string) $sellMatch[1]).'-'.trim((string) ($sellMatch[2] ?? ''));
                    } else {
                        $orderRefs[] = $suffix;
                        $sellInvoices[] = 'SP-'.$suffix;
                    }
                }

                continue;
            }

            if (preg_match('/^(SP|TT|TP|LZ)-(.+)$/i', $needle, $sellMatch)) {
                $prefix = strtoupper((string) $sellMatch[1]);
                $orderRef = trim((string) ($sellMatch[2] ?? ''));
                $sell = $prefix.'-'.$orderRef;
                $sellInvoices[] = $sell;
                $returnInvoices[] = 'RT-'.$sell;
                $returnInvoices[] = 'SR-'.$sell;
                if ($orderRef !== '') {
                    $orderRefs[] = $orderRef;
                }

                continue;
            }

            if ($needle !== '') {
                $orderRefs[] = $needle;
                $sellInvoices[] = 'SP-'.$needle;
                $returnInvoices[] = 'RT-SP-'.$needle;
                $returnInvoices[] = 'SR-SP-'.$needle;
            }
        }

        return [
            'order_refs' => array_values(array_unique(array_filter($orderRefs, static fn (string $v) => $v !== ''))),
            'sell_invoices' => array_values(array_unique(array_filter($sellInvoices, static fn (string $v) => $v !== ''))),
            'return_invoices' => array_values(array_unique(array_filter($returnInvoices, static fn (string $v) => $v !== ''))),
        ];
    }

    /**
     * @param  array{order_refs: list<string>, sell_invoices: list<string>, return_invoices: list<string>}  $candidates
     * @return array{transaction_ids: list<int>, order_refs: list<string>, sell_invoices: list<string>}
     */
    private function linkedOrdersFromReturnTransactionLookup(array $candidates): array
    {
        $returnInvoices = $candidates['return_invoices'];
        foreach ($candidates['sell_invoices'] as $sellInvoice) {
            $returnInvoices[] = 'RT-'.$sellInvoice;
            $returnInvoices[] = 'SR-'.$sellInvoice;
        }
        $returnInvoices = array_values(array_unique(array_filter($returnInvoices)));

        $sellDescriptions = $candidates['sell_invoices'];

        if ($returnInvoices === [] && $sellDescriptions === []) {
            return ['transaction_ids' => [], 'order_refs' => [], 'sell_invoices' => []];
        }

        $rows = Transaction::query()
            ->where('type', Transaction::TYPE_RETURN)
            ->where(function ($match) use ($returnInvoices, $sellDescriptions) {
                $started = false;
                if ($returnInvoices !== []) {
                    $match->whereIn('invoice', $returnInvoices);
                    $started = true;
                }
                if ($sellDescriptions !== []) {
                    if ($started) {
                        $match->orWhereIn('description', $sellDescriptions);
                    } else {
                        $match->whereIn('description', $sellDescriptions);
                    }
                }
            })
            ->get(['id', 'invoice', 'description']);

        $transactionIds = [];
        $orderRefs = [];
        $sellInvoices = [];

        foreach ($rows as $row) {
            $transactionIds[] = (int) $row->id;

            $desc = trim((string) ($row->description ?? ''));
            if ($desc !== '') {
                $sellInvoices[] = $desc;
                if (preg_match('/^(SP|TT|TP|LZ)-(.+)$/i', $desc, $sellMatch)) {
                    $orderRefs[] = trim((string) ($sellMatch[2] ?? ''));
                } else {
                    $orderRefs[] = $desc;
                }
            }

            $inv = trim((string) ($row->invoice ?? ''));
            if ($inv !== '') {
                if (preg_match('/^(RT|SR)-(.+)$/i', $inv, $returnMatch)) {
                    $sell = trim((string) ($returnMatch[2] ?? ''));
                    if ($sell !== '') {
                        $sellInvoices[] = $sell;
                        if (preg_match('/^(SP|TT|TP|LZ)-(.+)$/i', $sell, $sellMatch)) {
                            $orderRefs[] = trim((string) ($sellMatch[2] ?? ''));
                        } else {
                            $orderRefs[] = $sell;
                        }
                    }
                }
            }
        }

        return [
            'transaction_ids' => array_values(array_unique($transactionIds)),
            'order_refs' => array_values(array_unique(array_filter($orderRefs, static fn (string $v) => $v !== ''))),
            'sell_invoices' => array_values(array_unique(array_filter($sellInvoices, static fn (string $v) => $v !== ''))),
        ];
    }

    private function invoiceSearchNeedleWithoutReturnPrefix(string $invoice): string
    {
        $trimmed = trim($invoice);
        if (preg_match('/^(?:RT|SR)-(.+)$/iu', $trimmed, $matches)) {
            return trim((string) ($matches[1] ?? ''));
        }

        return '';
    }

    /**
     * Channel order linked to a native RETURN transaction even when posted_return_transaction_id was not backfilled.
     */
    private function applyExistingNativeReturnTransactionScope(Builder $query): void
    {
        $query->whereExists(function ($sub) {
            $sub->selectRaw('1')
                ->from('transactions')
                ->where('transactions.type', Transaction::TYPE_RETURN)
                ->where(function ($match) {
                    if (Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice')) {
                        $match->where(function ($viaExpected) {
                            $viaExpected->whereNotNull('marketplace_channel_orders.expected_sell_invoice')
                                ->where('marketplace_channel_orders.expected_sell_invoice', '!=', '')
                                ->where(function ($expectedMatch) {
                                    $expectedMatch->whereColumn(
                                        'transactions.description',
                                        'marketplace_channel_orders.expected_sell_invoice',
                                    )->orWhereColumn(
                                        'transactions.invoice',
                                        'marketplace_channel_orders.expected_sell_invoice',
                                    )->orWhereRaw(
                                        'transactions.invoice = CONCAT(?, marketplace_channel_orders.expected_sell_invoice)',
                                        ['RT-'],
                                    )->orWhereRaw(
                                        'transactions.invoice = CONCAT(?, marketplace_channel_orders.expected_sell_invoice)',
                                        ['SR-'],
                                    );
                                });
                        });
                    }

                    $match->orWhere(function ($viaOrderRef) {
                        $viaOrderRef->whereColumn(
                            'transactions.description',
                            'marketplace_channel_orders.order_ref',
                        )->orWhereRaw(
                            'transactions.invoice = CONCAT(?, marketplace_channel_orders.order_ref)',
                            ['RT-'],
                        )->orWhereRaw(
                            'transactions.invoice = CONCAT(?, marketplace_channel_orders.order_ref)',
                            ['SR-'],
                        );
                    });
                });
        });
    }

    /**
     * @param  array{mode?: string, status?: string, tokens?: list<string>}  $resolution
     */
    public function applyListWorkflowStatusResolution(Builder $query, array $resolution): void
    {
        $mode = (string) ($resolution['mode'] ?? 'default');

        if ($mode === 'default') {
            $this->applyWorkflowStatusFilter($query, self::STATUS_PENDING_VERIFICATION);

            return;
        }

        if ($mode === 'legacy') {
            $this->applyWorkflowStatusFilter($query, (string) ($resolution['status'] ?? self::STATUS_PENDING_VERIFICATION));

            return;
        }

        $tokens = $resolution['tokens'] ?? [];
        if ($tokens === []) {
            return;
        }

        $query->where(function (Builder $outer) use ($tokens): void {
            $first = true;
            foreach ($tokens as $token) {
                $method = $first ? 'where' : 'orWhere';
                $first = false;
                $outer->{$method}(function (Builder $sub) use ($token): void {
                    $this->applyWorkflowStatusFilter($sub, (string) $token);
                });
            }
        });
    }

    public function applyWorkflowStatusFilter(Builder $query, string $status): void
    {
        $status = strtolower(trim($status));
        if ($status === '' || $status === self::STATUS_ALL) {
            return;
        }

        if ($status === self::STATUS_POSTED) {
            if (Schema::hasColumn('marketplace_channel_orders', 'posted_return_transaction_id')) {
                $query->where('posted_return_transaction_id', '>', 0);
            }

            return;
        }

        if ($status === self::STATUS_VERIFIED) {
            if ($this->verifyColumnsReady()) {
                $query->whereNotNull('return_verified_at');
            }
            if ($this->dismissColumnsReady()) {
                $query->whereNull('return_dismissed_at');
            }
            if (Schema::hasColumn('marketplace_channel_orders', 'posted_return_transaction_id')) {
                $query->where(function (Builder $inner) {
                    $inner->whereNull('posted_return_transaction_id')
                        ->orWhere('posted_return_transaction_id', '<=', 0);
                });
            }

            return;
        }

        if ($status === self::STATUS_PENDING_VERIFICATION) {
            if ($this->verifyColumnsReady()) {
                $query->whereNull('return_verified_at');
            }
            if ($this->dismissColumnsReady()) {
                $query->whereNull('return_dismissed_at');
            }
            if (Schema::hasColumn('marketplace_channel_orders', 'posted_return_transaction_id')) {
                $query->where(function (Builder $inner) {
                    $inner->whereNull('posted_return_transaction_id')
                        ->orWhere('posted_return_transaction_id', '<=', 0);
                });
            }

            return;
        }

        if ($status === self::STATUS_DISMISSED) {
            if ($this->dismissColumnsReady()) {
                $query->whereNotNull('return_dismissed_at');
            }
            if (Schema::hasColumn('marketplace_channel_orders', 'posted_return_transaction_id')) {
                $query->where(function (Builder $inner) {
                    $inner->whereNull('posted_return_transaction_id')
                        ->orWhere('posted_return_transaction_id', '<=', 0);
                });
            }
        }
    }
}
