<?php

namespace App\Providers;

use App\Models\ArchiveRecipe;
use App\Models\Recipe;
use App\Seo\Alt\AltQualityChecker;
use App\Seo\Alt\AltVisionProvider;
use App\Seo\Alt\NullVisionProvider;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Pagination\Paginator;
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
