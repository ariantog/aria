<?php

use App\Http\Controllers\JubelioProxyController;
use App\Http\Controllers\Mobile\MobileAddrbookController;
use App\Http\Controllers\Mobile\MobileAuthController;
use App\Http\Controllers\Mobile\MobileDashboardController;
use App\Http\Controllers\Mobile\MobileItemController;
use App\Http\Controllers\Mobile\MobileJubelioResiScanController;
use App\Http\Controllers\Mobile\MobileOmnichannelAwbScanController;
use App\Http\Controllers\Mobile\MobilePreferencesController;
use App\Http\Controllers\Mobile\MobileTransactionController;
use App\Http\Controllers\Mobile\MobileTransactionListController;
use App\Http\Controllers\Mobile\MobileTransactionReceiptController;
use App\Http\Controllers\Mobile\MobileUserController;
use App\Http\Controllers\Readonly\ReadonlyItemExportController;
use App\Http\Controllers\Readonly\ReadonlyRestockExportController;
use App\Http\Controllers\Readonly\ReadonlyShopeeOAuthController;
use App\Http\Controllers\Readonly\ReadonlyTikTokOAuthController;
use App\Http\Controllers\Readonly\ReadonlyStockExportController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth.jubelio-proxy', 'throttle.jubelio-proxy'])->group(function (): void {
    Route::post('jubelio-proxy', [JubelioProxyController::class, 'store'])
        ->name('api.jubelio-proxy.store');
    Route::get('jubelio-proxy/{api}', [JubelioProxyController::class, 'show'])
        ->where('api', '[a-z0-9._-]+')
        ->name('api.jubelio-proxy.show');
});

Route::middleware(['auth.readonly-export', 'active', 'can:export-readonly', 'enforce.readonly', 'throttle:readonly-export'])->group(function (): void {
    Route::get('readonly/items', [ReadonlyItemExportController::class, 'indexJson'])
        ->name('api.readonly.items');
    Route::get('readonly/items/{item}/cost-history', [ReadonlyItemExportController::class, 'costHistory'])
        ->whereNumber('item')
        ->name('api.readonly.items.cost-history');
    Route::get('readonly/stock', [ReadonlyStockExportController::class, 'index'])
        ->name('api.readonly.stock');
    Route::get('readonly/restock/context', [ReadonlyRestockExportController::class, 'context'])
        ->name('api.readonly.restock.context');
    Route::get('readonly/restock/insight-period', [ReadonlyRestockExportController::class, 'insightPeriod'])
        ->name('api.readonly.restock.insight-period');
    Route::get('readonly/shopee/oauth', [ReadonlyShopeeOAuthController::class, 'show'])
        ->name('api.readonly.shopee.oauth');
    Route::get('readonly/tiktok/oauth', [ReadonlyTikTokOAuthController::class, 'show'])
        ->middleware('can:api.readonly.tiktok.oauth')
        ->name('api.readonly.tiktok.oauth');
    Route::post('readonly/tiktok/oauth/exchange', [ReadonlyTikTokOAuthController::class, 'exchange'])
        ->middleware('can:api.readonly.tiktok.oauth')
        ->name('api.readonly.tiktok.oauth.exchange');
});

Route::middleware(['auth.readonly-export', 'active', 'can:restock-grok-apply', 'throttle:readonly-export', 'restock.grok.apply.enabled'])->group(function (): void {
    Route::post('readonly/restock/apply/preview', [ReadonlyRestockExportController::class, 'previewApply'])
        ->name('api.readonly.restock.apply.preview');
    Route::post('readonly/restock/apply', [ReadonlyRestockExportController::class, 'apply'])
        ->name('api.readonly.restock.apply');
});

Route::prefix('mobile/v1')->group(function (): void {
    Route::post('auth/login', [MobileAuthController::class, 'login'])
        ->middleware('throttle:login');

    Route::middleware(['auth:sanctum', 'active.api'])->group(function (): void {
        Route::post('auth/logout', [MobileAuthController::class, 'logout']);
        Route::get('me', [MobileUserController::class, 'show']);
        Route::patch('preferences/appearance', [MobilePreferencesController::class, 'updateAppearance']);
        Route::patch('preferences/pos-defaults', [MobilePreferencesController::class, 'updatePosDefaults']);

        Route::get('jubelio/resi-scan/options', [MobileJubelioResiScanController::class, 'options']);
        Route::patch('jubelio/resi-scan/defaults', [MobileJubelioResiScanController::class, 'updateDefaults']);
        Route::post('jubelio/resi-scan', [MobileJubelioResiScanController::class, 'store']);

        Route::get('omnichannel/awb-scan/options', [MobileOmnichannelAwbScanController::class, 'options']);
        Route::post('omnichannel/awb-scan', [MobileOmnichannelAwbScanController::class, 'store']);
        Route::post('omnichannel/awb-scan/mark-ready', [MobileOmnichannelAwbScanController::class, 'markReady']);

        Route::get('dashboard', [MobileDashboardController::class, 'show']);

        Route::get('items/by-code', [MobileItemController::class, 'byCode']);
        Route::get('items/by-id', [MobileItemController::class, 'byId']);
        Route::get('items/barcode-lookup', [MobileItemController::class, 'barcodeLookup']);

        Route::get('transactions', [MobileTransactionListController::class, 'index']);
        Route::get('transactions/{transaction}', [MobileTransactionListController::class, 'show'])
            ->whereNumber('transaction');
        Route::get('transactions/{transaction}/receipt', [MobileTransactionReceiptController::class, 'show'])
            ->whereNumber('transaction');

        Route::get('addrbook/{type}', [MobileAddrbookController::class, 'search'])
            ->whereIn('type', ['sell', 'move', 'buy', 'return', 'return-supplier', 'cash-in', 'cash-out', 'transfer']);

        Route::middleware(['prevent.duplicate'])->group(function (): void {
            Route::post('transactions/item', [MobileTransactionController::class, 'storeItem']);
            Route::post('transactions/cash-in', [MobileTransactionController::class, 'storeCashIn']);
            Route::post('transactions/cash-out', [MobileTransactionController::class, 'storeCashOut']);
            Route::post('transactions/transfer', [MobileTransactionController::class, 'storeTransfer']);
        });
    });
});
