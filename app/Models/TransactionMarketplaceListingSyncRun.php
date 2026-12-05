<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TransactionMarketplaceListingSyncRun extends Model
{
    public const MODE_ALL = 'all';

    public const MODE_FAILED_ONLY = 'failed_only';

    public const OUTCOME_NO_LINKED = 'no_linked';

    public const OUTCOME_SUCCESS = 'success';

    public const OUTCOME_PARTIAL = 'partial';

    public const OUTCOME_FAILED = 'failed';

    protected $table = 'transaction_marketplace_listing_sync_runs';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'transaction_id' => 'integer',
            'side' => 'integer',
            'warehouse_id' => 'integer',
            'user_id' => 'integer',
            'pushed_count' => 'integer',
            'skipped_count' => 'integer',
            'failed_count' => 'integer',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(TransactionMarketplaceListingSyncRunLine::class, 'sync_run_id');
    }
}