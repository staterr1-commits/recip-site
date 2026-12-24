<?php

namespace App\Http\Controllers;

use App\Models\ArchiveRecipe;
use App\Models\CatalogTheme;
use App\Models\Category;
use App\Models\Cuisine;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use App\Support\Catalog\CatalogDirectory;
use App\Support\Search\RecipeSearch;
use Illuminate\Http\Request;
use Illuminate\View\View;

class RecipeController extends Controller
{
    public function home(Request $request, RecipeSearch $search): View
    {
        $category = $request->filled('category')
            ? Category::where('slug', $request->string('category'))->first()
            : null;
        $cuisine = $request->filled('cuisine')
            ? Cuisine::where('slug', $request->string('cuisine'))->first()
            : null;
        $q = $this->queryString($request, 'q');

        // A word typed on the home page searches regular recipes only, with
        // the same engine as the search page; without one, the catalog.
        $recipes = $q !== ''
            ? $search->search($q, ['type' => RecipeSearch::TYPE_RECIPES, 'category' => $category, 'cuisine' => $cuisine])->results->withQueryString()
            : $this->listing()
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
            'cuisines' => Cuisine::withCount(['recipes' => fn ($query) => $query->visibleOnSite(PublicationPermission::SCOPE_LISTING)])->orderByDesc('recipes_count')->orderBy('name')->limit(12)->get(),
            'isFiltered' => $q !== '' || $category || $cuisine,
            'regions' => CatalogDirectory::regions(),
            'popular' => CatalogDirectory::popular(8),
            'historicalTotal' => CatalogDirectory::archiveTotals()['recipes'],
            'collectionTotal' => CatalogDirectory::archiveTotals()['collections'],
            'cuisineTotal' => CatalogDirectory::cuisinesWithRecipes(),
            'themes' => CatalogTheme::query()->visible()->orderBy('position')->orderBy('title')->limit(5)->get(),
            'historical' => ArchiveRecipe::query()->visibleOnSite(PublicationPermission::SCOPE_LISTING)
                ->select(array_map(fn ($c) => 'archive_recipes.'.$c, ArchiveRecipe::LISTING_COLUMNS))
                ->with('bibliographicSource')->orderByDesc('archive_recipes.id')->limit(8)->get(),
        ]);
    }

    /**
     * One search over regular and historical recipes (see RecipeSearch).
     */
    public function search(Request $request, RecipeSearch $search): View
    {
        $q = $this->queryString($request, 'q');
        $type = in_array($request->query('type'), RecipeSearch::TYPES, true) ? $request->query('type') : RecipeSearch::TYPE_ALL;
        $category = ($slug = $this->queryString($request, 'category')) !== '' ? Category::where('slug', $slug)->first() : null;
        $cuisine = ($slug = $this->queryString($request, 'cuisine')) !== '' ? Cuisine::where('slug', $slug)->first() : null;
        $collections = (array) config('macfood.archive_collections');
        $collection = array_key_exists($slug = $this->queryString($request, 'collection'), $collections) ? $slug : null;

        $result = $q === '' ? null : $search->search($q, compact('type', 'category', 'cuisine', 'collection'));
        $result?->results->withQueryString();

        return view('search', [
            'q' => $q,
            'result' => $result,
            'recipes' => $result?->results,
            'type' => $type,
            'activeCategory' => $category,
            'activeCuisine' => $cuisine,
            'activeCollection' => $collection,
            'categories' => Category::orderBy('name')->get(['id', 'name', 'slug']),
            'cuisines' => Cuisine::orderBy('name')->get(['id', 'name', 'slug']),
            'collections' => collect($collections)->sort()->all(),
        ]);
    }

    /**
     * A single string query parameter ("" for a missing value or an array).
     */
    private function queryString(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? trim($value) : '';
    }

    public function show(Recipe $recipe): View
    {
        // Anything the publication gate refuses (drafts, no permission, rights
        // not cleared...) answers exactly as a missing recipe.
        abort_unless($recipe->isVisibleOnSite(PublicationPermission::SCOPE_WEB_PAGE), 404);

        $recipe->load(['category', 'cuisine', 'ingredients']);

        $related = $this->listing()
            ->where('category_id', $recipe->category_id)
            ->whereKeyNot($recipe->getKey())
            ->limit(4)
            ->get();

        return view('recipes.show', compact('recipe', 'related'));
    }

    /**
     * Base query for recipe cards: recipes the publication gate allows in
     * listings, with just the columns a card needs.
     */
    private function listing()
    {
        return Recipe::query()
            ->visibleOnSite(PublicationPermission::SCOPE_LISTING)
            ->select(['id', 'title', 'slug', 'category_id', 'cuisine_id', 'status'])
            ->with(['category:id,name,slug', 'cuisine:id,name,slug'])
            ->orderBy('title');
    }
}
