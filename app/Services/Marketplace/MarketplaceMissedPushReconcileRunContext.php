<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceReconciledOrder;
use Illuminate\Support\Str;

/** Per-run metadata while {@see MarketplaceMissedPushReconcileService::reconcile()} is in flight. */
class MarketplaceMissedPushReconcileRunContext
{
    public function __construct(
        public readonly string $runId,
        public readonly string $ingestVia,
    ) {}

    public static function start(bool $scheduled): self
    {
        return new self(
            runId: (string) Str::uuid(),
            ingestVia: $scheduled
                ? MarketplaceReconciledOrder::INGEST_VIA_SCHEDULED
                : MarketplaceReconciledOrder::INGEST_VIA_CLI,
        );
    }
}
