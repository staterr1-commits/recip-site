<?php

namespace App\Providers;

use App\Models\ArchiveRecipe;
use App\Models\Recipe;
use App\Seo\Alt\AltQualityChecker;
use App\Seo\Alt\AltVisionProvider;
use App\Seo\Alt\NullVisionProvider;
use App\Seo\Audit\LocalHttpClient;
use App\Support\Http\HostGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(AltVisionProvider::class, function () {
            return match (config('seo_ai.alt.provider')) {
                default => new NullVisionProvider,
            };
        });
        $this->app->bind(AltQualityChecker::class, fn () => AltQualityChecker::fromConfig());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Outside local development and tests every URL is built from APP_URL,
        // never from the request's Host header (audit P-2).
        if (! $this->app->environment(['local', 'testing'])) {
            HostGuard::pinRootUrl();
        }

        // The SEO auditor renders pages in-process (no network); it is not a visitor.
        $internal = fn (Request $request) => $request->attributes->get(LocalHttpClient::INTERNAL_ATTRIBUTE) === true;
        RateLimiter::for('search', fn (Request $request) => $internal($request) ? Limit::none()
            : Limit::perMinute(max(1, (int) config('macfood.rate_limits.search')))->by($request->ip()));
        RateLimiter::for('listing', fn (Request $request) => $internal($request) ? Limit::none()
            : Limit::perMinute(max(1, (int) config('macfood.rate_limits.listing')))->by($request->ip()));

        Paginator::defaultView('pagination.mf');
        Paginator::defaultSimpleView('pagination.mf');

        // Short, stable names for polymorphic links (media attachments): the
        // same names publication_permissions uses.
        Relation::morphMap([
            'recipe' => Recipe::class,
            'archive_recipe' => ArchiveRecipe::class,
        ]);
    }
}
