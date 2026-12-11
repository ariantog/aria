<?php

namespace App\Http\Controllers;

use App\Models\Omnichannel;
use App\Services\Shopee\ShopeeLogisticsApiToolsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class OmnichannelShopeeLogisticsApiController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless(Omnichannel::userCanTools($request->user()), 403);

        return view('omnichannel.tools-shopee-logistics-api', [
            'presetLabels' => app(ShopeeLogisticsApiToolsService::class)->presetLabels(),
            'form' => [
                'order_sn' => old('order_sn', $request->query('order_sn', '')),
                'shop_id' => old('shop_id', $request->query('shop_id', '')),
                'package_number' => old('package_number', $request->query('package_number', '')),
                'preset' => old('preset', ShopeeLogisticsApiToolsService::PRESET_GET_SHIPPING_PARAMETER),
            ],
            'result' => session('shopee_logistics_api_result'),
        ]);
    }

    public function invoke(Request $request, ShopeeLogisticsApiToolsService $tools): RedirectResponse
    {
        abort_unless(Omnichannel::userCanTools($request->user()), 403);

        $validated = $request->validate([
            'order_sn' => ['required', 'string', 'max:64'],
            'shop_id' => ['nullable', 'integer', 'min:1'],
            'package_number' => ['nullable', 'string', 'max:64'],
            'preset' => ['required', 'string', 'max:64'],
        ]);

        $shopId = isset($validated['shop_id']) ? (int) $validated['shop_id'] : null;

        $result = $tools->invoke(
            (string) $validated['preset'],
            (string) $validated['order_sn'],
            $shopId,
            $validated['package_number'] ?? null,
        );

        if (filled($result['download_token'] ?? null) && $request->user() !== null) {
            $tools->bindDownloadTokenToUser((string) $result['download_token'], (int) $request->user()->id);
        }

        return redirect()
            ->route('omnichannel.tools.shopee-logistics-api.index', array_filter([
                'order_sn' => $validated['order_sn'],
                'shop_id' => $validated['shop_id'] ?? null,
                'package_number' => $validated['package_number'] ?? null,
            ], static fn ($v) => $v !== null && $v !== ''))
            ->withInput()
            ->with('shopee_logistics_api_result', $result);
    }

    public function download(Request $request, string $token, ShopeeLogisticsApiToolsService $tools): Response
    {
        abort_unless(Omnichannel::userCanTools($request->user()), 403);

        $user = $request->user();
        if ($user === null) {
            abort(403);
        }

        $payload = $tools->consumeDownloadToken($token, (int) $user->id);
        if ($payload === null) {
            abort(404, 'Unduhan kedaluwarsa atau tidak valid.');
        }

        return response($payload['binary'], 200, [
            'Content-Type' => $payload['content_type'] ?? 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.($payload['filename'] ?? 'shopee-awb.pdf').'"',
        ]);
    }
}