<?php

use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\CatalogController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\MediaController;
use App\Http\Controllers\Admin\ThemeController;
use App\Http\Controllers\ArchiveRecipeController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\CuisineController;
use App\Http\Controllers\RecipeController;
use App\Http\Controllers\SearchSuggestController;
use App\Http\Controllers\SeoController;
use Illuminate\Support\Facades\Route;

Route::get('/', [RecipeController::class, 'home'])->name('home');
Route::get('/search', [RecipeController::class, 'search'])->name('search');
Route::get('/search/suggest', SearchSuggestController::class)->middleware('throttle:60,1')->name('search.suggest');
Route::get('/recipes/{recipe:slug}', [RecipeController::class, 'show'])->name('recipes.show');
Route::get('/historical-recipes', [ArchiveRecipeController::class, 'index'])->name('archive-recipes.index');
Route::get('/historical-recipes/browse', [ArchiveRecipeController::class, 'browse'])->name('archive-recipes.browse');
Route::get('/historical-recipes/cuisines', [ArchiveRecipeController::class, 'cuisines'])->name('archive-recipes.cuisines');
Route::get('/historical-recipes/cuisine/{culture}', [ArchiveRecipeController::class, 'cuisine'])
    ->where('culture', '[a-z0-9-]+')
    ->name('archive-recipes.cuisine');
Route::get('/historical-recipes/themes/{theme:slug}', [ArchiveRecipeController::class, 'theme'])
    ->where('theme', '[a-z0-9-]+')
    ->name('themes.show');
Route::get('/historical-recipes/{collection}', [ArchiveRecipeController::class, 'collection'])
    ->where('collection', '[a-z0-9-]+')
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

// Internal admin area (noindex, admins only). Nothing here publishes.
Route::prefix('admin')->name('admin.')->group(function () {
    Route::get('/login', [AuthController::class, 'show'])->middleware('guest')->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware(['guest', 'throttle:5,1'])->name('login.attempt');
    Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');

    Route::middleware('admin')->group(function () {
        Route::get('/', DashboardController::class)->name('dashboard');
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
