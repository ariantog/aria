<?php

namespace App\Services\Marketplace;

use Illuminate\Support\Carbon;

/**
 * Canonical filter sets refreshed on a schedule (default landing + 7-day Semua window, per channel).
 */
class OmnichannelOrdersDashboardSnapshotCatalog
{
    /**
     * @return list<array<string, mixed>>
     */
    public function scheduledWarmableFilterSets(): array
    {
        $channels = ['all', 'shopee', 'tiktok', 'tokopedia'];
        $sets = [];

        foreach ($channels as $channel) {
            $sets[] = $this->filterTemplate($channel, null, null);
        }

        $dateFrom = Carbon::now()->subDays(7)->startOfDay();
        $dateTo = Carbon::now()->endOfDay();
        foreach ($channels as $channel) {
            $sets[] = $this->filterTemplate($channel, $dateFrom, $dateTo);
        }

        return $sets;
    }

    /**
     * @return array<string, mixed>
     */
    private function filterTemplate(string $channel, ?Carbon $dateFrom, ?Carbon $dateTo): array
    {
        return [
            'channel' => $channel,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'warehouse_id' => null,
            'shop_ref' => null,
            'order_ref' => null,
        ];
    }
}