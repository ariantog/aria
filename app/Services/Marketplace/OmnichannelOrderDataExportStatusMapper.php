<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;

/**
 * Map {@see MarketplaceChannelOrder::order_status} to CTS / Jubelio-style export labels.
 *
 * Export vocabulary (sample CTS 0912 2044.xlsx): PENDING, PROCESSING, SHIPPED, CANCELED,
 * plus COMPLETED and RETURNED when the marketplace reports those terminals.
 */
class OmnichannelOrderDataExportStatusMapper
{
    /** @var list<string> */
    private const CANCELED = ['CANCELLED', 'CANCELED', 'CANCEL', 'IN_CANCEL'];

    /** @var list<string> */
    private const RETURNED = ['TO_RETURN', 'RETURNED'];

    /** @var list<string> */
    private const SHIPPED = [
        'SHIPPED',
        'TO_CONFIRM_RECEIVE',
        'IN_TRANSIT',
        'DELIVERED',
        'PARTIALLY_SHIPPING',
    ];

    /** @var list<string> */
    private const PROCESSING = [
        'PROCESSED',
        'READY_TO_SHIP',
        'RETRY_SHIP',
        'AWAITING_SHIPMENT',
        'AWAITING_COLLECTION',
    ];

    /** @var list<string> */
    private const PENDING = ['UNPAID', 'ON_HOLD'];

    public function map(MarketplaceChannelOrder $order): string
    {
        $status = strtoupper(trim((string) ($order->order_status ?? '')));

        if ($status === '') {
            return 'PENDING';
        }

        if ($status === 'COMPLETED') {
            return 'COMPLETED';
        }

        if (in_array($status, self::CANCELED, true)) {
            return 'CANCELED';
        }

        if (in_array($status, self::RETURNED, true)) {
            return 'RETURNED';
        }

        if (in_array($status, self::SHIPPED, true)) {
            return 'SHIPPED';
        }

        if (in_array($status, self::PROCESSING, true)) {
            return 'PROCESSING';
        }

        if (in_array($status, self::PENDING, true)) {
            return 'PENDING';
        }

        return $status;
    }
}