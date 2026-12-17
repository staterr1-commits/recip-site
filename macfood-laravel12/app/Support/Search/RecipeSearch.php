<?php

namespace App\Support\Search;

use App\Models\ArchiveRecipe;
use App\Models\Category;
use App\Models\Cuisine;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One search over regular recipes (recipes) and historical recipes
 * (archive_recipes), without copying either table.
 *
 * - Only records the publication gate allows in search are searched, in both
 *   tables, whatever the filters (see PublicationGate).
 * - Only recipes in the page language are searched; historical recipes only
 *   take part in their own language (English).
 * - MariaDB/MySQL with the full-text indexes of the
 *   2026_12_14_000100 migration: MATCH ... AGAINST in boolean mode.
 *   Anywhere else (SQLite in tests, or before that migration has run):
 *   the same words with LIKE, so the site keeps working.
 * - Ranking: recipes whose title contains more of the words come first,
 *   then full-text relevance. Normal pagination, no cap on results.
 */
class RecipeSearch
{
    public const TYPE_ALL = 'all';

    public const TYPE_RECIPES = 'recipes';

    public const TYPE_HISTORICAL = 'historical';

    public const TYPES = [self::TYPE_ALL, self::TYPE_RECIPES, self::TYPE_HISTORICAL];

    private const RECIPE_TEXT = ['title', 'ingredients_raw'];

    private const ARCHIVE_TEXT = ['title', 'title_original', 'body_markdown'];

    private static ?bool $fullText = null;

    /**
     * @param  array{type?: string, category?: ?Category, cuisine?: ?Cuisine, collection?: ?string}  $filters
     */
    public function search(?string $input, array $filters = [], ?string $locale = null, ?int $perPage = null, ?int $page = null): SearchResult
    {
        $locale ??= app()->getLocale();
        $perPage ??= (int) config('macfood.per_page');
        $page ??= Paginator::resolveCurrentPage();
        $terms = SearchTerms::parse($input, $locale);

        if ($terms->isEmpty()) {
            return new SearchResult($this->paginate(collect(), 0, $perPage, $page), $terms, false, 0, 0);
        }

        $prefix = false;
        [$recipes, $archive] = $this->parts($terms, $filters, $locale, false);
        [$recipeCount, $archiveCount] = $this->counts($recipes, $archive);

        if ($recipeCount + $archiveCount === 0 && $terms->hasPrefixFallback()) {
            $prefix = true;
            [$recipes, $archive] = $this->parts($terms, $filters, $locale, true);
            [$recipeCount, $archiveCount] = $this->counts($recipes, $archive);
        }

        $total = $recipeCount + $archiveCount;
        $items = $total === 0 ? collect() : $this->page($terms, $prefix, $recipes, $archive, $perPage, $page);

        return new SearchResult($this->paginate($items, $total, $perPage, $page), $terms, $prefix, $recipeCount, $archiveCount);
    }

    /**
     * Whether both full-text indexes exist (checked once per process).
     */
    public static function usesFullText(): bool
    {
        if (self::$fullText !== null) {
            return self::$fullText;
        }
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return self::$fullText = false;
        }

        $has = fn (string $table, array $columns) => collect(Schema::getIndexes($table))
            ->contains(fn (array $index) => ($index['type'] ?? null) === 'fulltext' && $index['columns'] === $columns);

        return self::$fullText = $has('recipes', self::RECIPE_TEXT) && $has('archive_recipes', self::ARCHIVE_TEXT);
    }

    public static function forgetIndexCheck(): void
    {
        self::$fullText = null;
    }

    /**
     * The WHERE part of each table, or null when a filter rules the table out.
     *
     * @return array{0: ?Builder, 1: ?Builder}
     */
    private function parts(SearchTerms $terms, array $filters, string $locale, bool $prefix): array
    {
        $type = in_array($filters['type'] ?? null, self::TYPES, true) ? $filters['type'] : self::TYPE_ALL;
        $category = $filters['category'] ?? null;
        $cuisine = $filters['cuisine'] ?? null;
        $collection = $filters['collection'] ?? null;

        $recipes = null;
        if ($type !== self::TYPE_HISTORICAL && $collection === null) {
            $recipes = Recipe::query()->visibleOnSite(PublicationPermission::SCOPE_SEARCH)->where('recipes.locale', $locale)
                ->when($category, fn (Builder $q) => $q->where('recipes.category_id', $category->id))
                ->when($cuisine, fn (Builder $q) => $q->where('recipes.cuisine_id', $cuisine->id));
            $this->matches($recipes, 'recipes', self::RECIPE_TEXT, $terms, $prefix);
        }

        $archive = null;
        if ($type !== self::TYPE_RECIPES && $category === null && $locale === ArchiveRecipe::LOCALE) {
            $collections = null;
            if ($cuisine) {
                $collections = array_keys(array_filter(
                    (array) config('macfood.archive_collection_cuisines'),
                    fn ($slug) => $slug === $cuisine->slug
                ));
            }
            if ($collection !== null) {
                $collections = $collections === null ? [$collection] : array_values(array_intersect($collections, [$collection]));
            }
            if ($collections !== []) {
                $archive = ArchiveRecipe::query()->visibleOnSite(PublicationPermission::SCOPE_SEARCH)
                    ->when($collections !== null, fn (Builder $q) => $q->whereIn('archive_recipes.collection', $collections));
                $this->matches($archive, 'archive_recipes', self::ARCHIVE_TEXT, $terms, $prefix);
            }
        }

        return [$recipes, $archive];
    }

    private function matches(Builder $query, string $table, array $columns, SearchTerms $terms, bool $prefix): void
    {
        if (self::usesFullText()) {
            $query->whereRaw($this->matchSql($table, $columns), [$terms->booleanQuery($prefix)]);

            return;
        }

        foreach ($terms->alternatives($prefix) as $forms) {
            $query->where(function (Builder $q) use ($table, $columns, $forms) {
                foreach ($forms as $form) {
                    foreach ($columns as $column) {
                        $q->orWhere("{$table}.{$column}", 'like', '%'.$form.'%');
                    }
                }
            });
        }
    }

    private function matchSql(string $table, array $columns): string
    {
        $list = implode(', ', array_map(fn ($c) => "`{$table}`.`{$c}`", $columns));

        return "MATCH({$list}) AGAINST (? IN BOOLEAN MODE)";
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function counts(?Builder $recipes, ?Builder $archive): array
    {
        return [$recipes ? (clone $recipes)->count() : 0, $archive ? (clone $archive)->count() : 0];
    }

    private function page(SearchTerms $terms, bool $prefix, ?Builder $recipes, ?Builder $archive, int $perPage, int $page): Collection
    {
        $selects = [];
        if ($recipes) {
            $selects[] = $this->rankedSelect(clone $recipes, 'recipe', 'recipes', 'recipes.title', self::RECIPE_TEXT, $terms, $prefix);
        }
        if ($archive) {
            $selects[] = $this->rankedSelect(clone $archive, 'historical', 'archive_recipes',
                self::usesFullText() ? "CONCAT_WS(' ', archive_recipes.title, archive_recipes.title_original)" : 'archive_recipes.title_original',
                self::ARCHIVE_TEXT, $terms, $prefix);
        }

        $union = array_shift($selects);
        foreach ($selects as $select) {
            $union->unionAll($select);
        }

        $rows = DB::query()->fromSub($union, 'results')
            ->orderByDesc('title_hits')->orderByDesc('score')->orderBy('type')->orderBy('id')
            ->offset(($page - 1) * $perPage)->limit($perPage)
            ->get();

        return $this->hydrate($rows);
    }

    private function rankedSelect(Builder $query, string $type, string $table, string $titleSql, array $columns, SearchTerms $terms, bool $prefix): \Illuminate\Database\Query\Builder
    {
        $hits = [];
        $bindings = [];
        foreach ($terms->alternatives($prefix) as $forms) {
            if (self::usesFullText()) {
                $quoted = implode('|', array_map(fn ($f) => preg_quote($f, '/'), $forms));
                $hits[] = "({$titleSql} REGEXP ?)";
                $bindings[] = $prefix ? '\\b('.$quoted.')' : '\\b('.$quoted.')\\b';
            } else {
                $hits[] = '(CASE WHEN '.implode(' OR ', array_fill(0, count($forms), "{$titleSql} LIKE ?")).' THEN 1 ELSE 0 END)';
                array_push($bindings, ...array_map(fn ($f) => '%'.$f.'%', $forms));
            }
        }

        $base = $query->toBase();
        $base->columns = null;
        $base->selectRaw("'{$type}' as type, {$table}.id as id, (".implode(' + ', $hits).') as title_hits', $bindings);
        if (self::usesFullText()) {
            $base->selectRaw($this->matchSql($table, $columns).' as score', [$terms->booleanQuery($prefix)]);
        } else {
            $base->selectRaw('0 as score');
        }

        return $base;
    }

    private function hydrate(Collection $rows): Collection
    {
        $ids = fn (string $type) => $rows->where('type', $type)->pluck('id')->all();

        // The gate is applied again here: a page never shows what it refuses.
        $recipes = Recipe::query()->visibleOnSite(PublicationPermission::SCOPE_SEARCH)->whereKey($ids('recipe'))
            ->select(['id', 'title', 'slug', 'category_id', 'cuisine_id', 'status', 'locale'])
            ->with(['category:id,name,slug', 'cuisine:id,name,slug'])
            ->get()->keyBy('id');
        $archive = ArchiveRecipe::query()->visibleOnSite(PublicationPermission::SCOPE_SEARCH)->whereKey($ids('historical'))
            ->select(array_map(fn ($c) => 'archive_recipes.'.$c, ArchiveRecipe::LISTING_COLUMNS))
            ->with('bibliographicSource')
            ->get()->keyBy('id');

        return $rows->map(fn ($row) => $row->type === 'recipe' ? $recipes->get($row->id) : $archive->get($row->id))
            ->filter()->values();
    }

    private function paginate(Collection $items, int $total, int $perPage, int $page): LengthAwarePaginator
    {
        return new LengthAwarePaginator($items, $total, $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => 'page',
        ]);
    }
}
