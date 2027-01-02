<?php

namespace App\Services\Marketplace;

use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus as Status;

/**
 * The one button a row of Current orders offers for its problem (ari, 2027-01-02: "A, with a next-step
 * button"). It only names an action the page already has; it decides nothing about the order, and it reads
 * nothing from the database.
 *
 * A marketplace "shipped" status alone never posts a SELL: the cron posts from Siap Kirim only. That is why an
 * order that left without a SELL gets "Sudah diserahkan kurir", the click that moves it there.
 */
final class OmnichannelOrderRowNextStep
{
    /** "Sudah diserahkan kurir" for this one order. */
    public const HANDOFF = 'handoff';

    /** "Minta AWB" for this one order. */
    public const REQUEST_AWB = 'request_awb';

    /** Opens the order detail, where SKU links, stock and manual posting are. */
    public const DETAIL = 'detail';

    /** "Tandai selesai" for this one order. */
    public const FINISH = 'finish';

    /**
     * @param  bool  $handoffEligible  "Sudah diserahkan kurir" accepts the order
     * @param  bool  $awbRequestable  "Minta AWB" accepts the order
     * @param  bool  $finishOffered  the row has its own "Tandai selesai"
     * @return array{action: string, label: string, primary: bool}|null Null: the row needs no button
     */
    public static function for(?string $errorStatus, bool $handoffEligible, bool $awbRequestable, bool $finishOffered): ?array
    {
        $step = match ((string) $errorStatus) {
            Status::ERROR_NOT_SCANNED,
            Status::ERROR_NOT_DOWNLOADED => $handoffEligible ? self::step(self::HANDOFF, 'Sudah diserahkan kurir', true) : null,
            Status::ERROR_AWB_FAILED => $awbRequestable ? self::step(self::REQUEST_AWB, 'Minta AWB lagi', true) : null,
            Status::ERROR_UNLINKED_ITEM => self::step(self::DETAIL, 'Link SKU'),
            Status::ERROR_STOCK_SHORTAGE => self::step(self::DETAIL, 'Cek stok'),
            Status::ERROR_NO_WAREHOUSE,
            Status::ERROR_ENRICH_FAILED,
            Status::ERROR_POST_FAILED,
            Status::ERROR_SELL_MISSING => self::step(self::DETAIL, 'Buka detail'),
            default => null,
        };

        if ($step !== null) {
            return $step;
        }

        return $finishOffered ? self::step(self::FINISH, 'Tandai selesai') : null;
    }

    /** @return array{action: string, label: string, primary: bool} */
    private static function step(string $action, string $label, bool $primary = false): array
    {
        return ['action' => $action, 'label' => $label, 'primary' => $primary];
    }
}
