<?php

namespace App\Http\Controllers;

use App\Models\Cuisine;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use Illuminate\View\View;

class CuisineController extends Controller
{
    public function index(): View
    {
        return view('taxonomy.index', [
            'title' => 'Cuisines',
            'intro' => 'Browse recipes by cooking tradition.',
            'items' => Cuisine::withCount(['recipes' => fn ($query) => $query->visibleOnSite(PublicationPermission::SCOPE_LISTING)])->orderBy('name')->get(),
            'route' => 'cuisines.show',
            // Any modern recipe in listings at all: without one the index is noindex.
            'recipesListed' => Recipe::query()->visibleOnSite(PublicationPermission::SCOPE_LISTING)->exists(),
        ]);
    }

    public function show(Cuisine $cuisine): View
    {
        return view('taxonomy.show', [
            'title' => $cuisine->name.' cuisine',
            'term' => $cuisine,
            'kind' => 'cuisine',
            'backRoute' => 'cuisines.index',
            'backLabel' => 'All cuisines',
            'recipes' => $cuisine->recipes()
                ->visibleOnSite(PublicationPermission::SCOPE_LISTING)
                ->select(['id', 'title', 'slug', 'category_id', 'cuisine_id', 'status'])
                ->with(['category:id,name,slug', 'cuisine:id,name,slug'])
                ->orderBy('title')
                ->paginate(config('macfood.per_page')),
        ]);
    }
}
