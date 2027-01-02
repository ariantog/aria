<?php

namespace App\Services\Marketplace;

/** Thread-local run id / ingest_via while batch reconcile is in flight. */
class MarketplaceMissedPushReconcileRunHolder
{
    private static ?MarketplaceMissedPushReconcileRunContext $current = null;

    public static function set(?MarketplaceMissedPushReconcileRunContext $context): void
    {
        self::$current = $context;
    }

    public static function current(): ?MarketplaceMissedPushReconcileRunContext
    {
        return self::$current;
    }
}
