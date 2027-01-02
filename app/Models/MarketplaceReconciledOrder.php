<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketplaceReconciledOrder extends Model
{
    public const INGEST_VIA_SCHEDULED = 'scheduled';

    public const INGEST_VIA_CLI = 'cli';

    public const INGEST_VIA_MANUAL = 'manual';

    protected $table = 'marketplace_reconciled_orders';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'platform_created_at' => 'datetime',
            'platform_update_at' => 'datetime',
            'detected_at' => 'datetime',
            'ingested_at' => 'datetime',
            'aria_order_first_received_at' => 'datetime',
        ];
    }

    public function channelOrder(): BelongsTo
    {
        return $this->belongsTo(MarketplaceChannelOrder::class, 'aria_channel_order_id');
    }

    public function missedPushGap(): BelongsTo
    {
        return $this->belongsTo(MarketplaceMissedPushGap::class, 'missed_push_gap_id');
    }
}
