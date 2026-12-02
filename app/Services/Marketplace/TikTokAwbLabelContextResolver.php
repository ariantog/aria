<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\TiktokShopSync;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Schema;

/**
 * Maps TikTok order detail + shipping-document API payload to integrated-AWB PDF fields.
 */
class TikTokAwbLabelContextResolver
{
    public function __construct(
        private TikTokShopOpenApiService $openApi,
    ) {}

    /**
     * @param  array<string, mixed>  $orderDetailApi
     * @param  array<string, mixed>|null  $shippingDocJson
     * @return array<string, mixed>
     */
    public function resolve(string $shopCipher, string $orderId, array $orderDetailApi, ?array $shippingDocJson = null): array
    {
        $order = $this->openApi->extractFirstOrder($orderDetailApi) ?? [];
        $orderId = trim($orderId !== '' ? $orderId : (string) ($order['id'] ?? ''));

        $commercePlatform = strtoupper((string) ($order['commerce_platform'] ?? ''));
        if ($commercePlatform === '' && Schema::hasTable('marketplace_channel_orders')) {
            $row = MarketplaceChannelOrder::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                ->where('order_ref', $orderId)
                ->first();
            if ($row !== null && filled($row->commerce_platform)) {
                $commercePlatform = strtoupper((string) $row->commerce_platform);
            }
        }

        $invoicePrefix = $commercePlatform === 'TOKOPEDIA' ? 'TP' : 'TT';
        $recipient = is_array($order['recipient_address'] ?? null)
            ? $order['recipient_address']
            : (is_array($order['shipping_address'] ?? null) ? $order['shipping_address'] : []);

        $pickupCode = $this->firstNonEmptyString([
            $shippingDocJson['data']['pick_up_code'] ?? null,
            $shippingDocJson['data']['pickup_code'] ?? null,
            $shippingDocJson['data']['collection_code'] ?? null,
            $order['pick_up_code'] ?? null,
            $shippingDocJson['data']['tracking_number'] ?? null,
            $order['tracking_number'] ?? null,
        ]);

        $courierBadge = $this->firstNonEmptyString([
            $order['shipping_provider_name'] ?? null,
            $order['delivery_option'] ?? null,
            $order['shipping_provider'] ?? null,
        ]);

        return [
            'order_id' => $orderId,
            'invoice_ref' => $invoicePrefix.'-'.$orderId,
            'pickup_code' => $pickupCode,
            'courier_badge' => strtoupper($this->courierShortCode($courierBadge)),
            'recipient_name' => trim((string) ($recipient['name'] ?? $recipient['full_name'] ?? '')),
            'recipient_phone' => $this->maskPhone((string) ($recipient['phone_number'] ?? $recipient['phone'] ?? '')),
            'recipient_address' => $this->formatAddress($recipient),
            'sender_name' => $this->resolveSenderName($shopCipher),
            'sender_phone' => '',
            'in_transit_label' => $this->formatInTransitTimestamp($order),
            'is_tokopedia' => $commercePlatform === 'TOKOPEDIA',
        ];
    }

    private function resolveSenderName(string $shopCipher): string
    {
        $shopCipher = trim($shopCipher);
        if ($shopCipher !== '' && Schema::hasTable('tiktok_shop_syncs')) {
            $name = TiktokShopSync::query()
                ->where('shop_cipher', $shopCipher)
                ->value('shop_name');
            if (filled($name)) {
                return trim((string) $name);
            }
        }

        return trim((string) config('tiktok_shop.awb_sender_name', 'CoreNation Active'));
    }

    /**
     * @param  array<string, mixed>  $address
     */
    private function formatAddress(array $address): string
    {
        $parts = [];
        foreach ([
            'address_detail',
            'address_line1',
            'address_line2',
            'address_line3',
            'address_line4',
        ] as $key) {
            $piece = trim((string) ($address[$key] ?? ''));
            if ($piece !== '') {
                $parts[] = $piece;
            }
        }

        if (isset($address['full_address']) && trim((string) $address['full_address']) !== '') {
            return trim((string) $address['full_address']);
        }

        $region = [];
        foreach (['district', 'city', 'state', 'region', 'postal_code', 'zipcode', 'country'] as $key) {
            $piece = trim((string) ($address[$key] ?? ''));
            if ($piece !== '') {
                $region[] = $piece;
            }
        }
        if ($region !== []) {
            $parts[] = implode(', ', $region);
        }

        return implode(', ', $parts);
    }

    private function maskPhone(string $phone): string
    {
        $phone = trim($phone);
        if ($phone === '') {
            return '';
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) < 6) {
            return $phone;
        }

        return '(+62)'.substr($digits, 0, 2).'******'.substr($digits, -2);
    }

    private function courierShortCode(string $label): string
    {
        $label = trim($label);
        if ($label === '') {
            return '';
        }

        if (preg_match('/\b([A-Z]{2,5})\b/', strtoupper($label), $match) === 1) {
            return $match[1];
        }

        return mb_substr(strtoupper($label), 0, 4);
    }

    /**
     * @param  array<string, mixed>  $order
     */
    private function formatInTransitTimestamp(array $order): string
    {
        foreach (['rts_time', 'update_time', 'create_time', 'paid_time'] as $key) {
            $raw = $order[$key] ?? null;
            if ($raw === null || $raw === '') {
                continue;
            }
            if (is_numeric($raw)) {
                return date('d/m/Y H:i', (int) $raw);
            }
            $parsed = strtotime((string) $raw);
            if ($parsed !== false) {
                return date('d/m/Y H:i', $parsed);
            }
        }

        return now()->format('d/m/Y H:i');
    }

    /**
     * @param  list<mixed>  $candidates
     */
    private function firstNonEmptyString(array $candidates): string
    {
        foreach ($candidates as $value) {
            $text = trim((string) $value);
            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }
}