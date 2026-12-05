<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Omnichannel;
use App\Services\Marketplace\OmnichannelAwbScanService;
use App\Services\UserPreferenceService;
use App\Support\UserPreferenceRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class MobileOmnichannelAwbScanController extends Controller
{
    public function options(Request $request, OmnichannelAwbScanService $scan): JsonResponse
    {
        Gate::authorize(Omnichannel::getPermissions()['orders']);

        $user = $request->user();
        $preferences = app(UserPreferenceService::class);

        return response()->json([
            'channels' => $scan->channelOptions(),
            'warehouses' => $scan->warehouseOptions($user),
            'defaults' => [
                'warehouse_id' => (int) ($preferences->get($user, UserPreferenceRegistry::MOBILE_OMNICHANNEL_AWB_SCAN_WAREHOUSE_SLUG) ?? 0) ?: null,
            ],
        ]);
    }

    public function store(Request $request, OmnichannelAwbScanService $scan, UserPreferenceService $preferences): JsonResponse
    {
        Gate::authorize(Omnichannel::getPermissions()['orders']);

        $validated = $request->validate([
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'barcodes' => ['required', 'array', 'min:1', 'max:200'],
            'barcodes.*' => ['required', 'string', 'max:255'],
            'remember_defaults' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();

        try {
            $result = $scan->scanBarcodes(
                $user,
                (int) $validated['warehouse_id'],
                $validated['barcodes'],
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if (! empty($validated['remember_defaults'])) {
            $preferences->set(
                $user,
                UserPreferenceRegistry::MOBILE_OMNICHANNEL_AWB_SCAN_WAREHOUSE_SLUG,
                (int) $validated['warehouse_id'],
            );
        }

        $createdCount = count($result['created']);
        $updatedCount = count($result['updated']);
        $scannedCount = $createdCount + $updatedCount;
        $skippedCount = count($result['skipped']);
        $firstSkipReason = $skippedCount > 0
            ? trim((string) ($result['skipped'][0]['reason'] ?? ''))
            : '';

        if ($scannedCount > 0) {
            $message = "{$scannedCount} AWB discan.".($skippedCount > 0 ? " {$skippedCount} dilewati." : '');
            $status = $createdCount > 0 ? 201 : 200;
        } elseif ($skippedCount > 0) {
            $message = $skippedCount === 1 && $firstSkipReason !== ''
                ? $firstSkipReason
                : "Tidak ada AWB baru yang discan. {$skippedCount} dilewati.";
            $status = 200;
        } else {
            $message = 'Tidak ada AWB baru yang discan.';
            $status = 422;
        }

        return response()->json([
            'created' => $result['created'],
            'updated' => $result['updated'],
            'skipped' => $result['skipped'],
            'message' => $message,
        ], $status);
    }

    public function markReady(Request $request, OmnichannelAwbScanService $scan): JsonResponse
    {
        Gate::authorize(Omnichannel::getPermissions()['orders']);

        $validated = $request->validate([
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'order_id' => ['sometimes', 'integer', 'min:1'],
            'channel' => ['sometimes', 'string', 'max:32'],
            'order_ref' => ['sometimes', 'string', 'max:128'],
        ]);

        $orderId = isset($validated['order_id']) ? (int) $validated['order_id'] : null;
        $channel = isset($validated['channel']) ? strtolower(trim($validated['channel'])) : null;
        $orderRef = isset($validated['order_ref']) ? trim($validated['order_ref']) : null;

        if (($orderId === null || $orderId <= 0) && ($channel === null || $channel === '' || $orderRef === null || $orderRef === '')) {
            return response()->json([
                'message' => 'Kirim order_id atau pasangan channel + order_ref.',
            ], 422);
        }

        $order = $scan->findOrderForMarkReady(
            (int) $validated['warehouse_id'],
            $orderId,
            $channel,
            $orderRef,
        );

        if ($order === null) {
            return response()->json(['message' => 'Pesanan omnichannel tidak ditemukan di gudang ini.'], 404);
        }

        try {
            $scan->markScannedWithoutBarcode($request->user(), $order);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Pesanan dipindah ke Siap kirim tanpa scan barcode.',
            'order' => [
                'id' => (int) $order->id,
                'order_ref' => (string) $order->order_ref,
                'channel' => (string) $order->channel,
            ],
        ], 200);
    }
}