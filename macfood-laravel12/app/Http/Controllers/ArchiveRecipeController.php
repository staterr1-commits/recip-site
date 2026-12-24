<?php

namespace App\Http\Controllers;

use App\Models\ArchiveRecipe;
use App\Models\CatalogTheme;
use App\Models\PublicationPermission;
use App\Support\Catalog\CatalogDirectory;
use App\Support\Catalog\CatalogFilters;
use App\Support\Catalog\GateCache;
use App\Support\Publication\PublicationGate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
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
            'themes' => CatalogTheme::query()->visible()->orderBy('position')->orderBy('title')->get(),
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
            // The collection's own name, so its title differs from the cuisine page.
            'name' => (string) (config('archive_catalog.collections.'.$collection.'.name') ?? ArchiveRecipe::labelForCollection($collection)),
            'recipes' => $recipes,
        ]);
    }

    /**
     * The public historical catalog: filter by cuisine and collection,
     * search, sort by title, paginate. Always on top of the publication gate,
     * so drafts and unpermitted records never appear. Filtered and sorted
     * views are noindex with the unfiltered catalog as canonical.
     */
    public function browse(Request $request): View
    {
        $filters = CatalogFilters::fromRequest($request, admin: false);
        $base = fn () => ArchiveRecipe::query()->visibleOnSite(PublicationPermission::SCOPE_LISTING);

        // The total and the facet counts are the same for every visitor: they
        // are cached under a fingerprint of the gate's tables (GateCache).
        $query = $filters->apply($base()->select(array_map(fn ($c) => 'archive_recipes.'.$c,
            ArchiveRecipe::LISTING_COLUMNS)));
        $total = GateCache::remember('browse-total', [$request->except('page')], fn () => (clone $query)->toBase()->getCountForPagination());
        // Only the ids of a page are cached; the rows are read again through
        // the full gate, so a shown record is always checked on this request.
        $perPage = (int) config('macfood.per_page');
        $page = max(1, (int) LengthAwarePaginator::resolveCurrentPage());
        $ids = GateCache::remember('browse-page', [$request->except('page'), $page, $perPage],
            fn () => (clone $query)->forPage($page, $perPage)->pluck('archive_recipes.id')->all());
        $rows = $ids === [] ? collect() : $base()->whereIn('archive_recipes.id', $ids)
            ->select(array_map(fn ($c) => 'archive_recipes.'.$c, ArchiveRecipe::LISTING_COLUMNS))
            ->with('bibliographicSource')->get()->sortBy(fn ($r) => array_search($r->id, $ids, true))->values();
        $recipes = (new LengthAwarePaginator($rows, $total, $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
            'pageName' => 'page',
        ]))->withQueryString();

        $facet = fn (string $column) => GateCache::remember('browse-facet', [$column], fn () => $base()->selectRaw("archive_recipes.{$column} as v, count(*) as n")
            ->groupBy("archive_recipes.{$column}")->toBase()->get()
            ->filter(fn ($r) => $r->v !== null)->mapWithKeys(fn ($r) => [(string) $r->v => (int) $r->n])->sortKeys()->all());

        return view('archive.browse', [
            'recipes' => $recipes,
            'filters' => $filters,
            'cultures' => CatalogDirectory::foldCounts($facet('culture')),
            'collections' => $facet('collection'),
            'themes' => CatalogTheme::query()->visible()->orderBy('position')->orderBy('title')->get(['id', 'slug', 'title']),
        ]);
    }

    /**
     * Cuisines of the world: every cuisine of the archive grouped by region,
     * with the number of recipes the gate shows (zero while nothing is
     * published). Always available; noindex while it lists no recipe.
     */
    public function cuisines(): View
    {
        return view('archive.cuisines', [
            'regions' => CatalogDirectory::regions(),
            'total' => CatalogDirectory::totalVisible(),
        ]);
    }

    /**
     * One cuisine: its collections and its recipes (gate applied). An
     * unknown cuisine is 404; a known one without published recipes shows an
     * empty, noindex page (no draft is revealed).
     */
    public function cuisine(Request $request, string $culture): View|RedirectResponse
    {
        // An alias code (e.g. "british") has no page of its own.
        if (CatalogDirectory::isAlias($culture)) {
            return redirect()->route('archive-recipes.cuisine', array_filter([
                'culture' => CatalogDirectory::canonical($culture), 'page' => $request->query('page'),
            ]), 301);
        }
        abort_unless(CatalogDirectory::exists($culture), 404);

        $recipes = ArchiveRecipe::query()
            ->visibleOnSite(PublicationPermission::SCOPE_LISTING)
            ->whereIn('archive_recipes.culture', CatalogDirectory::members($culture))
            ->select(array_map(fn ($c) => 'archive_recipes.'.$c, ArchiveRecipe::LISTING_COLUMNS))
            ->with('bibliographicSource')
            ->orderBy('archive_recipes.title')->orderBy('archive_recipes.id')
            ->paginate(config('macfood.per_page'));

        abort_if($recipes->isEmpty() && $recipes->currentPage() > 1, 404);

        $collections = collect(config('archive_catalog.collections'))
            ->filter(fn ($c) => ($c['culture'] ?? null) === $culture)
            ->keys()->all();

        return view('archive.cuisine', [
            'culture' => $culture,
            'label' => CatalogDirectory::label($culture),
            'recipes' => $recipes,
            'collections' => $collections,
        ]);
    }

    /**
     * A themed collection. Draft themes and themes without a visible recipe
     * answer 404; the recipes are filtered by the gate.
     */
    public function theme(CatalogTheme $theme): View
    {
        abort_unless($theme->isPublished(), 404);

        $recipes = $theme->visibleRecipes()
            ->select(array_map(fn ($c) => 'archive_recipes.'.$c, ArchiveRecipe::LISTING_COLUMNS))
            ->with('bibliographicSource')
            ->paginate(config('macfood.per_page'));

        abort_if($recipes->isEmpty(), 404);

        return view('archive.theme', ['theme' => $theme, 'recipes' => $recipes]);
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

        // Related recipes: same reviewed bibliographic source first, then the
        // same cuisine. Gate applies.
        // Candidates come first from cheap indexed lookups (same book, then
        // same cuisine, published only); the full gate then runs on these few
        // ids instead of on every record of the cuisine.
        $sourceId = (int) $recipe->bibliographic_source_id;
        $pick = fn ($q, int $n) => $q->where('status', 'published')->where('id', '<>', $recipe->id)->orderBy('title')->limit($n)->pluck('id')->all();
        $candidates = $sourceId > 0 ? $pick(ArchiveRecipe::query()->where('bibliographic_source_id', $sourceId), 48) : [];
        if (count($candidates) < 48 && $recipe->culture) {
            $candidates = array_merge($candidates, $pick(ArchiveRecipe::query()->where('culture', $recipe->culture), 48 - count($candidates)));
        }
        $related = ArchiveRecipe::query()->visibleOnSite(PublicationPermission::SCOPE_LISTING)
            ->whereIn('archive_recipes.id', $candidates === [] ? [0] : $candidates)
            ->orderByRaw('case when archive_recipes.bibliographic_source_id = ? then 0 else 1 end', [$sourceId])
            ->orderBy('archive_recipes.title')
            ->with('bibliographicSource')
            ->limit(6)
            ->get(array_map(fn ($c) => 'archive_recipes.'.$c, ArchiveRecipe::LISTING_COLUMNS));

        return view('archive.show', ['recipe' => $recipe, 'related' => $related]);
    }
}
