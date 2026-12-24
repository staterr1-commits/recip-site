<?php

namespace App\Http\Controllers;

use App\Models\ArchiveRecipe;
use App\Models\CatalogTheme;
use App\Models\Category;
use App\Models\Cuisine;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use App\Support\Catalog\CatalogDirectory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Sitemaps and robots.txt.
 *
 * /sitemap.xml is a sitemap index of:
 *  - sitemap-pages.xml: static pages, categories and cuisines with at least
 *    one recipe allowed in the sitemap, and the historical collections with
 *    at least one archive record allowed in the sitemap;
 *  - sitemap-recipes-{n}.xml and sitemap-archive-{n}.xml: the recipes and
 *    archive records the publication gate allows in the sitemap scope, at
 *    most macfood.sitemap_urls_per_file per file.
 *
 * Every recipe URL passes PublicationGate for the scope "sitemap" AND for
 * the scope of the page it points to ("web_page" for a record, "listing" for
 * a category, cuisine or collection page), so the sitemap never names a page
 * that would answer 404 or render empty: drafts, demo records, records with
 * rights not cleared by a person, without a granted permission or without
 * integrity "ok" are never listed. A file past the last one answers 404.
 * Archive URLs whose collection or slug the routes do not accept are left
 * out everywhere.
 */
class SeoController extends Controller
{
    private const SCOPE = PublicationPermission::SCOPE_SITEMAP;

    private const URL_PART = '/^[a-z0-9-]+$/';

    public function sitemap(): Response
    {
        $files = [route('sitemap.pages')];
        foreach (['recipes' => $this->recipeQuery(), 'archive' => $this->archiveQuery()] as $kind => $query) {
            $pages = (int) ceil($query->count() / self::perFile());
            for ($n = 1; $n <= $pages; $n++) {
                $files[] = route('sitemap.'.$kind, ['page' => $n]);
            }
        }

        return $this->xml('seo.sitemap-index', ['files' => $files]);
    }

    public function pages(): Response
    {
        $urls = collect([['loc' => route('home'), 'priority' => '1.0']]);
        // The modern-recipe indexes only once a modern recipe is listed (an empty index is noindex).
        if (self::listed(Recipe::query())->exists()) {
            $urls->push(['loc' => route('categories.index'), 'priority' => '0.8']);
            $urls->push(['loc' => route('cuisines.index'), 'priority' => '0.8']);
        }
        $urls = $urls->merge([
            ['loc' => route('about'), 'priority' => '0.3'],
            ['loc' => route('privacy'), 'priority' => '0.2'],
            ['loc' => route('terms'), 'priority' => '0.2'],
        ]);

        // Only taxonomies with at least one recipe allowed in the sitemap and in
        // listings (the taxonomy page lists the "listing" scope); lastmod is the
        // newest change of those recipes, not of the taxonomy row.
        foreach ([[Category::class, 'categories.show'], [Cuisine::class, 'cuisines.show']] as [$model, $route]) {
            $terms = $model::query()
                ->whereHas('recipes', fn (Builder $q) => self::listed($q))
                ->withMax(['recipes' => fn (Builder $q) => self::listed($q)], 'updated_at')
                ->orderBy('name')
                ->get(['id', 'slug']);
            foreach ($terms as $term) {
                $urls->push(['loc' => route($route, $term), 'lastmod' => self::date($term->recipes_max_updated_at), 'priority' => '0.7']);
            }
        }

        $collections = self::listed(ArchiveRecipe::query())
            ->select('collection')
            ->selectRaw('max(archive_recipes.updated_at) as lastmod')
            ->groupBy('collection')
            ->orderBy('collection')
            ->toBase()
            ->get()
            ->filter(fn ($row) => preg_match(self::URL_PART, (string) $row->collection) === 1);
        if ($collections->isNotEmpty()) {
            $urls->push(['loc' => route('archive-recipes.index'), 'lastmod' => self::date($collections->max('lastmod')), 'priority' => '0.8']);
            foreach ($collections as $row) {
                $urls->push(['loc' => route('archive-recipes.collection', ['collection' => $row->collection]), 'lastmod' => self::date($row->lastmod), 'priority' => '0.7']);
            }
        }

        // Cuisines and published themes: only with at least one recipe allowed
        // in the sitemap (the same rule as collections).
        $cultures = self::listed(ArchiveRecipe::query())
            ->whereNotNull('archive_recipes.culture')
            ->select('archive_recipes.culture')
            ->selectRaw('max(archive_recipes.updated_at) as lastmod')
            ->groupBy('archive_recipes.culture')
            ->orderBy('archive_recipes.culture')
            ->toBase()
            ->get()
            // Alias codes are listed under their cuisine (one URL per cuisine).
            ->groupBy(fn ($row) => CatalogDirectory::canonical((string) $row->culture))
            ->map(fn ($rows, $culture) => (object) ['culture' => $culture, 'lastmod' => $rows->max('lastmod')])
            ->filter(fn ($row) => CatalogDirectory::exists((string) $row->culture))
            ->values();
        if ($cultures->isNotEmpty()) {
            $urls->push(['loc' => route('archive-recipes.cuisines'), 'lastmod' => self::date($cultures->max('lastmod')), 'priority' => '0.7']);
            foreach ($cultures as $row) {
                $urls->push(['loc' => route('archive-recipes.cuisine', ['culture' => $row->culture]), 'lastmod' => self::date($row->lastmod), 'priority' => '0.6']);
            }
        }
        $themes = CatalogTheme::query()
            ->where('status', CatalogTheme::STATUS_PUBLISHED)
            ->whereHas('recipes', fn (Builder $q) => self::listed($q))
            ->orderBy('position')->orderBy('slug')
            ->get(['id', 'slug', 'updated_at']);
        foreach ($themes as $theme) {
            $urls->push(['loc' => $theme->url(), 'lastmod' => self::date($theme->updated_at), 'priority' => '0.6']);
        }

        return $this->xml('seo.sitemap', ['urls' => $urls]);
    }

    public function recipes(int $page): Response
    {
        $rows = $this->page($this->recipeQuery(), $page, ['id', 'slug', 'updated_at']);

        // A recipe whose stored slug gives no URL (e.g. empty) has no page: it is
        // left out, like archive records with an invalid URL part below.
        return $this->xml('seo.sitemap', ['urls' => $rows
            ->map(fn (Recipe $r) => ['loc' => $r->pageUrl(), 'lastmod' => $r->updated_at, 'priority' => '0.6'])
            ->filter(fn (array $u) => $u['loc'] !== null)
            ->values()]);
    }

    public function archiveRecipes(int $page): Response
    {
        $rows = $this->page($this->archiveQuery(), $page, ['id', 'collection', 'source_slug', 'updated_at']);

        $rows = $rows->filter(fn (ArchiveRecipe $r) => preg_match(self::URL_PART, (string) $r->getRawOriginal('collection')) === 1
            && preg_match(self::URL_PART, (string) $r->getRawOriginal('source_slug')) === 1);

        return $this->xml('seo.sitemap', ['urls' => $rows->map(fn (ArchiveRecipe $r) => [
            'loc' => $r->url(), 'lastmod' => $r->updated_at, 'priority' => '0.6',
        ])]);
    }

    public function robots(): Response
    {
        if (config('macfood.indexable') !== true) {
            return response("User-agent: *\nDisallow: /\n", 200)->header('Content-Type', 'text/plain; charset=UTF-8');
        }

        $lines = [
            'User-agent: *',
            'Disallow: /search',
            'Disallow: /contact',
            'Disallow: /admin',
            '',
            'Sitemap: '.route('sitemap'),
        ];

        return response(implode("\n", $lines)."\n", 200)->header('Content-Type', 'text/plain; charset=UTF-8');
    }

    /** Records allowed in the sitemap whose own page is visible. */
    private function recipeQuery(): Builder
    {
        return Recipe::query()->visibleOnSite(self::SCOPE)->visibleOnSite(PublicationPermission::SCOPE_WEB_PAGE);
    }

    private function archiveQuery(): Builder
    {
        return ArchiveRecipe::query()->visibleOnSite(self::SCOPE)->visibleOnSite(PublicationPermission::SCOPE_WEB_PAGE);
    }

    /** Records allowed in the sitemap that the listing pages show. */
    private static function listed(Builder $query): Builder
    {
        return $query->visibleOnSite(self::SCOPE)->visibleOnSite(PublicationPermission::SCOPE_LISTING);
    }

    /**
     * @param  list<string>  $columns
     */
    private function page(Builder $query, int $page, array $columns): Collection
    {
        $rows = $page < 1 ? collect() : $query->orderBy($query->qualifyColumn('id'))
            ->forPage($page, self::perFile())
            ->get(array_map(fn (string $c) => $query->qualifyColumn($c), $columns));
        abort_if($rows->isEmpty(), 404);

        return $rows;
    }

    private function xml(string $view, array $data): Response
    {
        return response()->view($view, $data, 200)->header('Content-Type', 'application/xml; charset=UTF-8');
    }

    private static function perFile(): int
    {
        return max(1, min(50000, (int) config('macfood.sitemap_urls_per_file', 10000)));
    }

    private static function date(mixed $value): ?Carbon
    {
        return $value === null || $value === '' ? null : Carbon::parse($value);
    }
}
