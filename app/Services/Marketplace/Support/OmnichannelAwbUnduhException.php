<?php

namespace App\Services\Marketplace\Support;

/**
 * Unduh AWB cannot produce the merged file; carries only the orders that caused it.
 */
class OmnichannelAwbUnduhException extends \RuntimeException
{
    /**
     * @param  list<array{storage_channel: string, order_ref: string}>  $rows
     */
    public function __construct(string $message, public readonly array $rows)
    {
        parent::__construct($message);
    }
}
