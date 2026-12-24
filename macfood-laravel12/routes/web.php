<?php

use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\CatalogController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\GoogleAuthController;
use App\Http\Controllers\Admin\MediaController;
use App\Http\Controllers\Admin\MessageController;
use App\Http\Controllers\Admin\SeoController as AdminSeoController;
use App\Http\Controllers\Admin\ThemeController;
use App\Http\Controllers\ArchiveRecipeController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\CuisineController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\RecipeController;
use App\Http\Controllers\SearchSuggestController;
use App\Http\Controllers\SeoController;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', [RecipeController::class, 'home'])->name('home');
Route::get('/search', [RecipeController::class, 'search'])->middleware('throttle:search')->name('search');
Route::get('/search/suggest', SearchSuggestController::class)->middleware('throttle:60,1')->name('search.suggest');
Route::get('/recipes/{recipe:slug}', [RecipeController::class, 'show'])->name('recipes.show');
Route::get('/historical-recipes', [ArchiveRecipeController::class, 'index'])->name('archive-recipes.index');
Route::get('/historical-recipes/browse', [ArchiveRecipeController::class, 'browse'])->middleware('throttle:listing')->name('archive-recipes.browse');
Route::get('/historical-recipes/cuisines', [ArchiveRecipeController::class, 'cuisines'])->name('archive-recipes.cuisines');
Route::get('/historical-recipes/cuisine/{culture}', [ArchiveRecipeController::class, 'cuisine'])
    ->where('culture', '[a-z0-9-]+')
    ->middleware('throttle:listing')
    ->name('archive-recipes.cuisine');
Route::get('/historical-recipes/themes/{theme:slug}', [ArchiveRecipeController::class, 'theme'])
    ->where('theme', '[a-z0-9-]+')
    ->name('themes.show');
Route::get('/historical-recipes/{collection}', [ArchiveRecipeController::class, 'collection'])
    ->where('collection', '[a-z0-9-]+')
    ->middleware('throttle:listing')
    ->name('archive-recipes.collection');
Route::get('/historical-recipes/{collection}/{slug}', [ArchiveRecipeController::class, 'show'])
    ->where(['collection' => '[a-z0-9-]+', 'slug' => '[a-z0-9-]+'])
    ->name('archive-recipes.show');

Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
Route::get('/categories/{category:slug}', [CategoryController::class, 'show'])->name('categories.show');

Route::get('/cuisines', [CuisineController::class, 'index'])->name('cuisines.index');
Route::get('/cuisines/{cuisine:slug}', [CuisineController::class, 'show'])->name('cuisines.show');

Route::view('/privacy-policy', 'pages.privacy')->name('privacy');
Route::view('/terms', 'pages.terms')->name('terms');
Route::view('/about', 'pages.about')->name('about');
Route::get('/contact', [ContactController::class, 'show'])->name('contact');
Route::post('/contact', [ContactController::class, 'store'])->middleware('throttle:5,1')->name('contact.store');

Route::get('/sitemap.xml', [SeoController::class, 'sitemap'])->name('sitemap');
Route::get('/sitemap-pages.xml', [SeoController::class, 'pages'])->name('sitemap.pages');
Route::get('/sitemap-recipes-{page}.xml', [SeoController::class, 'recipes'])->whereNumber('page')->name('sitemap.recipes');
Route::get('/sitemap-archive-{page}.xml', [SeoController::class, 'archiveRecipes'])->whereNumber('page')->name('sitemap.archive');
Route::get('/robots.txt', [SeoController::class, 'robots'])->name('robots');

// Readiness check for monitoring: the database answers (503 when it does
// not). No session, cookies or rate limiter (the limiter's cache lives in the
// database that is being checked); nginx lets only this host reach it. /up (Laravel)
// only shows that PHP runs.
Route::get('/health', HealthController::class)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, ValidateCsrfToken::class, AddQueuedCookiesToResponse::class, EncryptCookies::class])
    ->name('health');

// Internal admin area (noindex, admins only). Nothing here publishes.
Route::prefix('admin')->name('admin.')->group(function () {
    Route::get('/login', [AuthController::class, 'show'])->middleware('guest')->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware(['guest', 'throttle:5,1'])->name('login.attempt');
    Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');
    Route::get('/auth/google', [GoogleAuthController::class, 'redirect'])->middleware(['guest', 'throttle:10,1'])->name('google');
    Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])->middleware(['guest', 'throttle:10,1'])->name('google.callback');

    Route::middleware('admin')->group(function () {
        Route::get('/', DashboardController::class)->name('dashboard');
        Route::get('/messages', [MessageController::class, 'index'])->name('messages.index');
        Route::get('/messages/{message}', [MessageController::class, 'show'])->whereNumber('message')->name('messages.show');
        Route::post('/messages/{message}/resend', [MessageController::class, 'resend'])->whereNumber('message')->middleware('throttle:10,1')->name('messages.resend');
        Route::get('/seo', [AdminSeoController::class, 'index'])->name('seo.index');
        Route::get('/seo/findings', [AdminSeoController::class, 'issues'])->name('seo.issues');
        Route::post('/seo/recommendations/{recommendation}', [AdminSeoController::class, 'transition'])->whereNumber('recommendation')->middleware('throttle:30,1')->name('seo.recommendations.transition');
        Route::get('/catalog', [CatalogController::class, 'index'])->name('catalog.index');
        Route::get('/catalog/{recipe}', [CatalogController::class, 'show'])->whereNumber('recipe')->name('catalog.show');
        Route::get('/catalog/{recipe}/preview', [CatalogController::class, 'preview'])->whereNumber('recipe')->name('catalog.preview');
        Route::post('/catalog/{recipe}/editions', [CatalogController::class, 'storeEdition'])->whereNumber('recipe')->name('catalog.editions.store');
        Route::post('/editions/{edition}/decision', [CatalogController::class, 'decideEdition'])->whereNumber('edition')->name('editions.decide');
        Route::get('/media', [MediaController::class, 'index'])->name('media.index');
        Route::get('/media/{asset}', [MediaController::class, 'show'])->whereNumber('asset')->name('media.show');
        Route::put('/media/{asset}', [MediaController::class, 'update'])->whereNumber('asset')->name('media.update');
        Route::post('/media/{asset}/alt', [MediaController::class, 'writeAlt'])->whereNumber('asset')->name('media.alt.store');
        Route::post('/alt/{alt}/decision', [MediaController::class, 'decideAlt'])->whereNumber('alt')->name('alt.decide');
        Route::get('/themes', [ThemeController::class, 'index'])->name('themes.index');
        Route::post('/themes', [ThemeController::class, 'store'])->name('themes.store');
        Route::get('/themes/{theme}', [ThemeController::class, 'show'])->whereNumber('theme')->name('themes.show');
        Route::put('/themes/{theme}', [ThemeController::class, 'update'])->whereNumber('theme')->name('themes.update');
        Route::delete('/themes/{theme}', [ThemeController::class, 'destroy'])->whereNumber('theme')->name('themes.destroy');
        Route::post('/themes/{theme}/status', [ThemeController::class, 'status'])->whereNumber('theme')->name('themes.status');
        Route::post('/themes/{theme}/recipes', [ThemeController::class, 'addRecipes'])->whereNumber('theme')->name('themes.recipes.add');
        Route::delete('/themes/{theme}/recipes/{recipe}', [ThemeController::class, 'removeRecipe'])->whereNumber(['theme', 'recipe'])->name('themes.recipes.remove');
    });
});
