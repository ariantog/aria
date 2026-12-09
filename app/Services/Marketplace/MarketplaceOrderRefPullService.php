<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\TiktokShopSync;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Maintainer entry: pull one marketplace order by ref into unified webhook storage.
 */
class MarketplaceOrderRefPullService
{
    public function __construct(
        private ShopeeOrderPollService $shopeePull,
        private TikTokOrderPullService $tikTokPull,
        private OmnichannelPostReturnEligibility $returnEligibility,
    ) {}

    /**
     * @return array{
     *   ok: bool,
     *   outcome: string,
     *   channel: string,
     *   order_ref: string,
     *   order_status: string|null,
     *   shop_ref: string|null,
     *   commerce_platform: string|null,
     *   webhook_event: bool,
     *   shadow: bool,
     *   jubelio_placeholder: bool,
     *   inbox_event: bool,
     *   return_signal: bool,
     *   skipped_duplicate: bool,
     *   refreshed_from_api: bool,
     *   repaired: bool,
     *   unified_storage_active: bool,
     *   warning: string|null,
     *   error: string|null,
     * }
     */
    public function pull(string $channel, string $orderRef, ?string $shopRef = null): array
    {
        $channel = strtolower(trim($channel));
        $orderRef = trim($orderRef);
        $shopRef = $shopRef !== null ? trim($shopRef) : null;

        $base = [
            'ok' => false,
            'outcome' => 'error',
            'channel' => $channel,
            'order_ref' => $orderRef,
            'order_status' => null,
            'shop_ref' => $shopRef,
            'commerce_platform' => null,
            'webhook_event' => false,
            'shadow' => false,
            'jubelio_placeholder' => false,
            'inbox_event' => false,
            'return_signal' => false,
            'skipped_duplicate' => false,
            'refreshed_from_api' => false,
            'repaired' => false,
            'unified_storage_active' => (bool) config('marketplace.webhook.unified_storage', false),
            'warning' => null,
            'error' => null,
        ];

        if ($orderRef === '') {
            return array_merge($base, ['error' => 'Order ref wajib diisi.']);
        }

        if (! in_array($channel, [MarketplaceWebhookRecorder::CHANNEL_SHOPEE, MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'tokopedia'], true)) {
            return array_merge($base, ['error' => 'Channel tidak didukung — pilih Shopee atau TikTok/Tokopedia.']);
        }

        if ($channel === 'tokopedia') {
            $channel = MarketplaceWebhookRecorder::CHANNEL_TIKTOK;
            $base['channel'] = $channel;
        }

        if (! $base['unified_storage_active']) {
            $base['warning'] = 'MARKETPLACE_WEBHOOK_UNIFIED_STORAGE=false — baris tidak masuk marketplace_webhook_events / Current orders.';
        }

        try {
            if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
                $shopId = $this->resolveShopeeShopId($shopRef);
                if ($shopId <= 0) {
                    return array_merge($base, ['error' => 'Pilih shop Shopee (shop_id dari shopee_syncs).']);
                }

                $pull = $this->shopeePull->pullAndIngestOrder($shopId, $orderRef);
                if ($pull['error'] !== null) {
                    return array_merge($base, [
                        'shop_ref' => (string) $shopId,
                        'error' => $pull['error'],
                    ]);
                }

                $result = array_merge($base, [
                    'ok' => true,
                    'order_status' => $pull['order_status'] ?? null,
                    'shop_ref' => (string) $shopId,
                    'webhook_event' => (bool) ($pull['webhook_event'] ?? false),
                    'shadow' => (bool) ($pull['shadow'] ?? false),
                    'jubelio_placeholder' => (bool) ($pull['jubelio_placeholder'] ?? false),
                    'skipped_duplicate' => (bool) ($pull['skipped_duplicate'] ?? false),
                    'refreshed_from_api' => (bool) ($pull['refreshed_from_api'] ?? false),
                    'repaired' => (bool) ($pull['repaired'] ?? false),
                ]);
            } else {
                $resolvedShopRef = $this->resolveTikTokShopRef($shopRef);
                if ($resolvedShopRef === null || $resolvedShopRef === '') {
                    return array_merge($base, ['error' => 'Pilih shop TikTok (shop_ref dari tiktok_shop_syncs).']);
                }

                $pull = $this->tikTokPull->pullAndIngestOrder($resolvedShopRef, $orderRef);
                if ($pull['error'] !== null) {
                    return array_merge($base, [
                        'shop_ref' => $resolvedShopRef,
                        'error' => $pull['error'],
                    ]);
                }

                $result = array_merge($base, [
                    'ok' => true,
                    'order_status' => $pull['order_status'] ?? null,
                    'shop_ref' => $resolvedShopRef,
                    'commerce_platform' => $pull['commerce_platform'] ?? null,
                    'webhook_event' => (bool) ($pull['webhook_event'] ?? false),
                    'inbox_event' => (bool) ($pull['inbox_event'] ?? false),
                    'skipped_duplicate' => (bool) ($pull['skipped_duplicate'] ?? false),
                    'repaired' => (bool) ($pull['repaired'] ?? false),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Marketplace order ref pull failed', [
                'channel' => $channel,
                'order_ref' => $orderRef,
                'shop_ref' => $shopRef,
                'message' => $e->getMessage(),
            ]);

            return array_merge($base, ['error' => $e->getMessage()]);
        }

        $result['return_signal'] = $this->detectReturnSignal($channel, $orderRef);
        $result['outcome'] = $this->resolveOutcome($result);

        if ($result['skipped_duplicate']) {
            if ($result['refreshed_from_api']) {
                $result['warning'] = trim(($result['warning'] ?? '').' Snapshot webhook tidak diduplikasi — shadow dan Current orders diperbarui dari API (sinyal return dicek ulang).');
            } else {
                $result['warning'] = trim(($result['warning'] ?? '').' Snapshot sudah ada di unified storage — tidak ada baris atau side effect baru.');
            }
        } elseif ($result['repaired']) {
            $result['warning'] = trim(($result['warning'] ?? '').' Webhook event sudah ada; baris Current orders diperbaiki tanpa event duplikat.');
        }

        if ($result['ok'] && ! $result['webhook_event'] && ! $result['shadow'] && ! ($result['inbox_event'] ?? false) && ! ($result['jubelio_placeholder'] ?? false) && ! $result['skipped_duplicate'] && ! $result['repaired']) {
            $result['warning'] = trim(($result['warning'] ?? '').' Tidak ada layer ingest aktif.');
        }

        return $result;
    }

    /**
     * @param  list<string>|string  $orderRefs
     * @return array{
     *   ok: bool,
     *   batch: bool,
     *   channel: string,
     *   shop_ref: string|null,
     *   results: list<array<string, mixed>>,
     *   summary: array{total: int, ok: int, skipped_duplicate: int, refreshed: int, repaired: int, error: int},
     *   error: string|null,
     * }
     */
    public function pullBatch(string $channel, array|string $orderRefs, ?string $shopRef = null): array
    {
        $normalized = $this->normalizeOrderRefs($orderRefs);
        $maxRefs = max(1, (int) config('marketplace.fetch_order.batch_max_refs', 50));
        $delayMs = max(0, (int) config('marketplace.fetch_order.batch_delay_ms', 250));

        if ($normalized === []) {
            return [
                'ok' => false,
                'batch' => true,
                'channel' => strtolower(trim($channel)),
                'shop_ref' => $shopRef,
                'results' => [],
                'summary' => ['total' => 0, 'ok' => 0, 'skipped_duplicate' => 0, 'refreshed' => 0, 'repaired' => 0, 'error' => 0],
                'error' => 'Tidak ada order ref valid di daftar.',
            ];
        }

        if (count($normalized) > $maxRefs) {
            return [
                'ok' => false,
                'batch' => true,
                'channel' => strtolower(trim($channel)),
                'shop_ref' => $shopRef,
                'results' => [],
                'summary' => ['total' => count($normalized), 'ok' => 0, 'skipped_duplicate' => 0, 'refreshed' => 0, 'repaired' => 0, 'error' => 0],
                'error' => "Maksimal {$maxRefs} order ref per batch — persingkat daftar.",
            ];
        }

        $results = [];
        $summary = ['total' => count($normalized), 'ok' => 0, 'skipped_duplicate' => 0, 'refreshed' => 0, 'repaired' => 0, 'error' => 0];

        foreach ($normalized as $index => $orderRef) {
            if ($index > 0 && $delayMs > 0) {
                usleep($delayMs * 1000);
            }

            $row = $this->pull($channel, $orderRef, $shopRef);
            $results[] = $row;

            if ($row['error'] !== null) {
                $summary['error']++;
            } else {
                $summary['ok']++;
                if ($row['outcome'] === 'refreshed' || ($row['refreshed_from_api'] ?? false)) {
                    $summary['refreshed']++;
                } elseif ($row['skipped_duplicate']) {
                    $summary['skipped_duplicate']++;
                }
                if ($row['repaired']) {
                    $summary['repaired']++;
                }
            }
        }

        return [
            'ok' => $summary['error'] < $summary['total'],
            'batch' => true,
            'channel' => (string) ($results[0]['channel'] ?? strtolower(trim($channel))),
            'shop_ref' => filled($shopRef) ? trim($shopRef) : ($results[0]['shop_ref'] ?? null),
            'results' => $results,
            'summary' => $summary,
            'error' => null,
        ];
    }

    /**
     * @param  list<string>|string  $input
     * @return list<string>
     */
    public function normalizeOrderRefs(array|string $input): array
    {
        if (is_string($input)) {
            $input = preg_split('/[\s,;]+/', $input) ?: [];
        }

        $seen = [];
        $refs = [];
        foreach ($input as $raw) {
            $ref = trim((string) $raw);
            if ($ref === '') {
                continue;
            }
            $key = strtolower($ref);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $refs[] = $ref;
        }

        return $refs;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    protected function resolveOutcome(array $result): string
    {
        if ($result['error'] !== null) {
            return 'error';
        }
        if (($result['refreshed_from_api'] ?? false) && ($result['skipped_duplicate'] ?? false)) {
            return 'refreshed';
        }
        if ($result['skipped_duplicate'] ?? false) {
            return 'skipped_duplicate';
        }
        if ($result['repaired'] ?? false) {
            return 'repaired';
        }

        return 'ok';
    }

    protected function resolveShopeeShopId(?string $shopRef): int
    {
        if (filled($shopRef) && is_numeric($shopRef)) {
            return (int) $shopRef;
        }

        return 0;
    }

    protected function resolveTikTokShopRef(?string $shopRef): ?string
    {
        if (filled($shopRef)) {
            return $shopRef;
        }

        if (! Schema::hasTable('tiktok_shop_syncs')) {
            return null;
        }

        if (TiktokShopSync::query()->count() === 1) {
            $only = TiktokShopSync::query()->value('shop_ref');

            return filled($only) ? (string) $only : null;
        }

        return null;
    }

    protected function detectReturnSignal(string $channel, string $orderRef): bool
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return false;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return false;
        }

        return $this->returnEligibility->passesReturnGate($order);
    }
}