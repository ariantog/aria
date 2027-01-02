<?php

namespace App\Services\Marketplace;

/**
 * TikTok wants one of its own reasons on a rejected cancel request and the buyer sees it, so the user picks it.
 */
class TikTokCancelRejectReasonRequired extends \InvalidArgumentException
{
    /**
     * @param  list<array{name: string, text: string}>  $reasons
     */
    public function __construct(public readonly array $reasons)
    {
        parent::__construct('TikTok meminta alasan penolakan. Pilih alasannya, lalu kirim lagi.');
    }
}
