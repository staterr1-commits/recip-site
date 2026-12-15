<?php

namespace App\Http\Controllers;

use App\Models\Cuisine;
use Illuminate\View\View;

class CuisineController extends Controller
{
    public function index(): View
    {
        return view('taxonomy.index', [
            'title' => 'Cuisines',
            'intro' => 'Browse recipes by cooking tradition.',
            'items' => Cuisine::withCount(['recipes' => fn ($query) => $query->published()])->orderBy('name')->get(),
            'route' => 'cuisines.show',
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
                ->published()
                ->select(['id', 'title', 'slug', 'category_id', 'cuisine_id', 'status'])
                ->with(['category:id,name,slug', 'cuisine:id,name,slug'])
                ->orderBy('title')
                ->paginate(config('macfood.per_page')),
        ]);
    }
}
