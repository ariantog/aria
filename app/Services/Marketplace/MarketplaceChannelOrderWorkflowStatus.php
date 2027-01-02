<?php

namespace App\Services\Marketplace;

/**
 * Persisted operational workflow stage for marketplace_channel_orders (Jubelio v2 pill bar).
 */
final class MarketplaceChannelOrderWorkflowStatus
{
    public const UNPAID = 'unpaid';

    public const READY_TO_PROCESS = 'ready_to_process';

    public const REQUEST_CANCEL = 'request_cancel';

    public const READY_TO_SHIP = 'ready_to_ship';

    public const IN_TRANSIT = 'in_transit';

    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    /** @var list<string> */
    public const ALL = [
        self::UNPAID,
        self::READY_TO_PROCESS,
        self::REQUEST_CANCEL,
        self::READY_TO_SHIP,
        self::IN_TRANSIT,
        self::COMPLETED,
        self::CANCELLED,
    ];

    /** Badges on /omnichannel/orders (indexed COUNT only for these two). */
    public const BADGE_COUNT_STATUSES = [
        self::READY_TO_PROCESS,
        self::REQUEST_CANCEL,
    ];

    public const ERROR_UNLINKED_ITEM = 'unlinked_item';

    public const ERROR_STOCK_SHORTAGE = 'stock_shortage';

    public const ERROR_ENRICH_FAILED = 'enrich_failed';

    /** The order's marketplace location has no Aria gudang, so nothing can be reserved or posted for it. */
    public const ERROR_NO_WAREHOUSE = 'no_warehouse';

    public const ERROR_AWB_FAILED = 'awb_failed';

    public const ERROR_POST_FAILED = 'post_failed';

    /**
     * No longer written (2027-01-02): an order that left the warehouse gets its SELL from the cron without a
     * scan, without Unduh and after a cancel. Kept so that a row stored before that still shows its chip until
     * {@see MarketplaceOrderErrorSweep} looks at it again, a few cron runs after the deploy.
     */
    public const ERROR_NOT_SCANNED = 'not_scanned';

    public const ERROR_NOT_DOWNLOADED = 'not_downloaded';

    public const ERROR_SELL_MISSING = 'sell_missing';

    public static function label(string $workflowStatus): string
    {
        return match ($workflowStatus) {
            self::UNPAID => 'Belum dibayar',
            self::READY_TO_PROCESS => 'Siap proses',
            self::REQUEST_CANCEL => 'Request batal',
            self::READY_TO_SHIP => 'Siap kirim',
            self::IN_TRANSIT => 'Dalam pengiriman',
            self::COMPLETED => 'Selesai',
            self::CANCELLED => 'Dibatalkan',
            default => $workflowStatus,
        };
    }

    public static function errorLabel(?string $errorStatus): ?string
    {
        return match ($errorStatus) {
            self::ERROR_UNLINKED_ITEM => 'SKU belum link',
            self::ERROR_STOCK_SHORTAGE => 'Stok kurang',
            self::ERROR_ENRICH_FAILED => 'Enrich gagal',
            self::ERROR_NO_WAREHOUSE => 'Gudang belum dipetakan',
            self::ERROR_AWB_FAILED => 'Gagal AWB',
            self::ERROR_POST_FAILED => 'Gagal post',
            self::ERROR_NOT_SCANNED => 'Belum scan',
            self::ERROR_NOT_DOWNLOADED => 'Belum unduh AWB',
            self::ERROR_SELL_MISSING => 'Belum ada SELL',
            default => null,
        };
    }
}
