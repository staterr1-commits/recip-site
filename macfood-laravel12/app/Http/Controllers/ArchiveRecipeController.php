<?php

namespace App\Http\Controllers;

use App\Models\ArchiveRecipe;
use App\Models\PublicationPermission;
use App\Support\Publication\PublicationGate;
use Illuminate\View\View;

class ArchiveRecipeController extends Controller
{
    /**
     * All historical collections that have at least one recipe the publication
     * gate allows in listings. Nothing else is counted, so a collection made
     * only of drafts (or of unpermitted recipes) is not shown.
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
            ->visibleOnSite(PublicationPermission::SCOPE_LISTING)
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
            ->visibleOnSite(PublicationPermission::SCOPE_LISTING)
            ->where('collection', $collection)
            ->select(array_map(fn ($c) => 'archive_recipes.'.$c, ArchiveRecipe::LISTING_COLUMNS))
            ->with('bibliographicSource')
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
     * A historical recipe page. Only records the publication gate allows have
     * a page; anything else answers exactly like a recipe that does not exist.
     */
    public function show(string $collection, string $slug, PublicationGate $gate): View
    {
        $recipe = ArchiveRecipe::query()
            ->visibleOnSite(PublicationPermission::SCOPE_WEB_PAGE)
            ->where('collection', $collection)
            ->where('source_slug', $slug)
            ->with(['bibliographicSource.contributors.person'])
            ->firstOrFail();

        // Checked again record by record (same rule as the query).
        abort_unless($gate->evaluate($recipe, PublicationPermission::SCOPE_WEB_PAGE)->allowed, 404);

        return view('archive.show', ['recipe' => $recipe]);
    }
}
