<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Cuisine;
use App\Models\Recipe;
use Illuminate\Http\Request;
use Illuminate\View\View;

class RecipeController extends Controller
{
    public function home(Request $request): View
    {
        $category = $request->filled('category')
            ? Category::where('slug', $request->string('category'))->first()
            : null;
        $cuisine = $request->filled('cuisine')
            ? Cuisine::where('slug', $request->string('cuisine'))->first()
            : null;
        $q = trim((string) $request->query('q', ''));

        $recipes = $this->listing()
            ->search($q)
            ->when($category, fn ($query) => $query->where('category_id', $category->id))
            ->when($cuisine, fn ($query) => $query->where('cuisine_id', $cuisine->id))
            ->paginate(config('macfood.per_page'))
            ->withQueryString();

        return view('home', [
            'recipes' => $recipes,
            'q' => $q,
            'activeCategory' => $category,
            'activeCuisine' => $cuisine,
            'categories' => Category::orderBy('name')->get(),
            'cuisines' => Cuisine::withCount('recipes')->orderByDesc('recipes_count')->orderBy('name')->limit(12)->get(),
            'isFiltered' => $q !== '' || $category || $cuisine,
        ]);
    }

    public function search(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));

        $recipes = $q === ''
            ? null
            : $this->listing()->search($q)->paginate(config('macfood.per_page'))->withQueryString();

        return view('search', compact('q', 'recipes'));
    }

    public function show(Recipe $recipe): View
    {
        $recipe->load(['category', 'cuisine', 'ingredients']);

        $related = $this->listing()
            ->where('category_id', $recipe->category_id)
            ->whereKeyNot($recipe->getKey())
            ->limit(4)
            ->get();

        return view('recipes.show', compact('recipe', 'related'));
    }

    /**
     * Base query for recipe cards: only the columns a card needs.
     */
    private function listing()
    {
        return Recipe::query()
            ->select(['id', 'title', 'slug', 'category_id', 'cuisine_id', 'status'])
            ->with(['category:id,name,slug', 'cuisine:id,name,slug'])
            ->orderBy('title');
    }
}
