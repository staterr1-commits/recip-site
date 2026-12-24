<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use Illuminate\View\View;

class CategoryController extends Controller
{
    public function index(): View
    {
        return view('taxonomy.index', [
            'title' => 'Categories',
            'intro' => 'Browse recipes by type of dish.',
            'items' => Category::withCount(['recipes' => fn ($query) => $query->visibleOnSite(PublicationPermission::SCOPE_LISTING)])->orderBy('name')->get(),
            'route' => 'categories.show',
            // Any modern recipe in listings at all: without one the index is noindex.
            'recipesListed' => Recipe::query()->visibleOnSite(PublicationPermission::SCOPE_LISTING)->exists(),
        ]);
    }

    public function show(Category $category): View
    {
        return view('taxonomy.show', [
            'title' => $category->name.' recipes',
            'term' => $category,
            'kind' => 'category',
            'backRoute' => 'categories.index',
            'backLabel' => 'All categories',
            'recipes' => $category->recipes()
                ->visibleOnSite(PublicationPermission::SCOPE_LISTING)
                ->select(['id', 'title', 'slug', 'category_id', 'cuisine_id', 'status'])
                ->with(['category:id,name,slug', 'cuisine:id,name,slug'])
                ->orderBy('title')
                ->paginate(config('macfood.per_page')),
        ]);
    }
}
