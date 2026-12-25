<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceOrderShadow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * SQL prefilter so /omnichannel/returns includes post-ship partial returns when
 * order_status is COMPLETED (or in-flight) but webhook/shadow still carries return signals.
 */
class OmnichannelReturnsPostShipListScope
{
    /** @var list<string> */
    private const TIKTOK_POST_SHIP_HEADERS = [
        'COMPLETED',
        'PARTIALLY_SHIPPING',
        'IN_TRANSIT',
        'DELIVERED',
    ];

    public function applyOrExists(Builder $outer): void
    {
        if (! Schema::hasTable('marketplace_webhook_events')) {
            return;
        }

        $outer->orWhere(function (Builder $postShip) {
            $postShip->where(function (Builder $tiktok) {
                $tiktok->where('marketplace_channel_orders.channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                    ->where(function (Builder $headers) {
                        foreach (self::TIKTOK_POST_SHIP_HEADERS as $header) {
                            $headers->orWhereRaw('UPPER(TRIM(marketplace_channel_orders.order_status)) = ?', [$header]);
                        }
                    })
                    ->whereExists(function ($sub) {
                        $sub->selectRaw('1')
                            ->from('marketplace_webhook_events')
                            ->whereColumn('marketplace_webhook_events.order_ref', 'marketplace_channel_orders.order_ref')
                            ->where('marketplace_webhook_events.channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                            ->where(function ($signal) {
                                foreach (['CANCEL', 'CANCELLED', 'CANCELED'] as $cancel) {
                                    $signal->orWhereRaw('UPPER(TRIM(marketplace_webhook_events.order_status)) = ?', [$cancel]);
                                }
                                $signal->orWhere('marketplace_webhook_events.payload', 'like', '%"cancel_reason"%')
                                    ->orWhere('marketplace_webhook_events.payload', 'like', '%"return_line_items"%')
                                    ->orWhere('marketplace_webhook_events.payload', 'like', '%"display_status":"CANCELLED"%')
                                    ->orWhere('marketplace_webhook_events.payload', 'like', '%"display_status": "CANCELLED"%');
                            });
                    });
            });

            if (Schema::hasTable('marketplace_order_shadows')) {
                $postShip->orWhere(function (Builder $shopee) {
                    $shopee->where('marketplace_channel_orders.channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                        ->whereRaw('UPPER(TRIM(marketplace_channel_orders.order_status)) = ?', ['COMPLETED'])
                        ->whereExists(function ($sub) {
                            $sub->selectRaw('1')
                                ->from('marketplace_order_shadows')
                                ->whereColumn('marketplace_order_shadows.external_order_sn', 'marketplace_channel_orders.order_ref')
                                ->where('marketplace_order_shadows.channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
                                ->where(function ($payload) {
                                    $payload->where('marketplace_order_shadows.channel_payload', 'like', '%"return_request_due_date"%')
                                        ->orWhere('marketplace_order_shadows.channel_payload', 'like', '%"returned_qty"%')
                                        ->orWhere('marketplace_order_shadows.channel_payload', 'like', '%"return_requested_qty"%');
                                });
                        });
                });
            }
        });
    }
}