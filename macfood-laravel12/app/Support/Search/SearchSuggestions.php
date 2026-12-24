<?php

namespace App\Support\Search;

use App\Models\ArchiveRecipe;
use App\Models\CatalogTheme;
use App\Support\Catalog\CatalogDirectory;

/**
 * Suggestions while typing in a search box: cuisines, published themed
 * collections and recipes. Recipes come from RecipeSearch, so only what the
 * publication gate allows in search can appear (same rule as the search
 * page). Cuisines are the public atlas; themes only when published.
 */
class SearchSuggestions
{
    public const MIN_LENGTH = 2;

    public const LIMIT_RECIPES = 5;

    public const LIMIT_PLACES = 4;

    public function __construct(private readonly RecipeSearch $search) {}

    /**
     * @return list<array{label: string, url: string, kind: string, hint: ?string}>
     */
    public function for(?string $input): array
    {
        $q = mb_strtolower(trim(mb_substr((string) $input, 0, SearchTerms::MAX_INPUT_LENGTH)));
        if (mb_strlen($q) < self::MIN_LENGTH) {
            return [];
        }

        $out = [];
        $counts = CatalogDirectory::cultureCounts();
        $cuisines = [];
        foreach ((array) config('archive_catalog.cultures') as $slug => $label) {
            $pos = mb_stripos((string) $label, $q);
            if ($pos !== false) {
                $cuisines[] = ['label' => $label, 'slug' => $slug, 'starts' => $pos === 0, 'count' => $counts[$slug] ?? 0];
            }
        }
        usort($cuisines, fn ($a, $b) => [$b['starts'], $b['count'], $a['label']] <=> [$a['starts'], $a['count'], $b['label']]);
        foreach (array_slice($cuisines, 0, self::LIMIT_PLACES) as $c) {
            $out[] = ['label' => $c['label'].' cuisine', 'url' => route('archive-recipes.cuisine', ['culture' => $c['slug']]),
                'kind' => 'cuisine', 'hint' => $c['count'] > 0 ? number_format($c['count']).' recipes' : null];
        }

        $themes = CatalogTheme::query()->visible()
            ->where('title', 'like', '%'.addcslashes($q, '%_\\').'%')
            ->orderBy('title')->limit(self::LIMIT_PLACES)->get();
        foreach ($themes as $theme) {
            $out[] = ['label' => $theme->title, 'url' => $theme->url(), 'kind' => 'collection', 'hint' => null];
        }

        if (! SearchTerms::parse($q)->isEmpty()) {
            $result = $this->search->search($q, [], null, self::LIMIT_RECIPES, 1);
            foreach ($result->results as $recipe) {
                $url = $recipe->pageUrl();
                if ($url === null) {
                    continue;
                }
                $out[] = ['label' => $recipe instanceof ArchiveRecipe ? $recipe->displayTitle() : (string) $recipe->title, 'url' => $url,
                    'kind' => $recipe instanceof ArchiveRecipe ? 'historical recipe' : 'recipe', 'hint' => null];
            }
        }

        return $out;
    }
}
