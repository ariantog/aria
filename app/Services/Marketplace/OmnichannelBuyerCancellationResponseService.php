<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\User;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Log;

/**
 * Approve or reject active marketplace buyer cancellation requests (Request Batal).
 */
class OmnichannelBuyerCancellationResponseService
{
    public const OPERATION_ACCEPT = 'ACCEPT';

    public const OPERATION_REJECT = 'REJECT';

    public function __construct(
        private MarketplaceChannelOrderBuyerCancelEvaluator $buyerCancelEvaluator,
        private MarketplaceChannelOrderWorkflowResolver $workflowResolver,
        private OmnichannelPostSellOrderFlagsRefresher $postSellFlagsRefresher,
        private ShopeeAdminOpenApiService $shopeeAdmin,
        private TikTokShopOpenApiService $tikTokShop,
        private MarketplaceOnOrderCancelRelease $onOrderCancelRelease,
    ) {}

    public function qualifies(MarketplaceChannelOrder $order): bool
    {
        if ((int) ($order->posted_transaction_id ?? 0) > 0) {
            return false;
        }

        return $this->buyerCancelEvaluator->cancelInProgressNonTerminal($order);
    }

    public function accept(User $actor, MarketplaceChannelOrder $order): void
    {
        $this->respond($actor, $order, self::OPERATION_ACCEPT);
    }

    public function reject(User $actor, MarketplaceChannelOrder $order): void
    {
        $this->respond($actor, $order, self::OPERATION_REJECT);
    }

    private function respond(User $actor, MarketplaceChannelOrder $order, string $operation): void
    {
        unset($actor);

        if (! $this->qualifies($order)) {
            throw new \InvalidArgumentException('Order tidak dalam status Request batal yang aktif.');
        }

        $channel = strtolower((string) $order->channel);
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            throw new \InvalidArgumentException('Order ref kosong.');
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $this->respondShopee($orderRef, $operation, $order);

            return;
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $this->respondTikTok($order, $operation);

            return;
        }

        throw new \InvalidArgumentException('Kanal ini belum mendukung approve/tolak pembatalan dari Aria.');
    }

    private function respondShopee(string $orderSn, string $operation, MarketplaceChannelOrder $order): void
    {
        if (! $this->shopeeAdmin->isConfigured()) {
            throw new \InvalidArgumentException('Koneksi Shopee Admin belum dikonfigurasi.');
        }

        $shopId = (int) ($order->shop_ref ?? 0);
        if ($shopId <= 0) {
            $shopId = null;
        }

        $result = $this->shopeeAdmin->handleBuyerCancellation($orderSn, $operation, $shopId);
        if ($result === null) {
            throw new \InvalidArgumentException('Shopee menolak permintaan pembatalan — cek log atau Seller Center.');
        }

        $this->refreshAfterMarketplaceResponse($order);
    }

    private function respondTikTok(MarketplaceChannelOrder $order, string $operation): void
    {
        $orderRef = trim((string) $order->order_ref);
        $detail = $this->tikTokShop->getOrderDetail(
            $orderRef,
            shopRef: $order->shop_ref,
            ariaWarehouseId: (int) ($order->aria_warehouse_id ?? 0) ?: null,
        );
        if ($detail === null) {
            throw new \InvalidArgumentException('TikTok Shop tidak mengembalikan detail order.');
        }

        $cipher = $this->tikTokShop->resolveShopCipherForOrderDetail(
            null,
            $order->shop_ref,
            (int) ($order->aria_warehouse_id ?? 0) ?: null,
        );
        if ($cipher === null || $cipher === '') {
            throw new \InvalidArgumentException('Shop cipher TikTok tidak ditemukan untuk order ini.');
        }

        $cancellationId = $this->tikTokShop->extractActiveCancellationId($detail, $orderRef);
        if ($cancellationId === null || $cancellationId === '') {
            throw new \InvalidArgumentException('Tidak ada cancellation_id aktif pada order TikTok.');
        }

        $ok = $operation === self::OPERATION_ACCEPT
            ? $this->tikTokShop->approveBuyerCancellation($cipher, $cancellationId)
            : $this->tikTokShop->rejectBuyerCancellation($cipher, $cancellationId);

        if (! $ok) {
            throw new \InvalidArgumentException('TikTok Shop menolak permintaan pembatalan — cek log atau Seller Center.');
        }

        $this->refreshAfterMarketplaceResponse($order);
    }

    private function refreshAfterMarketplaceResponse(MarketplaceChannelOrder $order): void
    {
        $fresh = $order->fresh();
        if ($fresh === null) {
            return;
        }

        $channel = strtolower((string) $fresh->channel);
        $orderRef = trim((string) $fresh->order_ref);

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE && $this->shopeeAdmin->isConfigured()) {
            $shopId = (int) ($fresh->shop_ref ?? 0) ?: null;
            $payload = $this->shopeeAdmin->getOrderDetail($orderRef, $shopId, 'order_status');
            $list = is_array($payload)
                ? ($payload['response']['order_list'] ?? $payload['order_list'] ?? null)
                : null;
            $status = is_array($list) && isset($list[0]) && is_array($list[0])
                ? ($list[0]['order_status'] ?? null)
                : null;
            if (is_string($status) && trim($status) !== '') {
                $fresh->order_status = trim($status);
                $fresh->saveQuietly();
            }
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $detail = $this->tikTokShop->getOrderDetail(
                $orderRef,
                shopRef: $fresh->shop_ref,
                ariaWarehouseId: (int) ($fresh->aria_warehouse_id ?? 0) ?: null,
            );
            $row = $detail !== null ? $this->tikTokShop->extractFirstOrder($detail) : null;
            if (is_array($row) && filled($row['status'] ?? null)) {
                $fresh->order_status = (string) $row['status'];
                $fresh->saveQuietly();
            }
        }

        $this->postSellFlagsRefresher->refreshOrder($fresh->fresh());
        $this->workflowResolver->refreshOrder($fresh->fresh());

        $after = $fresh->fresh();
        if ($after !== null && app(MarketplaceWebhookStatusPresenter::class)->isTerminalCancelledStatus(
            (string) $after->channel,
            (string) $after->order_status,
        )) {
            $this->onOrderCancelRelease->releaseForOrder($channel, $orderRef);
        }

        Log::info('Omnichannel buyer cancellation response applied', [
            'channel' => $channel,
            'order_ref' => $orderRef,
            'order_status' => $after?->order_status,
            'workflow_status' => $after?->workflow_status,
        ]);
    }
}