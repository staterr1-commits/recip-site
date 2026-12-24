<?php

namespace App\Seo\Audit;

use App\Models\ArchiveRecipe;
use App\Models\Category;
use App\Models\Cuisine;
use App\Models\PublicationPermission;
use App\Models\Recipe;

/**
 * The pages one run renders, with what the publication gate expects of each:
 * public pages, category / cuisine / collection listings, every record whose
 * page the gate allows, and a few records it refuses (to confirm a 404).
 */
final class PageInventory
{
    private const LISTING = PublicationPermission::SCOPE_LISTING;

    private const WEB = PublicationPermission::SCOPE_WEB_PAGE;

    private const DATA = PublicationPermission::SCOPE_STRUCTURED_DATA;

    /**
     * @return array{pages: list<PageTarget>, skipped: list<PageTarget>, hidden: list<PageTarget>, unaddressable: list<string>}
     */
    public static function build(GateSnapshot $gate, int $maxPages, int $hiddenLimit): array
    {
        $recipe = PublicationPermission::TYPE_RECIPE;
        $archive = PublicationPermission::TYPE_ARCHIVE_RECIPE;
        $archiveListed = $gate->ids($archive, self::LISTING) !== [];
        // The modern-recipe indexes are noindex until a modern recipe is listed.
        $recipesListed = $gate->ids($recipe, self::LISTING) !== [];
        $unaddressable = [];

        $pages = [
            new PageTarget(route('home'), PageTarget::KIND_STATIC, 'home', true),
            new PageTarget(route('categories.index'), PageTarget::KIND_STATIC, 'categories.index', $recipesListed),
            new PageTarget(route('cuisines.index'), PageTarget::KIND_STATIC, 'cuisines.index', $recipesListed),
            new PageTarget(route('archive-recipes.index'), PageTarget::KIND_STATIC, 'archive-recipes.index', $archiveListed),
            new PageTarget(route('about'), PageTarget::KIND_STATIC, 'about', true),
            new PageTarget(route('privacy'), PageTarget::KIND_STATIC, 'privacy', true),
            new PageTarget(route('terms'), PageTarget::KIND_STATIC, 'terms', true),
            // Disallowed in robots.txt: a crawler never reads its meta tags.
            new PageTarget(route('contact'), PageTarget::KIND_STATIC, 'contact', null),
            new PageTarget(route('search'), PageTarget::KIND_STATIC, 'search', false),
        ];

        $listedRecipes = $gate->ids($recipe, self::LISTING);
        $byCategory = $byCuisine = [];
        foreach (array_chunk($listedRecipes, 1000) as $ids) {
            foreach (Recipe::query()->whereIn('id', $ids)->get(['id', 'category_id', 'cuisine_id']) as $r) {
                if ($r->category_id !== null) {
                    $byCategory[(int) $r->category_id] = true;
                }
                if ($r->cuisine_id !== null) {
                    $byCuisine[(int) $r->cuisine_id] = true;
                }
            }
        }
        foreach (Category::query()->orderBy('id')->get(['id', 'name', 'slug']) as $category) {
            if (self::addressable($category->slug, 'category:'.$category->id, $unaddressable)) {
                $pages[] = new PageTarget(route('categories.show', $category), PageTarget::KIND_LISTING, 'category:'.$category->id, isset($byCategory[$category->id]));
            }
        }
        foreach (Cuisine::query()->orderBy('id')->get(['id', 'name', 'slug']) as $cuisine) {
            if (self::addressable($cuisine->slug, 'cuisine:'.$cuisine->id, $unaddressable)) {
                $pages[] = new PageTarget(route('cuisines.show', $cuisine), PageTarget::KIND_LISTING, 'cuisine:'.$cuisine->id, isset($byCuisine[$cuisine->id]));
            }
        }

        $listedCollections = [];
        foreach (array_chunk($gate->ids($archive, self::LISTING), 1000) as $ids) {
            foreach (ArchiveRecipe::query()->whereIn('id', $ids)->distinct()->pluck('collection') as $c) {
                $listedCollections[(string) $c] = true;
            }
        }
        foreach (ArchiveRecipe::query()->distinct()->orderBy('collection')->pluck('collection') as $collection) {
            // Like SeoController, a collection name outside /^[a-z0-9-]+$/ has no page.
            if (! self::addressable((string) $collection, 'collection:'.$collection, $unaddressable, true)) {
                continue;
            }
            $listed = isset($listedCollections[$collection]);
            // A collection without a listed record answers 404 by design.
            $pages[] = new PageTarget(route('archive-recipes.collection', ['collection' => $collection]), PageTarget::KIND_LISTING,
                'collection:'.$collection, $listed, null, ! $listed);
        }

        $visibleRecipes = $gate->ids($recipe, self::WEB);
        sort($visibleRecipes);
        foreach (array_chunk($visibleRecipes, 1000) as $ids) {
            foreach (Recipe::query()->whereIn('id', $ids)->orderBy('id')->get(['id', 'slug']) as $r) {
                if (! self::addressable($r->slug, 'recipe:'.$r->id, $unaddressable)) {
                    continue;
                }
                $pages[] = new PageTarget(route('recipes.show', $r), PageTarget::KIND_RECIPE, 'recipe:'.$r->id,
                    $gate->indexable($recipe, $r->id), $gate->allows($recipe, $r->id, self::DATA));
            }
        }
        $visibleArchive = $gate->ids($archive, self::WEB);
        sort($visibleArchive);
        foreach (array_chunk($visibleArchive, 1000) as $ids) {
            foreach (ArchiveRecipe::query()->whereIn('id', $ids)->orderBy('id')->get(['id', 'collection', 'source_slug']) as $a) {
                if (! self::addressable([$a->collection, $a->source_slug], 'archive_recipe:'.$a->id, $unaddressable, true)) {
                    continue;
                }
                $pages[] = new PageTarget($a->url(), PageTarget::KIND_ARCHIVE_RECIPE, 'archive_recipe:'.$a->id,
                    $gate->indexable($archive, $a->id), $gate->allows($archive, $a->id, self::DATA));
            }
        }

        $skipped = array_slice($pages, max(0, $maxPages));
        $pages = array_slice($pages, 0, max(0, $maxPages));

        // Records the gate refuses: their page must not exist (404).
        $hidden = [];
        $half = intdiv($hiddenLimit + 1, 2);
        $hiddenRecipes = Recipe::query()->whereNotIn('id', $visibleRecipes ?: [0])->orderBy('id')->limit($half)->get(['id', 'slug']);
        foreach ($hiddenRecipes as $r) {
            if (self::addressable($r->slug, 'recipe:'.$r->id)) {
                $hidden[] = new PageTarget(route('recipes.show', $r), PageTarget::KIND_HIDDEN, 'recipe:'.$r->id, false);
            }
        }
        $rest = max(0, $hiddenLimit - count($hidden));
        if ($rest > 0) {
            $query = ArchiveRecipe::query()->orderBy('id')->limit($rest);
            if ($visibleArchive !== [] && count($visibleArchive) <= 10000) {
                $query->whereNotIn('id', $visibleArchive);
            }
            foreach ($query->get(['id', 'collection', 'source_slug']) as $a) {
                if (! $gate->allows($archive, $a->id, self::WEB) && self::addressable([$a->collection, $a->source_slug], 'archive_recipe:'.$a->id, strict: true)) {
                    $hidden[] = new PageTarget($a->url(), PageTarget::KIND_HIDDEN, 'archive_recipe:'.$a->id, false);
                }
            }
        }

        return ['pages' => $pages, 'skipped' => $skipped, 'hidden' => $hidden, 'unaddressable' => $unaddressable];
    }

    /**
     * Whether a page URL can be built from these route parts: none may be
     * empty, and an archive part must match /^[a-z0-9-]+$/ like the sitemap
     * requires. A record that cannot be addressed is remembered, so that the
     * run reports it as not verified instead of failing.
     *
     * @param  string|list<string|null>|null  $parts
     * @param  list<string>  $unaddressable
     */
    private static function addressable(string|array|null $parts, string $key, array &$unaddressable = [], bool $strict = false): bool
    {
        foreach ((array) $parts as $part) {
            $part = (string) $part;
            if (trim($part) === '' || ($strict && preg_match('/^[a-z0-9-]+$/', $part) !== 1)) {
                $unaddressable[] = $key;

                return false;
            }
        }

        return true;
    }
}
