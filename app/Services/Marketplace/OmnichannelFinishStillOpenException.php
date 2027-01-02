<?php

namespace App\Services\Marketplace;

/**
 * "Tandai selesai" on an order that never left: the marketplace still waits for it, or gave no answer.
 */
class OmnichannelFinishStillOpenException extends \InvalidArgumentException
{
    /** @param  string|null  $marketplaceStatus  Null: the marketplace could not be read */
    public function __construct(public readonly ?string $marketplaceStatus)
    {
        parent::__construct($marketplaceStatus === null
            ? 'Order belum ditutup karena marketplace tidak menjawab. Coba lagi beberapa menit lagi.'
            : "Order belum ditutup karena masih aktif di marketplace ({$marketplaceStatus}). Selesaikan errornya supaya order bisa dikirim.");
    }
}
