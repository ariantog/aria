<?php

namespace App\Services\Marketplace;

use App\Services\Marketplace\OmnichannelMarkOrderFinishedService as Finish;

/**
 * What the orders list says before "Tandai selesai" closes one order (ari, 2027-01-02: "create a warning
 * dialog making sure either: 1. order is cancelled 2. sell and/or return exists").
 *
 * It only words what {@see OmnichannelMarkOrderFinishedService} will do with the order: the service decides
 * again on the server. Works from values the row already carries, so the list runs no query for it.
 */
final class OmnichannelOrderFinishWarning
{
    /** Cancelled, or a SELL / RETURN exists: the order closes at once. */
    public const OK = 'ok';

    /** Neither is known and the parcel has not left: the marketplace is asked before anything closes. */
    public const ASK = 'ask';

    /** Neither is known and the parcel left: closing loses the sale. */
    public const WITHOUT_SELL = 'without_sell';

    /** Cancelled after the parcel left, and no SELL or RETURN: closing loses the sale as well. */
    public const WITHOUT_SELL_CANCELLED = 'without_sell_cancelled';

    /**
     * @param  Finish::MODE_*|null  $finishMode  {@see OmnichannelMarkOrderFinishedService::finishMode()}
     * @return self::OK|self::ASK|self::WITHOUT_SELL|self::WITHOUT_SELL_CANCELLED
     */
    public static function state(?string $finishMode, bool $cancelled, bool $hasSell, bool $hasReturn): string
    {
        // Same question as OmnichannelMarkOrderFinishedService::asksMarketplace().
        if ($finishMode === Finish::MODE_CHECK && ! $hasSell) {
            return self::ASK;
        }

        if ($finishMode === Finish::MODE_CLOSE || $hasSell || $hasReturn) {
            return self::OK;
        }

        return $cancelled ? self::WITHOUT_SELL_CANCELLED : self::WITHOUT_SELL;
    }

    /**
     * The dialog's closing note and its confirm button, per state. Sent to the page once, not per row.
     *
     * @return array<string, array{note: string, confirm: string, danger: bool}>
     */
    public static function texts(): array
    {
        return [
            self::OK => [
                'note' => 'Salah satunya sudah benar. Order ditandai selesai dan tidak perlu diproses lagi.',
                'confirm' => 'Tandai selesai',
                'danger' => false,
            ],
            self::ASK => [
                'note' => 'Aria belum melihat keduanya. Setelah Anda lanjut, Aria tanya dulu ke marketplace: kalau order sudah batal, order pindah ke Dibatalkan dan stoknya kembali. Kalau order masih aktif, order tidak ditutup.',
                'confirm' => 'Cek marketplace, lalu tutup',
                'danger' => false,
            ],
            self::WITHOUT_SELL => [
                'note' => 'Aria belum melihat keduanya, padahal barangnya sudah keluar. Kalau ditutup sekarang, penjualannya tidak tercatat otomatis. Kalau barang sudah diserahkan ke kurir, klik Batal lalu pakai Sudah diserahkan kurir supaya SELL diposting otomatis.',
                'confirm' => 'Tetap tutup tanpa SELL',
                'danger' => true,
            ],
            self::WITHOUT_SELL_CANCELLED => [
                'note' => 'Order ini batal setelah barangnya keluar, dan SELL atau retur belum ada. Kalau ditutup sekarang, penjualannya tidak tercatat. Kalau barangnya tidak kembali, klik Batal lalu buat Transaksi Manual di detail order.',
                'confirm' => 'Tetap tutup tanpa SELL',
                'danger' => true,
            ],
        ];
    }
}
