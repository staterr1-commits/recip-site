<?php

namespace App\Support\Catalog;

use App\Models\ArchiveRecipe;
use App\Models\PublicationPermission;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Cuisines (cultures) and regions of the historical catalog for navigation.
 * Counts are of records the publication gate shows in listings, never of
 * drafts. They are cached for a short time (counts only; listings are always
 * queried live through the gate).
 */
final class CatalogDirectory
{
    public const CACHE_SECONDS = 600;

    public const CACHE_KEY = 'catalog-directory:culture-counts';

    /** @return array<string, int> culture => visible recipes */
    public static function cultureCounts(): array
    {
        // The key follows the permission table, so a new or changed permission
        // shows at once; any other change (e.g. a record returned to draft)
        // can leave a count up to CACHE_SECONDS old. Counts only: every page
        // and list behind them is filtered by the gate on each request.
        $perm = DB::table('publication_permissions')->selectRaw('count(*) as n, max(id) as m, max(updated_at) as u')->first();
        $key = self::CACHE_KEY.':'.sha1(json_encode([$perm->n ?? 0, $perm->m ?? 0, $perm->u ?? '']));

        $raw = Cache::remember($key, self::CACHE_SECONDS, fn () => ArchiveRecipe::query()
            ->visibleOnSite(PublicationPermission::SCOPE_LISTING)
            ->whereNotNull('archive_recipes.culture')
            ->selectRaw('archive_recipes.culture as c, count(*) as n')
            ->groupBy('archive_recipes.culture')
            ->toBase()->get()
            ->mapWithKeys(fn ($r) => [(string) $r->c => (int) $r->n])->all());

        return self::foldCounts($raw);
    }

    /**
     * Counts per culture code with aliases added to their cuisine.
     *
     * @param  array<string, int>  $counts
     * @return array<string, int>
     */
    public static function foldCounts(array $counts): array
    {
        $out = [];
        foreach ($counts as $code => $n) {
            $code = self::canonical((string) $code);
            $out[$code] = ($out[$code] ?? 0) + $n;
        }
        ksort($out);

        return $out;
    }

    public static function label(string $culture): ?string
    {
        return config('archive_catalog.cultures')[$culture] ?? null;
    }

    /** The cuisine a culture code belongs to (itself unless it is an alias). */
    public static function canonical(string $culture): string
    {
        return (string) (config('archive_catalog.culture_aliases')[$culture] ?? $culture);
    }

    /** True when the code is an alias of a cuisine that has a page. */
    public static function isAlias(string $culture): bool
    {
        return self::canonical($culture) !== $culture && self::exists(self::canonical($culture));
    }

    /**
     * Every culture code a cuisine page shows: its own and its aliases.
     *
     * @return list<string>
     */
    public static function members(string $culture): array
    {
        $codes = [$culture];
        foreach ((array) config('archive_catalog.culture_aliases') as $alias => $target) {
            if ($target === $culture) {
                $codes[] = (string) $alias;
            }
        }

        return $codes;
    }

    /** URL of the cuisine page for a record's culture code, or null when there is none. */
    public static function urlFor(?string $culture): ?string
    {
        if ($culture === null || $culture === '') {
            return null;
        }
        $canonical = self::canonical($culture);

        return self::exists($canonical) ? route('archive-recipes.cuisine', ['culture' => $canonical]) : null;
    }

    public static function exists(string $culture): bool
    {
        return self::label($culture) !== null;
    }

    /**
     * Regions with their cuisines (label, url, visible count).
     *
     * @return array<string, list<object{slug: string, label: string, url: string, count: int}>>
     */
    public static function regions(): array
    {
        $counts = self::cultureCounts();
        $out = [];
        foreach (config('archive_catalog.regions', []) as $region => $cultures) {
            foreach ($cultures as $culture) {
                if (! self::exists($culture)) {
                    continue;
                }
                $out[$region][] = (object) [
                    'slug' => $culture,
                    'label' => self::label($culture),
                    'url' => route('archive-recipes.cuisine', ['culture' => $culture]),
                    'count' => $counts[$culture] ?? 0,
                ];
            }
        }

        return $out;
    }

    /** Cuisines with published recipes, most recipes first. */
    public static function popular(int $limit = 8): array
    {
        $counts = self::cultureCounts();
        arsort($counts);

        return array_slice(array_values(array_filter(array_map(fn ($c) => self::exists($c) ? (object) [
            'slug' => $c, 'label' => self::label($c), 'count' => $counts[$c],
            'url' => route('archive-recipes.cuisine', ['culture' => $c]),
        ] : null, array_keys($counts)))), 0, $limit);
    }

    /** Recipes with a known cuisine (the sum of the cuisine counts). */
    public static function totalVisible(): int
    {
        return array_sum(self::cultureCounts());
    }

    /** Cuisines that have at least one recipe a visitor can see. */
    public static function cuisinesWithRecipes(): int
    {
        return count(array_filter(self::cultureCounts(), fn (int $n, string $c) => $n > 0 && self::exists($c), ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Recipes and collections a visitor can see in listings, whether or not
     * the cuisine of a recipe is known (same cache rule as cultureCounts).
     *
     * @return array{recipes: int, collections: int}
     */
    public static function archiveTotals(): array
    {
        $perm = DB::table('publication_permissions')->selectRaw('count(*) as n, max(id) as m, max(updated_at) as u')->first();
        $key = self::CACHE_KEY.':totals:'.sha1(json_encode([$perm->n ?? 0, $perm->m ?? 0, $perm->u ?? '']));

        return Cache::remember($key, self::CACHE_SECONDS, function () {
            $rows = ArchiveRecipe::query()->visibleOnSite(PublicationPermission::SCOPE_LISTING)
                ->selectRaw('archive_recipes.collection as c, count(*) as n')
                ->groupBy('archive_recipes.collection')->toBase()->get();

            return ['recipes' => (int) $rows->sum('n'), 'collections' => $rows->count()];
        });
    }
}
