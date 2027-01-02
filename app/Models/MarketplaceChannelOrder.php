<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Latest known state per marketplace order (channel + order_ref).
 */
class MarketplaceChannelOrder extends Model
{
    public const UPDATED_AT = 'updated_at';

    public const CREATED_AT = null;

    public const COL_OPS_BUCKET_CODE = 'ops_bucket_code';

    public const COL_WORKFLOW_STATUS = 'workflow_status';

    protected $table = 'marketplace_channel_orders';

    protected $fillable = [
        'channel',
        'order_ref',
        'shop_ref',
        'order_status',
        'commerce_platform',
        'platform_warehouse_id',
        'platform_location_id',
        'aria_warehouse_id',
        'warehouse_relocation_log',
        'fulfilment_warehouse_frozen_at',
        'shopee_shipping_parameter_snapshot',
        'shipping_agent',
        'detail_enriched_at',
        'detail_enrich_error',
        'last_event_at',
        'first_received_at',
        'paid_at',
        'marketplace_ordered_at',
        'last_webhook_event_id',
        'updated_at',
        'awb_printed_by',
        'awb_printed_at',
        'awb_scanned_by',
        'awb_scanned_at',
        'tracking_number',
        'awb_document_requested_at',
        'awb_document_ready_at',
        'awb_stored_path',
        'awb_stored_at',
        'ready_to_ship_cleared_at',
        'ready_to_ship_cleared_by',
        'ops_manually_finished_at',
        'ops_manually_finished_by',
        'ops_manually_finished_note',
        'flexi_escrow_post_blocked_at',
        'posted_transaction_id',
        'posted_at',
        'posted_return_transaction_id',
        'posted_return_at',
        'return_verified_at',
        'return_verified_by',
        'return_verify_note',
        'return_excluded_line_keys',
        'return_dismissed_at',
        'return_dismissed_by',
        'return_dismiss_note',
        'expected_sell_invoice',
        'post_sell_shipped',
        'has_sell_invoice',
        'ops_bucket_code',
        'workflow_status',
        'error_status',
        'error_message',
        'native_marketplace_posted',
        'post_sell_kpi_eligible',
        'post_sell_kpi_error',
        'post_sell_block_reason',
        'order_line_qty_total',
        'order_payment_received',
        'order_payment_method',
    ];

    protected function casts(): array
    {
        return [
            'last_event_at' => 'datetime',
            'first_received_at' => 'datetime',
            'paid_at' => 'datetime',
            'marketplace_ordered_at' => 'datetime',
            'updated_at' => 'datetime',
            'aria_warehouse_id' => 'integer',
            'warehouse_relocation_log' => 'array',
            'fulfilment_warehouse_frozen_at' => 'datetime',
            'shopee_shipping_parameter_snapshot' => 'array',
            'detail_enriched_at' => 'datetime',
            'awb_printed_by' => 'integer',
            'awb_printed_at' => 'datetime',
            'awb_scanned_by' => 'integer',
            'awb_scanned_at' => 'datetime',
            'awb_document_requested_at' => 'datetime',
            'awb_document_ready_at' => 'datetime',
            'awb_stored_at' => 'datetime',
            'ready_to_ship_cleared_at' => 'datetime',
            'ready_to_ship_cleared_by' => 'integer',
            'ops_manually_finished_at' => 'datetime',
            'ops_manually_finished_by' => 'integer',
            'flexi_escrow_post_blocked_at' => 'datetime',
            'posted_transaction_id' => 'integer',
            'posted_at' => 'datetime',
            'posted_return_transaction_id' => 'integer',
            'posted_return_at' => 'datetime',
            'return_verified_at' => 'datetime',
            'return_verified_by' => 'integer',
            'return_excluded_line_keys' => 'array',
            'return_dismissed_at' => 'datetime',
            'return_dismissed_by' => 'integer',
            'post_sell_shipped' => 'boolean',
            'has_sell_invoice' => 'boolean',
            'native_marketplace_posted' => 'boolean',
            'post_sell_kpi_eligible' => 'boolean',
            'post_sell_kpi_error' => 'boolean',
            'order_line_qty_total' => 'integer',
            'order_payment_received' => 'decimal:2',
        ];
    }

    /**
     * When the marketplace last told Aria something about this order: its last push, or the last time Aria
     * read the order. The status on the orders page is as old as this.
     */
    public function lastHeardAt(): ?CarbonInterface
    {
        return collect([$this->last_event_at, $this->detail_enriched_at])->filter()->max();
    }

    public function returnDismissedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'return_dismissed_by');
    }

    public function returnVerifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'return_verified_by');
    }

    public function awbPrintedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'awb_printed_by');
    }

    public function awbScannedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'awb_scanned_by');
    }

    public function lastWebhookEvent(): BelongsTo
    {
        return $this->belongsTo(MarketplaceWebhookEvent::class, 'last_webhook_event_id');
    }
}
