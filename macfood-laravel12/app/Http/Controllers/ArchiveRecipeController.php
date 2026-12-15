<?php

namespace App\Http\Controllers;

use App\Models\ArchiveRecipe;
use Illuminate\View\View;

class ArchiveRecipeController extends Controller
{
    /**
     * All historical collections that have at least one published recipe.
     * Drafts are not counted, so a collection made only of drafts is not shown.
     */
    public function index(): View
    {
        // Two cheap queries instead of one slow one: the collection names come
        // from a loose scan of the (collection, source_slug) index, and naming
        // them lets the database count from the (collection, status, title)
        // index. A bare "WHERE status = 'published' GROUP BY collection" would
        // go through the status index with a temporary table (~6x slower at
        // 60,000 rows in MariaDB).
        $names = ArchiveRecipe::query()->distinct()->pluck('collection')->all();

        $collections = ($names === [] ? collect() : ArchiveRecipe::query()
            ->whereIn('collection', $names)
            ->published()
            ->select('collection')
            ->selectRaw('count(*) as recipes_count')
            ->groupBy('collection')
            ->toBase()
            ->get())
            ->filter(fn ($row) => preg_match('/^[a-z0-9-]+$/', (string) $row->collection) === 1)
            ->map(fn ($row) => (object) [
                'slug' => $row->collection,
                'label' => ArchiveRecipe::labelForCollection($row->collection),
                'count' => (int) $row->recipes_count,
                'url' => route('archive-recipes.collection', ['collection' => $row->collection]),
            ])
            ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return view('archive.index', [
            'collections' => $collections,
            'total' => (int) $collections->sum('count'),
        ]);
    }

    /**
     * One collection, paginated. A collection without published recipes (or a
     * page past the last one) answers 404, so drafts are never revealed and
     * no empty pages exist.
     */
    public function collection(string $collection): View
    {
        $recipes = ArchiveRecipe::query()
            ->published()
            ->where('collection', $collection)
            ->select(ArchiveRecipe::LISTING_COLUMNS)
            ->orderBy('title')
            ->orderBy('id')
            ->paginate(config('macfood.per_page'));

        abort_if($recipes->isEmpty(), 404);

        return view('archive.collection', [
            'collection' => $collection,
            'label' => ArchiveRecipe::labelForCollection($collection),
            'recipes' => $recipes,
        ]);
    }

    /**
     * A historical recipe page. Only published records have a page; a draft
     * answers exactly like a recipe that does not exist.
     */
    public function show(string $collection, string $slug): View
    {
        $recipe = ArchiveRecipe::query()
            ->published()
            ->where('collection', $collection)
            ->where('source_slug', $slug)
            ->firstOrFail();

        return view('archive.show', ['recipe' => $recipe]);
    }
}
