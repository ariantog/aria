<?php

namespace App\Support;

/**
 * Canonical full-page order detail URLs (Shopee / TikTok / Tokopedia), shared by redirects and Blade.
 */
final class OmnichannelChannelOrderDetailUrl
{
    public static function pageUrl(string $storageChannel, string $orderRef, ?string $commercePlatform = null): ?string
    {
        $orderRef = trim($orderRef);
        if ($orderRef === '') {
            return null;
        }

        $storageChannel = strtolower(trim($storageChannel));
        if ($storageChannel === 'tiktok' && strtoupper(trim((string) $commercePlatform)) === 'TOKOPEDIA') {
            return route('omnichannel.tokopedia.show', ['orderRef' => $orderRef]);
        }

        return match ($storageChannel) {
            'shopee' => route('omnichannel.shopee.show', ['ordersn' => $orderRef]),
            'tiktok' => route('omnichannel.tiktok.show', ['orderRef' => $orderRef]),
            default => route('omnichannel.orders.show', ['channel' => $storageChannel, 'orderRef' => $orderRef]),
        };
    }

    /**
     * @param  'shopee'|'tiktok'|'tokopedia'|string  $urlChannel
     */
    public static function pageUrlForUrlChannel(string $urlChannel, string $orderRef): string
    {
        $orderRef = trim($orderRef);
        $urlChannel = strtolower(trim($urlChannel));

        return match ($urlChannel) {
            'tokopedia' => route('omnichannel.tokopedia.show', ['orderRef' => $orderRef]),
            'tiktok' => route('omnichannel.tiktok.show', ['orderRef' => $orderRef]),
            'shopee' => route('omnichannel.shopee.show', ['ordersn' => $orderRef]),
            default => route('omnichannel.orders.show', ['channel' => $urlChannel, 'orderRef' => $orderRef]),
        };
    }
}