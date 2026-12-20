<?php

use App\Http\Controllers\ArchiveRecipeController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\CuisineController;
use App\Http\Controllers\RecipeController;
use App\Http\Controllers\SeoController;
use Illuminate\Support\Facades\Route;

Route::get('/', [RecipeController::class, 'home'])->name('home');
Route::get('/search', [RecipeController::class, 'search'])->name('search');
Route::get('/recipes/{recipe:slug}', [RecipeController::class, 'show'])->name('recipes.show');
Route::get('/historical-recipes', [ArchiveRecipeController::class, 'index'])->name('archive-recipes.index');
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
