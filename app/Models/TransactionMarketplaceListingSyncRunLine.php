<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionMarketplaceListingSyncRunLine extends Model
{
    public const OUTCOME_SKIPPED_NOT_LINKED = 'skipped_not_linked';

    public const OUTCOME_SKIPPED_IDEMPOTENT = 'skipped_idempotent';

    public const OUTCOME_SUCCESS = 'success';

    public const OUTCOME_FAILED = 'failed';

    protected $table = 'transaction_marketplace_listing_sync_run_lines';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'sync_run_id' => 'integer',
            'item_id' => 'integer',
            'listing_push_id' => 'integer',
        ];
    }

    public function syncRun(): BelongsTo
    {
        return $this->belongsTo(TransactionMarketplaceListingSyncRun::class, 'sync_run_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}