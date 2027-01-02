<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\User;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Approve or reject active marketplace buyer cancellation requests (Request Batal).
 */
class OmnichannelBuyerCancellationResponseService
{
    public const OPERATION_ACCEPT = 'ACCEPT';

    public const OPERATION_REJECT = 'REJECT';

    public function __construct(
        private MarketplaceChannelOrderBuyerCancelEvaluator $buyerCancelEvaluator,
        private OmnichannelBuyerCancelMarketplaceReconcile $buyerCancelReconcile,
        private ShopeeAdminOpenApiService $shopeeAdmin,
        private TikTokShopOpenApiService $tikTokShop,
    ) {}

    public function qualifies(MarketplaceChannelOrder $order): bool
    {
        // With a posted SELL the request still needs an answer while the parcel waits for the courier.
        if ((int) ($order->posted_transaction_id ?? 0) > 0) {
            return $this->buyerCancelEvaluator->requestOpenBeforeShipping($order);
        }

        return $this->buyerCancelEvaluator->cancelInProgressNonTerminal($order);
    }

    /**
     * @return string|null Notice when the marketplace had already closed the request, so nothing was sent.
     */
    public function accept(User $actor, MarketplaceChannelOrder $order): ?string
    {
        return $this->respond($actor, $order, self::OPERATION_ACCEPT);
    }

    /**
     * @param  string|null  $tiktokRejectReason  Reason name the user picked. Only TikTok / Tokopedia asks for one.
     * @return string|null Notice when the marketplace had already closed the request, so nothing was sent.
     *
     * @throws TikTokCancelRejectReasonRequired When TikTok offers several reasons and none was picked.
     */
    public function reject(User $actor, MarketplaceChannelOrder $order, ?string $tiktokRejectReason = null): ?string
    {
        return $this->respond($actor, $order, self::OPERATION_REJECT, $tiktokRejectReason);
    }

    private function respond(User $actor, MarketplaceChannelOrder $order, string $operation, ?string $tiktokRejectReason = null): ?string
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

        $notice = $this->alreadyClosedNotice($order);
        if ($notice !== null) {
            return $notice;
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $this->respondShopee($orderRef, $operation, $order);

            return null;
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $this->respondTikTok($order, $operation, $tiktokRejectReason);

            return null;
        }

        throw new \InvalidArgumentException('Kanal ini belum mendukung approve/tolak pembatalan dari Aria.');
    }

    /**
     * The marketplace refuses ACCEPT / REJECT once a request is closed (answered in Seller Center, or cancelled
     * by the marketplace while the push never reached Aria). Read its status first, so the order leaves
     * Request Batal instead of staying there with an error on every click.
     */
    private function alreadyClosedNotice(MarketplaceChannelOrder $order): ?string
    {
        if ($this->buyerCancelReconcile->syncOrderFromMarketplace($order, logContext: 'buyer_cancellation_precheck')) {
            return 'Order ini sudah dibatalkan di marketplace. Status di Aria sudah diperbarui ke Dibatalkan — jangan kirim paketnya.';
        }

        $current = $order->fresh() ?? $order;
        if ($this->qualifies($current)) {
            return null;
        }

        return 'Permintaan batal sudah tidak aktif di marketplace (status sekarang: '
            .trim((string) $current->order_status).'). Status order di Aria sudah diperbarui.';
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
            throw new \InvalidArgumentException($this->shopeeRefusalMessage());
        }

        $this->refreshAfterMarketplaceResponse($order);
    }

    private function shopeeRefusalMessage(): string
    {
        $context = 'handle_buyer_cancellation';
        $error = trim((string) $this->shopeeAdmin->getLastOAuthError());
        if (! str_starts_with($error, $context)) {
            return 'Shopee menolak permintaan pembatalan — cek log atau Seller Center.';
        }

        $reason = trim(str_replace('Shopee API error:', '', substr($error, strlen($context))));

        return 'Shopee menolak permintaan pembatalan — cek Seller Center. Jawaban Shopee: '.Str::limit($reason, 250);
    }

    private function respondTikTok(MarketplaceChannelOrder $order, string $operation, ?string $rejectReason): void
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

        $cancellationId = $this->tikTokShop->extractActiveCancellationId($detail, $orderRef)
            ?? $this->tikTokShop->findPendingBuyerCancellationId($cipher, $orderRef)
            ?? $this->buyerCancelReconcile->tiktokCancelIdFromWebhooks($orderRef);
        if ($cancellationId === null || $cancellationId === '') {
            throw new \InvalidArgumentException('Tidak ada cancellation_id aktif pada order TikTok.');
        }

        $ok = $operation === self::OPERATION_ACCEPT
            ? $this->tikTokShop->approveBuyerCancellation($cipher, $cancellationId)
            : $this->tikTokShop->rejectBuyerCancellation(
                $cipher,
                $cancellationId,
                $this->tiktokRejectReason($cipher, $cancellationId, $rejectReason),
            );

        if (! $ok) {
            throw new \InvalidArgumentException($this->tiktokRefusalMessage('TikTok Shop menolak jawaban dari Aria.'));
        }

        $this->refreshAfterMarketplaceResponse($order);
    }

    private function tiktokRejectReason(string $cipher, string $cancellationId, ?string $picked): string
    {
        $picked = trim((string) $picked);
        if ($picked !== '') {
            return $picked;
        }

        $reasons = $this->tikTokShop->getCancellationRejectReasons($cipher, $cancellationId);
        if ($reasons === null) {
            throw new \InvalidArgumentException($this->tiktokRefusalMessage('TikTok tidak mengirim daftar alasan penolakan.'));
        }
        if ($reasons === []) {
            throw new \InvalidArgumentException('TikTok tidak menawarkan alasan penolakan untuk permintaan ini. Jawab di Seller Center.');
        }
        if (count($reasons) === 1) {
            return $reasons[0]['name'];
        }

        throw new TikTokCancelRejectReasonRequired($reasons);
    }

    private function tiktokRefusalMessage(string $intro): string
    {
        $error = $this->tikTokShop->getLastOpenApiError();
        $reason = trim(trim((string) ($error['code'] ?? '')).' '.trim((string) ($error['message'] ?? '')));

        return $intro.' Cek Seller Center.'.($reason !== '' ? ' Jawaban TikTok: '.Str::limit($reason, 250) : '');
    }

    private function refreshAfterMarketplaceResponse(MarketplaceChannelOrder $order): void
    {
        $fresh = $order->fresh();
        if ($fresh === null) {
            return;
        }

        $this->buyerCancelReconcile->syncOrderFromMarketplace($fresh, logContext: 'buyer_cancellation_response');

        $after = $fresh->fresh();
        Log::info('Omnichannel buyer cancellation response applied', [
            'channel' => strtolower((string) $fresh->channel),
            'order_ref' => trim((string) $fresh->order_ref),
            'order_status' => $after?->order_status,
            'workflow_status' => $after?->workflow_status,
        ]);
    }
}
