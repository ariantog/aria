<?php

namespace App\Providers;

use App\Contracts\TikTokShop\TikTokShopChatClient;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderReturn;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Transaction;
use App\Models\User;
use App\Observers\ItemPostSellFlagsObserver;
use App\Observers\MarketplaceChannelOrderObserver;
use App\Observers\MarketplaceOrderShadowPostSellFlagsObserver;
use App\Observers\MarketplaceReturnEvidenceObserver;
use App\Observers\TransactionObserver;
use App\Services\TikTokShop\LiveTikTokShopChatClient;
use App\Services\TikTokShop\MockTikTokShopChatClient;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use App\Support\PermissionTableConfig;
use App\View\Composers\AppComposer;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        require_once app_path('Support/helpers.php');

        $this->app->bind(TikTokShopChatClient::class, function ($app) {
            $driver = (string) config('tiktok_shop.driver', 'mock');

            return $driver === 'live'
                ? $app->make(LiveTikTokShopChatClient::class)
                : $app->make(MockTikTokShopChatClient::class);
        });

        $this->app->singleton(TikTokShopOpenApiService::class);
    }

    public function boot(): void
    {
        PermissionTableConfig::apply();

        $this->configureDefaults();

        Transaction::observe(TransactionObserver::class);
        MarketplaceChannelOrder::observe(MarketplaceChannelOrderObserver::class);
        Item::observe(ItemPostSellFlagsObserver::class);
        MarketplaceOrderShadow::observe(MarketplaceOrderShadowPostSellFlagsObserver::class);
        // Returns page: an order's stored tab follows the rows that decide it.
        MarketplaceOrderShadow::observe(MarketplaceReturnEvidenceObserver::class);
        MarketplaceOrderReturn::observe(MarketplaceReturnEvidenceObserver::class);
        MarketplaceWebhookEvent::observe(MarketplaceReturnEvidenceObserver::class);
        MarketplaceOnOrderReservation::observe(MarketplaceReturnEvidenceObserver::class);

        Relation::morphMap([
            (string) Addrbook::TYPE_CUSTOMER => Addrbook::class,
            (string) Addrbook::TYPE_WAREHOUSE => Addrbook::class,
            (string) Addrbook::TYPE_BANK => Addrbook::class,
            (string) Addrbook::TYPE_SUPPLIER => Addrbook::class,
            (string) Addrbook::TYPE_V_WAREHOUSE => Addrbook::class,
            (string) Addrbook::TYPE_V_ACCOUNT => Addrbook::class,
            (string) Addrbook::TYPE_RESELLER => Addrbook::class,
            (string) Addrbook::TYPE_ACCOUNT => Addrbook::class,
            (string) Addrbook::TYPE_OTHER => Addrbook::class,

            'App\Models\Addrbook' => Addrbook::class,
            'AppModelsAddrbook' => Addrbook::class,
        ]);

        Gate::before(function ($user, $ability) {
            if ($user instanceof User && User::isSuperadmin($user)) {
                return true;
            }

            return null;
        });

        RateLimiter::for('readonly-export', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Share sidebar data (user, permissions, roles, addrbook types, flash) with the Blade layout.
        View::composer('layouts.app', AppComposer::class);
    }

    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null
        );
    }
}
