<?php

namespace App\Services;

use App\Models\Crongetorder;
use App\Models\ItemInsightRanking;
use App\Models\ItemStockNotification;
use App\Models\Report;
use App\Models\Jubelio;
use App\Models\Omnichannel;
use App\Models\Jubelioorder;
use App\Services\Jubelio\JubelioOrderSyncStatus;
use App\Models\JubelioStockCheck;
use App\Models\Jubelioreturn;
use App\Models\Produksi;
use App\Models\ScheduledTask;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseArrangementRefreshJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DashboardService
{
    public const CACHE_VERSION = 'v2';

    public const CACHE_TTL_QUEUE = 30;

    public const CACHE_TTL_FAST = 60;

    public const CACHE_TTL_DEFAULT = 120;

    public const CACHE_TTL_ACTIVITY = 300;

    public const CACHE_TTL_CRON = 300;

    public const CACHE_TTL_BOOK_CLOSING = 600;

    public const QUEUE_WARN_THRESHOLD = 1;

    public const QUEUE_CRITICAL_THRESHOLD = 50;

    public const ACTIVITY_CHART_DAYS = 7;

    public function __construct(
        protected JubelioService $jubelioService,
        protected BookClosingService $bookClosingService,
        protected StaffChecklistService $staffChecklistService,
        protected ItemInsightQueryService $itemInsightQuery,
    ) {}

    /**
     * Build dashboard data for a user. Permission flags are evaluated per request;
     * panel payloads are loaded from sitewide cache keys (no user id in the key).
     *
     * @return array<string, mixed>
     */
    public function forUser(User $user): array
    {
        $canJubelio = Gate::forUser($user)->allows(Jubelio::getPermissions()['view']);
        $omniPerms = Omnichannel::getPermissions();
        $canOmnichannelOps = Gate::forUser($user)->allows($omniPerms['orders'])
            || Gate::forUser($user)->allows($omniPerms['view']);
        $canMarketplaceOps = $canJubelio || $canOmnichannelOps;
        $canStockCheck = Gate::forUser($user)->allows(Jubelio::getPermissions()['stock-check']);
        $canStockAlerts = Gate::forUser($user)->allows(ItemStockNotification::getPermissions()['view']);
        $canCron = Gate::forUser($user)->allows(ScheduledTask::getPermissions()['view']);
        $canBookClosing = Gate::forUser($user)->allows('transactions-list');
        $canWarehouseArrangement = Gate::forUser($user)->allows('report-warehouse-arrangement');
        $canActivity = Gate::forUser($user)->allows('transactions-list');
        $canRestock = Gate::forUser($user)->allows(Report::getPermissions()['view-item-insights']);
        $canProduksiList = Gate::forUser($user)->allows(Produksi::getPermissions()['view']);

        $data = [
            'can' => [
                'jubelio' => $canMarketplaceOps,
                'jubelio_stock_check' => $canStockCheck,
                'stock_alerts' => $canStockAlerts,
                'queue' => $canCron || $canMarketplaceOps,
                'cron_manager' => $canCron,
                'book_closing' => $canBookClosing,
                'warehouse_arrangement' => $canWarehouseArrangement,
                'activity' => $canActivity,
                'restock' => $canRestock,
                'produksi_list' => $canProduksiList,
            ],
            'has_ops_panel' => $canMarketplaceOps
                || $canStockCheck
                || $canStockAlerts
                || $canCron
                || $canBookClosing
                || $canWarehouseArrangement,
            'has_daily_panel' => $canActivity
                || $canRestock
                || $canProduksiList,
        ];

        if ($canMarketplaceOps) {
            $data['jubelio'] = $this->rememberSitewidePanel('jubelio', self::CACHE_TTL_DEFAULT, fn () => $this->jubelioPanel());
        }

        if ($canStockCheck) {
            $data['jubelio_stock_check'] = $this->rememberSitewidePanel('jubelio-stock-check', self::CACHE_TTL_DEFAULT, fn () => $this->jubelioStockCheckPanel());
        }

        if ($canStockAlerts) {
            $data['stock_alerts'] = $this->rememberSitewidePanel('stock-alerts', self::CACHE_TTL_FAST, fn () => [
                'unread_count' => ItemStockNotification::query()->unread()->count(),
            ]);
            $data['stock_alerts']['recent'] = $this->stockAlertsRecent();
        }

        if ($canCron || $canMarketplaceOps) {
            $data['queue'] = $this->rememberSitewidePanel('queue', self::CACHE_TTL_QUEUE, fn () => $this->queuePanel());
        }

        if ($canCron) {
            $data['cron'] = $this->rememberSitewidePanel('cron', self::CACHE_TTL_CRON, fn () => $this->cronPanel());
        }

        if ($canBookClosing) {
            $data['book_closing'] = $this->rememberSitewidePanel(
                'book-closing.'.now()->toDateString(),
                self::CACHE_TTL_BOOK_CLOSING,
                fn () => $this->bookClosingPanel(),
            );
        }

        if ($canWarehouseArrangement) {
            $data['warehouse_arrangement'] = $this->rememberSitewidePanel('warehouse-arrangement', self::CACHE_TTL_FAST, fn () => $this->warehouseArrangementPanel());
        }

        if ($canActivity) {
            $data['activity'] = $this->rememberSitewidePanel(
                'activity.'.now()->toDateString(),
                self::CACHE_TTL_ACTIVITY,
                fn () => $this->activityPanel(),
            );
        }

        if ($canRestock) {
            $data['restock'] = $this->rememberSitewidePanel('item-insight-restock-alerts', self::CACHE_TTL_DEFAULT, fn () => $this->restockPanel());
        }

        if ($canProduksiList) {
            $data['produksi'] = $this->rememberSitewidePanel(
                'produksi.'.now()->toDateString(),
                self::CACHE_TTL_DEFAULT,
                fn () => $this->produksiPanel(),
            );
        }

        $data['role_checklist'] = $this->staffChecklistService->forUser($user);

        return $data;
    }

    /** Sitewide cache key shared by all users (never includes a user id). */
    public static function panelCacheKey(string $panel): string
    {
        return 'dashboard.'.self::CACHE_VERSION.'.'.$panel;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    protected function rememberSitewidePanel(string $panel, int $ttlSeconds, callable $callback): mixed
    {
        return Cache::remember(
            self::panelCacheKey($panel),
            now()->addSeconds($ttlSeconds),
            $callback,
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function jubelioPanel(): array
    {
        $connection = $this->jubelioService->getConnectionStatus();

        $attentionErrorTypes = implode(',', JubelioOrderSyncStatus::ATTENTION_ERROR_TYPES);

        $stats = Jubelioorder::query()
            ->selectRaw("COUNT(CASE WHEN status = 0 THEN 1 END) as pending, COUNT(CASE WHEN status = 1 AND error_type IN ({$attentionErrorTypes}) THEN 1 END) as error")
            ->first();

        $runningImport = Crongetorder::query()
            ->where('status', 0)
            ->latest('id')
            ->first();

        return [
            'connection' => $connection,
            'connection_state' => $this->resolveJubelioConnectionState($connection),
            'order_stats' => [
                'pending' => (int) ($stats->pending ?? 0),
                'error' => (int) ($stats->error ?? 0),
            ],
            'pending_cancellations' => (int) Jubelioreturn::query()->where('status', 0)->count(),
            'running_import' => $runningImport !== null ? [
                'progress_percent' => $runningImport->progressPercent(),
            ] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function jubelioStockCheckPanel(): array
    {
        $activeJob = JubelioStockCheck::query()
            ->whereIn('status', ['created', 'processing'])
            ->latest('id')
            ->first();

        $latestCompleted = JubelioStockCheck::query()
            ->where('status', 'completed')
            ->withCount('discrepancies')
            ->latest('id')
            ->first();

        return [
            'active_job' => $activeJob !== null ? ['id' => (int) $activeJob->id] : null,
            'latest_completed' => $latestCompleted !== null ? ['id' => (int) $latestCompleted->id] : null,
            'latest_discrepancies' => (int) ($latestCompleted?->discrepancies_count ?? 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $connection
     */
    protected function resolveJubelioConnectionState(array $connection): string
    {
        if (! ($connection['jubelio_active'] ?? false)) {
            return 'inactive';
        }

        if (! ($connection['configured'] ?? false)) {
            return 'unconfigured';
        }

        if (! ($connection['has_token'] ?? false)) {
            return 'no_token';
        }

        if ($connection['is_expired'] ?? true) {
            return 'expired';
        }

        if (($connection['last_api_check_ok'] ?? null) === false) {
            return 'api_failed';
        }

        return 'ok';
    }

    /**
     * Recent alerts are loaded outside sitewide cache (Eloquent rows are not cache-safe under L13).
     *
     * @return \Illuminate\Support\Collection<int, ItemStockNotification>
     */
    protected function stockAlertsRecent(): Collection
    {
        return ItemStockNotification::query()
            ->unread()
            ->with([
                'item:id,code,name,type',
                'soldOutWarehouse:id,name,type',
                'sourceWarehouse:id,name,type',
            ])
            ->orderByDesc('created_at')
            ->limit(5)
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    protected function queuePanel(): array
    {
        $pendingJobs = (int) DB::table('jobs')->count();
        $processQueueTask = ScheduledTask::query()
            ->where('command', 'app:process-queue')
            ->first();

        $level = match (true) {
            $pendingJobs >= self::QUEUE_CRITICAL_THRESHOLD => 'critical',
            $pendingJobs >= self::QUEUE_WARN_THRESHOLD => 'warning',
            default => 'ok',
        };

        if ($processQueueTask !== null && ! $processQueueTask->active) {
            $level = 'critical';
        }

        return [
            'pending_jobs' => $pendingJobs,
            'level' => $level,
            'process_queue_active' => $processQueueTask?->active,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function cronPanel(): array
    {
        return [
            'disabled_count' => (int) ScheduledTask::query()->where('active', false)->count(),
            'total_tasks' => (int) ScheduledTask::query()->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function bookClosingPanel(): array
    {
        return $this->bookClosingService->getClosingReminder();
    }

    /**
     * @return array<string, mixed>
     */
    protected function warehouseArrangementPanel(): array
    {
        $activeJobs = WarehouseArrangementRefreshJob::query()
            ->whereIn('status', [
                WarehouseArrangementRefreshJob::STATUS_CREATED,
                WarehouseArrangementRefreshJob::STATUS_PROCESSING,
            ])
            ->with('destinationWarehouse:id,name')
            ->latest('id')
            ->limit(3)
            ->get();

        return [
            'active_jobs' => $activeJobs->map(fn (WarehouseArrangementRefreshJob $job) => [
                'destination_warehouse_id' => (int) $job->destination_warehouse_id,
                'destination_name' => $job->destinationWarehouse?->name,
                'phase' => (string) $job->phase,
                'initiated_by_label' => $job->initiatedByLabel(),
                'progress_percent' => $job->progressPercent(),
            ])->all(),
            'active_count' => $activeJobs->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function activityPanel(): array
    {
        $today = now()->toDateString();
        $chartStart = now()->subDays(self::ACTIVITY_CHART_DAYS - 1)->startOfDay()->toDateString();

        $aggregates = Transaction::query()
            ->where('status', Transaction::STATUS_COMPLETED)
            ->whereBetween('date', [$chartStart, $today])
            ->whereIn('type', [
                Transaction::TYPE_BUY,
                Transaction::TYPE_SELL,
                Transaction::TYPE_CASH_IN,
                Transaction::TYPE_CASH_OUT,
            ])
            ->selectRaw('date, type, COUNT(*) as row_count, SUM(ABS(COALESCE(total, 0))) as amount_total')
            ->groupBy('date', 'type')
            ->get();

        $byDate = $aggregates->groupBy(fn ($row) => Carbon::parse($row->date)->toDateString());

        $todayRows = $byDate->get($today, collect());
        $todayStats = $this->aggregateActivityStats($todayRows);

        $chartDays = collect(range(0, self::ACTIVITY_CHART_DAYS - 1))
            ->map(function (int $offset) use ($chartStart) {
                $date = Carbon::parse($chartStart)->addDays($offset);
                $dateString = $date->toDateString();

                return [
                    'date' => $dateString,
                    'label' => $date->translatedFormat('D d'),
                    'stats' => ['sell_count' => 0, 'buy_count' => 0, 'sell_total' => 0.0, 'buy_total' => 0.0],
                ];
            })
            ->keyBy('date');

        foreach ($byDate as $dateString => $rows) {
            if (! $chartDays->has($dateString)) {
                continue;
            }

            $day = $chartDays->get($dateString);
            $day['stats'] = $this->aggregateActivityStats($rows);
            $chartDays->put($dateString, $day);
        }

        $maxSellTotal = max(1.0, (float) $chartDays->max('stats.sell_total'));

        return [
            'today' => $todayStats,
            'chart' => $chartDays
                ->values()
                ->map(function (array $day) use ($maxSellTotal) {
                    $day['sell_count'] = $day['stats']['sell_count'];
                    $day['buy_count'] = $day['stats']['buy_count'];
                    $day['sell_total'] = $day['stats']['sell_total'];
                    $day['buy_total'] = $day['stats']['buy_total'];
                    $day['bar_percent'] = (int) round(($day['sell_total'] / $maxSellTotal) * 100);
                    unset($day['stats']);

                    return $day;
                })
                ->all(),
        ];
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return array{sell_count: int, buy_count: int, cash_in_total: float, cash_out_total: float, sell_total: float, buy_total: float}
     */
    protected function aggregateActivityStats(Collection $rows): array
    {
        $stats = [
            'sell_count' => 0,
            'buy_count' => 0,
            'cash_in_total' => 0.0,
            'cash_out_total' => 0.0,
            'sell_total' => 0.0,
            'buy_total' => 0.0,
        ];

        foreach ($rows as $row) {
            $type = (int) $row->type;
            $count = (int) $row->row_count;
            $amount = (float) $row->amount_total;

            match ($type) {
                Transaction::TYPE_SELL => [
                    $stats['sell_count'] += $count,
                    $stats['sell_total'] += $amount,
                ],
                Transaction::TYPE_BUY => [
                    $stats['buy_count'] += $count,
                    $stats['buy_total'] += $amount,
                ],
                Transaction::TYPE_CASH_IN => $stats['cash_in_total'] += $amount,
                Transaction::TYPE_CASH_OUT => $stats['cash_out_total'] += $amount,
                default => null,
            };
        }

        return $stats;
    }

    /**
     * @return array<string, mixed>
     */
    protected function restockPanel(): array
    {
        $latest = $this->itemInsightQuery->latestCalculatedMonthlyPeriod();
        if ($latest === null) {
            return [
                'alert_count' => 0,
                'recent' => collect(),
                'period_key' => null,
                'calculated' => false,
            ];
        }

        $alerts = ItemInsightRanking::query()
            ->where('year', $latest->year)
            ->where('month', $latest->month)
            ->where('category', ItemInsightRanking::CATEGORY_RESTOCK_ALERT)
            ->orderBy('rank')
            ->get();

        return [
            'alert_count' => $alerts->count(),
            'recent' => $alerts->take(5)->values(),
            'period_key' => $latest->periodLabel(),
            'calculated' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function produksiPanel(): array
    {
        $recentFrom = now()->subDays(self::ACTIVITY_CHART_DAYS - 1)->startOfDay()->toDateString();

        return [
            'recent_days' => self::ACTIVITY_CHART_DAYS,
            'recent_produksi_count' => (int) Produksi::query()
                ->where('status', Produksi::STATUS_PRODUKSI)
                ->whereDate('potong_date', '>=', $recentFrom)
                ->count(),
        ];
    }
}
