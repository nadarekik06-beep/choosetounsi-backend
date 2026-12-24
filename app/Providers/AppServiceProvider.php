<?php

namespace App\Providers;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Observers\ProductObserver;
use App\Observers\ProductVariantObserver;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use App\Models\Order;
use App\Models\SellerOrder;
use App\Observers\OrderObserver;
use App\Observers\SellerOrderObserver;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One settings snapshot per request (it memoizes the cached settings).
        $this->app->singleton(\App\Services\Ads\AdSettings::class);

        // Browsing gender: one resolver per request (it memoizes the gender option map).
        $this->app->singleton(\App\Services\Gender\GenderResolver::class);

        // Every database notification is stored in the payload contract
        // (type, category, audience, title, body, link, icon, action, data).
        $this->app->bind(
            \Illuminate\Notifications\Channels\DatabaseChannel::class,
            \App\Notifications\Channels\ContractDatabaseChannel::class,
        );

        // Intigo: real API only in live mode; fake mode never touches the network.
        $this->app->bind(\App\Services\Intigo\IntigoClient::class, fn ($app) => config('intigo.mode') === 'live'
            ? $app->make(\App\Services\Intigo\HttpIntigoClient::class)
            : $app->make(\App\Services\Intigo\FakeIntigoClient::class));
        $this->app->bind(\App\Services\Intigo\BordereauClient::class, fn ($app) => config('intigo.mode') === 'live'
            ? $app->make(\App\Services\Intigo\HttpBordereauClient::class)
            : $app->make(\App\Services\Intigo\FakeBordereauClient::class));
    }

    public function boot(): void
    {
        Schema::defaultStringLength(191);

        // INTIGO_MODE=live outside production is forced to fake (config/intigo.php): say so.
        if (config('intigo.requested_mode') === 'live' && config('intigo.mode') !== 'live') {
            \Illuminate\Support\Facades\Log::warning('INTIGO_MODE=live ignored: APP_ENV is "' . config('app.env') . '", not production. Intigo stays in fake mode.');
        }

        // Variant status drives product status — centralized here.
        ProductVariant::observe(ProductVariantObserver::class);

        // Stock alert observers — handles seller dashboard edits.
        // Checkout decrement path is handled directly in CheckoutController.
        Product::observe(ProductObserver::class);
        Product::observe(\App\Observers\OfferPriceObserver::class);
        \App\Models\ProductVariant::observe(\App\Observers\OfferPriceObserver::class);
        // Browsing gender (products.gender) follows seller / admin saves
        Product::observe(\App\Observers\ProductGenderObserver::class);
        \App\Models\ProductAttributeValue::observe(\App\Observers\ProductAttributeGenderObserver::class);
        // Mega-menu / subcategory bar caches: rebuilt right after any admin category edit
        foreach ([\App\Models\Category::class, \App\Models\Subcategory::class, \App\Models\GenderMenuGroup::class,
                  \App\Models\GenderMenuItem::class, \App\Models\SubcategoryGenderImage::class] as $model) {
            $model::saved(fn () => app(\App\Services\Gender\GenderMenu::class)->flush());
            $model::deleted(fn () => app(\App\Services\Gender\GenderMenu::class)->flush());
        }
        // Subcategory bar on category pages: product visibility / stock / images clear its cache
        Product::observe(\App\Observers\SubcategoryBarObserver::class);
        \App\Models\ProductImage::observe(\App\Observers\SubcategoryBarObserver::class);
        // Product page "similaires" / "complétez le look": cached lists cleared on relevant changes
        Product::observe(\App\Observers\RelatedProductsObserver::class);
        // Suspended seller → products hidden from the storefront; reactivated → restored
        \App\Models\User::observe(\App\Observers\SellerSuspensionObserver::class);
        Order::observe(OrderObserver::class);
        // Cancelled seller orders give their flash-sale units back
        SellerOrder::observe(SellerOrderObserver::class);
        // Sales forecasts recompute when counted sales change (confirmed, cancelled, returned)
        \App\Observers\ForecastTriggers::register();
        // Centre de profit: goal milestones follow the same counted statuses
        \App\Observers\ProfitGoalTriggers::register();

        // Search index sync: MySQL text index (search bar) and photo fingerprints (search by photo).
        foreach ([Product::class, \App\Models\ProductImage::class, \App\Models\ProductAttributeValue::class,
                  \App\Models\Category::class, \App\Models\Subcategory::class, \App\Models\User::class] as $model) {
            $model::observe(\App\Observers\SearchIndexObserver::class);
        }

        // Requests to the AI service (choosetounsi-ai-service) carry its shared secret:
        // Http::ai()->post(config('services.ai.url') . '/embed/query', ...)
        Http::macro('ai', fn () => Http::withHeaders(array_filter([
            'X-AI-Token' => config('services.ai.token'),
        ])));
    }
}