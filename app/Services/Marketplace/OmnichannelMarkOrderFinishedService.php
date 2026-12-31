<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * Ops: close return-ish marketplace rows without native RETURN posting (drops from active queue).
 */
class OmnichannelMarkOrderFinishedService
{
    public function __construct(
        private MarketplaceSellPostGuard $sellPostGuard,
        private OmnichannelPostSellOrderFlagsRefresher $postSellFlagsRefresher,
        private OmnichannelPostSellStatsScope $postSellStatsScope,
    ) {}

    public function columnsReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'ops_manually_finished_at')
            && Schema::hasColumn('marketplace_channel_orders', 'ops_manually_finished_by');
    }

    /**
     * @return list<string>
     */
    public function qualifyingStatuses(string $channel, ?string $commercePlatform = null): array
    {
        $channel = strtolower(trim($channel));
        $isTokopedia = strtoupper((string) $commercePlatform) === 'TOKOPEDIA';

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return $this->normalizeStatusList(
                (array) config('marketplace.ops_manual_finish.shopee_statuses', ['TO_RETURN']),
            );
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $key = $isTokopedia ? 'tokopedia_statuses' : 'tiktok_statuses';

            return $this->normalizeStatusList((array) config("marketplace.ops_manual_finish.{$key}", []));
        }

        return [];
    }

    public function qualifiesForMarkFinished(MarketplaceChannelOrder $order): bool
    {
        if (! $this->columnsReady()) {
            return false;
        }

        if (filled($order->ops_manually_finished_at ?? null)) {
            return false;
        }

        $channel = strtolower((string) $order->channel);
        if (! in_array($channel, [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true)) {
            return false;
        }

        if ($this->sellPostGuard->nativeAlreadyPosted($order)) {
            return false;
        }

        $status = $this->normalizeOrderStatus((string) ($order->order_status ?? ''));
        if ($status === '') {
            return false;
        }

        $allowed = $this->qualifyingStatuses($channel, $order->commerce_platform);

        return in_array($status, $allowed, true);
    }

    public function qualifiesForPostSellErrorFinish(MarketplaceChannelOrder $order): bool
    {
        if (! $this->columnsReady()) {
            return false;
        }

        if (filled($order->ops_manually_finished_at ?? null)) {
            return false;
        }

        $channel = strtolower((string) $order->channel);
        if (! in_array($channel, [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true)) {
            return false;
        }

        // Too old for the cron and the button: out of the post-sell scope below, but ops must be able to close it.
        if ((string) ($order->error_status ?? '') === MarketplaceChannelOrderWorkflowStatus::ERROR_TOO_OLD) {
            return true;
        }

        if (! $this->orderInPostSellShippedScope($order)) {
            return false;
        }

        $hasKpiError = Schema::hasColumn('marketplace_channel_orders', 'post_sell_kpi_error')
            && (bool) ($order->post_sell_kpi_error ?? false);
        $blockReason = Schema::hasColumn('marketplace_channel_orders', 'post_sell_block_reason')
            ? trim((string) ($order->post_sell_block_reason ?? ''))
            : '';
        if (OmnichannelPostSellEligibility::flexiSaleIsWaiting($blockReason)) {
            $blockReason = '';
        }

        return $hasKpiError || $blockReason !== '';
    }

    public function canMarkFinished(MarketplaceChannelOrder $order): bool
    {
        return $this->qualifiesForMarkFinished($order)
            || $this->qualifiesForPostSellErrorFinish($order);
    }

    public function markFinished(User $user, MarketplaceChannelOrder $order, ?string $note = null): void
    {
        if (! $this->canMarkFinished($order)) {
            throw new \InvalidArgumentException('Order tidak memenuhi syarat tandai selesai atau sudah ditutup.');
        }

        $order->ops_manually_finished_at = now();
        $order->ops_manually_finished_by = (int) $user->id;

        if (Schema::hasColumn('marketplace_channel_orders', 'ops_manually_finished_note')) {
            $trimmed = trim((string) $note);
            $order->ops_manually_finished_note = $trimmed !== '' ? mb_substr($trimmed, 0, 255) : null;
        }

        $order->save();

        $this->postSellFlagsRefresher->refreshOrder($order->fresh() ?? $order);
    }

    /**
     * @param  list<string>  $statuses
     * @return list<string>
     */
    private function normalizeStatusList(array $statuses): array
    {
        $out = [];
        foreach ($statuses as $status) {
            $normalized = $this->normalizeOrderStatus((string) $status);
            if ($normalized !== '') {
                $out[$normalized] = $normalized;
            }
        }

        return array_values($out);
    }

    private function normalizeOrderStatus(string $status): string
    {
        $upper = strtoupper(trim($status));
        if ($upper === '') {
            return '';
        }

        return str_replace(' ', '_', $upper);
    }

    private function orderInPostSellShippedScope(MarketplaceChannelOrder $order): bool
    {
        if (Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')) {
            return (bool) ($order->post_sell_shipped ?? false);
        }

        return $this->postSellStatsScope->orderInScope($order);
    }
}
