<?php

namespace App\Services\Marketplace;


/**
 * Channel-accurate AWB / logistics tracking extraction from marketplace JSON (display + persist backfill).
 */
class OmnichannelMarketplaceTrackingExtractor
{
    /**
     * @param  list<array<string, mixed>>  $payloads
     * @return list<string>
     */
    public function collect(string $channel, ?string $persistedTracking, array $payloads): array
    {
        $channel = strtolower(trim($channel));
        $numbers = [];

        $persisted = trim((string) $persistedTracking);
        if ($persisted !== '') {
            $numbers[] = mb_substr($persisted, 0, 128);
        }

        foreach ($payloads as $payload) {
            if (! is_array($payload) || $payload === []) {
                continue;
            }
            foreach ($this->extractAll($channel, $payload) as $tracking) {
                $numbers[] = $tracking;
            }
        }

        return $this->dedupe($numbers);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    public function extractAll(string $channel, array $payload): array
    {
        $channel = strtolower(trim($channel));

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return $this->dedupe($this->extractFromShopeePayload($payload));
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            return $this->dedupe($this->extractFromTikTokPayload($payload));
        }

        return [];
    }

    /**
     * First tracking number from a payload (warehouse ingest / enrich).
     *
     * @param  array<string, mixed>  $payload
     */
    public function extractPrimary(string $channel, array $payload): string
    {
        $all = $this->extractAll($channel, $payload);

        return $all[0] ?? '';
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function extractFromShopeePayload(array $payload): array
    {
        $numbers = [];
        [$shopeePushData, $shopeeOrderRow] = ShopeeOrderPickupLocation::payloadSlices($payload);
        $slices = array_filter([$payload, $shopeePushData, $shopeeOrderRow], fn ($row) => is_array($row) && $row !== []);

        foreach ($slices as $slice) {
            $this->pushAwbCandidate($numbers, $slice['tracking_number'] ?? null);
            $this->pushAwbCandidate($numbers, $slice['tracking_no'] ?? null);

            $packages = is_array($slice['package_list'] ?? null) ? $slice['package_list'] : [];
            foreach ($packages as $package) {
                if (! is_array($package)) {
                    continue;
                }
                $this->pushAwbCandidate($numbers, $package['tracking_number'] ?? null);
                $this->pushAwbCandidate($numbers, $package['tracking_no'] ?? null);
            }
        }

        $responseList = $payload['response']['order_list'] ?? null;
        if (is_array($responseList)) {
            foreach ($responseList as $orderRow) {
                if (! is_array($orderRow)) {
                    continue;
                }
                $this->pushAwbCandidate($numbers, $orderRow['tracking_number'] ?? null);
                $this->pushAwbCandidate($numbers, $orderRow['tracking_no'] ?? null);
                $packages = is_array($orderRow['package_list'] ?? null) ? $orderRow['package_list'] : [];
                foreach ($packages as $package) {
                    if (! is_array($package)) {
                        continue;
                    }
                    $this->pushAwbCandidate($numbers, $package['tracking_number'] ?? null);
                    $this->pushAwbCandidate($numbers, $package['tracking_no'] ?? null);
                }
            }
        }

        return $numbers;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function extractFromTikTokPayload(array $payload): array
    {
        $numbers = [];

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $this->pushAwbCandidate($numbers, $data['tracking_number'] ?? null);
        $this->pushAwbCandidate($numbers, $data['tracking_no'] ?? null);

        if (is_array($data['packages'] ?? null)) {
            foreach ($data['packages'] as $package) {
                if (is_array($package)) {
                    $this->appendFromTikTokPackage($numbers, $package);
                }
            }
        }

        if (is_array($data['line_items'] ?? null)) {
            foreach ($data['line_items'] as $line) {
                if (is_array($line)) {
                    $this->pushAwbCandidate($numbers, $line['tracking_number'] ?? null);
                }
            }
        }

        $orderSlice = $this->tikTokOrderSliceFromPayload($payload);
        $this->appendFromTikTokOrderSlice($numbers, $orderSlice);

        if ($orderSlice !== $payload) {
            $this->appendFromTikTokOrderSlice($numbers, $payload);
        }

        return $numbers;
    }

    /**
     * @param  array<string, mixed>  $order
     */
    private function appendFromTikTokOrderSlice(array &$numbers, array $order): void
    {
        $this->pushAwbCandidate($numbers, $order['tracking_number'] ?? null);
        $this->pushAwbCandidate($numbers, $order['tracking_no'] ?? null);

        $packages = is_array($order['packages'] ?? null) ? $order['packages'] : [];
        if ($packages === [] && is_array($order['package_list'] ?? null)) {
            $packages = $order['package_list'];
        }
        foreach ($packages as $package) {
            if (is_array($package)) {
                $this->appendFromTikTokPackage($numbers, $package);
            }
        }

        $lines = is_array($order['line_items'] ?? null) ? $order['line_items'] : [];
        foreach ($lines as $line) {
            if (is_array($line)) {
                $this->pushAwbCandidate($numbers, $line['tracking_number'] ?? null);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $package
     */
    private function appendFromTikTokPackage(array &$numbers, array $package): void
    {
        $this->pushAwbCandidate($numbers, $package['tracking_number'] ?? null);
        $this->pushAwbCandidate($numbers, $package['tracking_no'] ?? null);
    }

    /**
     * @param  list<string>  $numbers
     */
    private function pushAwbCandidate(array &$numbers, mixed $value): void
    {
        $tracking = trim((string) $value);
        if ($tracking === '') {
            return;
        }

        if ($this->looksLikeShopeePackageNumber($tracking)) {
            return;
        }

        $numbers[] = mb_substr($tracking, 0, 128);
    }

    private function looksLikeShopeePackageNumber(string $tracking): bool
    {
        return str_starts_with(strtoupper($tracking), 'OFG');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function tikTokOrderSliceFromPayload(array $payload): array
    {
        if (is_array($payload['order'] ?? null)) {
            return $payload['order'];
        }

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        if (is_array($data['order_detail'] ?? null)) {
            return $data['order_detail'];
        }

        $orders = $data['orders'] ?? null;
        if (is_array($orders)) {
            foreach ($orders as $row) {
                if (is_array($row)) {
                    return $row;
                }
            }
        }

        if (is_array($data['order'] ?? null)) {
            return $data['order'];
        }

        return $payload;
    }

    /**
     * @param  list<string>  $numbers
     * @return list<string>
     */
    private function dedupe(array $numbers): array
    {
        $seen = [];
        $out = [];

        foreach ($numbers as $tracking) {
            $tracking = mb_substr(trim($tracking), 0, 128);
            if ($tracking === '') {
                continue;
            }

            $key = strtoupper(str_replace([' ', '-'], '', $tracking));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $tracking;
        }

        return $out;
    }
}
