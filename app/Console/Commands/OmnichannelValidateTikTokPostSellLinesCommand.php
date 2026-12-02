<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelPostSellItemMatcher;
use App\Services\Marketplace\OmnichannelPostSellStatsScope;
use App\Services\Marketplace\TikTokOrderLineSummary;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class OmnichannelValidateTikTokPostSellLinesCommand extends Command
{
    protected $signature = 'omnichannel:validate-tiktok-post-sell-lines
                            {--order-ref= : Single marketplace_channel_orders.order_ref deep dive}
                            {--channel=tiktok : Channel (TikTok only)}
                            {--limit=50 : Sample size when order-ref omitted}';

    protected $description = 'Sample TikTok orders: compare explicit-qty vs unit-line parsing and item match readiness.';

    public function handle(
        TikTokShopOpenApiService $tikTokOpenApi,
        TikTokOrderLineSummary $tikTokLineSummary,
        OmnichannelPostSellItemMatcher $itemMatcher,
        OmnichannelPostSellStatsScope $statsScope,
    ): int {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            $this->error('marketplace_channel_orders missing.');

            return self::FAILURE;
        }

        $channel = strtolower(trim((string) $this->option('channel')));
        if ($channel !== MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $this->error('Hanya channel tiktok yang didukung.');

            return self::FAILURE;
        }

        $configUnitOn = $tikTokLineSummary->tiktokUnitLineQtyDefaultEnabled();
        $this->line(sprintf(
            'Config OMNICHANNEL_POST_SELL_TIKTOK_UNIT_LINE_QTY (runtime): %s',
            $configUnitOn ? 'true' : 'false',
        ));

        $orderRef = trim((string) $this->option('order-ref'));
        $limit = max(1, (int) $this->option('limit'));

        $query = MarketplaceChannelOrder::query()
            ->where('channel', $channel);

        if ($orderRef !== '') {
            $query->where('order_ref', $orderRef)->limit(1);
        } else {
            $query->where(function ($q): void {
                $hasKpi = Schema::hasColumn('marketplace_channel_orders', 'post_sell_kpi_eligible');
                $hasShipped = Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped');
                if ($hasKpi && $hasShipped) {
                    $q->where('post_sell_kpi_eligible', true)
                        ->orWhere('post_sell_shipped', true);
                } elseif ($hasShipped) {
                    $q->where('post_sell_shipped', true);
                } elseif ($hasKpi) {
                    $q->where('post_sell_kpi_eligible', true);
                }
            });
            $statsScope->constrainRollingWindow($query);
            $query->orderByDesc('last_event_at')->orderByDesc('id')->limit($limit);
        }

        $orders = $query->get();
        if ($orders->isEmpty()) {
            $this->warn('No orders in sample scope.');

            return self::SUCCESS;
        }

        $tableRows = [];
        $apiFailures = 0;
        $withLinesUnitOn = 0;
        $withLinesExplicitOnly = 0;
        $gainFromUnitMode = 0;

        foreach ($orders as $order) {
            /** @var MarketplaceChannelOrder $order */
            $shopRef = filled($order->shop_ref) ? (string) $order->shop_ref : null;
            $ariaWarehouseId = (int) ($order->aria_warehouse_id ?? 0);
            $ariaWarehouseId = $ariaWarehouseId > 0 ? $ariaWarehouseId : null;

            $detail = $tikTokOpenApi->getOrderDetail(
                (string) $order->order_ref,
                null,
                $shopRef,
                $ariaWarehouseId,
            );

            if ($detail === null) {
                $apiFailures++;
                $tableRows[] = [
                    (string) $order->order_ref,
                    'API null',
                    '—',
                    '—',
                    '—',
                    '—',
                    '—',
                    '—',
                    '—',
                ];

                continue;
            }

            $rawRows = $tikTokLineSummary->collectRawLineRowsFromDetailResponse($detail);
            $rawCount = count($rawRows);
            $explicitQtyRows = $tikTokLineSummary->countRawRowsWithExplicitPositiveQty($rawRows);

            $parsedOff = $tikTokLineSummary->fromOrderDetailResponse($detail, false);
            $parsedUnit = $tikTokLineSummary->fromOrderDetailResponse($detail, true);
            $parsedConfig = $tikTokLineSummary->fromOrderDetailResponse($detail);

            $offCount = count($parsedOff);
            $unitCount = count($parsedUnit);
            $configCount = count($parsedConfig);

            if ($unitCount > 0) {
                $withLinesUnitOn++;
            }

            if ($offCount > 0) {
                $withLinesExplicitOnly++;
            }

            if ($unitCount > 0 && $offCount === 0) {
                $gainFromUnitMode++;
            }

            $matchOff = $offCount > 0 ? $itemMatcher->match($channel, $parsedOff) : ['error' => 'no lines', 'items' => []];
            $matchUnit = $unitCount > 0 ? $itemMatcher->match($channel, $parsedUnit) : ['error' => 'no lines', 'items' => []];

            $previewSkus = [];
            foreach (array_slice($parsedUnit !== [] ? $parsedUnit : $parsedOff, 0, 4) as $line) {
                $previewSkus[] = ((string) ($line['sku'] ?? '')).'×'.((string) ($line['qty'] ?? ''));
            }
            $preview = $previewSkus !== [] ? implode(', ', $previewSkus) : '—';

            $tableRows[] = [
                (string) $order->order_ref,
                (string) $rawCount,
                (string) $explicitQtyRows,
                (string) $offCount,
                (string) $unitCount,
                (string) $configCount,
                $matchOff['error'] === null ? 'ok' : mb_substr((string) $matchOff['error'], 0, 40),
                $matchUnit['error'] === null ? 'ok' : mb_substr((string) $matchUnit['error'], 0, 40),
                $preview,
            ];
        }

        $this->table([
            'order_ref',
            'raw_lines',
            'explicit_qty_rows',
            'parsed (qty strict)',
            'parsed (unit sim)',
            'parsed (config)',
            'match strict',
            'match unit',
            'sku×qty preview',
        ], $tableRows);

        $sampleSize = $orders->count();
        $this->newLine();
        $this->info('Summary');
        $this->line("Sample orders: {$sampleSize}, getOrderDetail failures: {$apiFailures}");
        $this->line("Orders with parsed lines (explicit qty only / strict): {$withLinesExplicitOnly}");
        $this->line("Orders with parsed lines (unit-line simulated ON): {$withLinesUnitOn}");
        $this->line("Orders gaining lines only when unit-mode ON: {$gainFromUnitMode}");
        $this->line(sprintf(
            'Runtime config %s — orders postable at current config: %s',
            $configUnitOn ? 'ON' : 'OFF',
            (string) ($configUnitOn ? $withLinesUnitOn : $withLinesExplicitOnly),
        ));

        if ($gainFromUnitMode > 0 && ! $configUnitOn) {
            $this->warn(sprintf(
                '%d order(s) would gain post-sell lines if OMNICHANNEL_POST_SELL_TIKTOK_UNIT_LINE_QTY=true after manual review.',
                $gainFromUnitMode,
            ));
        }

        return self::SUCCESS;
    }
}