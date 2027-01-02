<?php

namespace App\Services\Marketplace;

/**
 * "Tandai selesai" on an order that has no SELL, without the user saying that this is intended.
 */
class OmnichannelFinishWithoutSellException extends \InvalidArgumentException
{
    public const WHAT_TO_DO = 'Kalau barang sudah keluar, klik Sudah diserahkan kurir supaya SELL diposting (order batal: Buat Transaksi Manual). Kalau memang tidak perlu SELL, centang Tutup tanpa SELL lalu klik Tandai selesai lagi.';

    public function __construct()
    {
        parent::__construct('Order belum ditutup karena belum ada SELL di Aria. '.self::WHAT_TO_DO);
    }
}
