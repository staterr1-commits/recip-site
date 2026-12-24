<?php

namespace App\Seo\Search;

use App\Models\ArchiveRecipe;
use App\Models\PublicationPermission;
use App\Models\SeoSearchPerformance as P;

/**
 * Turns imported search performance into work for editors. Every rule is a
 * plain threshold, shown with its evidence; nothing is changed on the site.
 *
 *  - striking distance: a query the site already ranks for at positions 4–20
 *    with real impressions — strengthen the page that answers it;
 *  - low CTR: a page shown on page one but clicked far less than usual for
 *    its position — rewrite its title and description;
 *  - content gap: a query with impressions but no published page that
 *    matches it — publish a matching draft, or write the page.
 *
 * Each query also gets a search intent from transparent word rules.
 */
final class SearchOpportunities
{
    /**
     * Rough click-through rate by position on page one (organic, desktop and
     * mobile together). A heuristic from public industry studies, used only
     * to flag pages far below it; not a prediction.
     */
    public const EXPECTED_CTR = [1 => 0.28, 2 => 0.15, 3 => 0.10, 4 => 0.07, 5 => 0.05, 6 => 0.04, 7 => 0.03, 8 => 0.025, 9 => 0.02, 10 => 0.018];

    private const STOP = ['recipe', 'recipes', 'how', 'to', 'make', 'old', 'historical', 'history', 'the', 'a', 'an', 'of', 'with', 'for', 'and', 'easy', 'best',
        'traditional', 'homemade', 'what', 'is', 'in', 'on', 'cook', 'cooking', 'do', 'you', 'from', 'vintage', 'victorian', 'old-fashioned', 'fashioned'];

    public function __construct(private readonly array $config = []) {}

    /**
     * @return array{period: ?array{from: string, to: string}, striking: list<array>, low_ctr: list<array>, gaps: list<array>, totals: array}
     */
    public function build(int $limit = 25): array
    {
        $end = P::query()->max('period_end');
        if ($end === null) {
            return ['period' => null, 'striking' => [], 'low_ctr' => [], 'gaps' => [], 'totals' => []];
        }
        $start = P::query()->where('period_end', $end)->min('period_start');
        $rows = P::query()->where('period_end', $end)->where('period_start', $start);
        $minImpr = (int) ($this->config['min_impressions'] ?? 10);

        $queries = (clone $rows)->where('dimension', P::DIMENSION_QUERY)->where('impressions', '>=', $minImpr)->orderByDesc('impressions')->limit(2000)->get();
        $pages = (clone $rows)->where('dimension', P::DIMENSION_PAGE)->orderByDesc('impressions')->limit(2000)->get();

        $striking = $gaps = $lowCtr = [];
        foreach ($queries as $q) {
            $match = $this->match($q->item);
            $entry = [
                'query' => $q->item, 'impressions' => $q->impressions, 'clicks' => $q->clicks, 'position' => $q->position,
                'intent' => self::intent($q->item), 'published_matches' => $match['published'], 'draft_matches' => $match['drafts'],
            ];
            if ($match['published'] === []) {
                $entry['action'] = $match['drafts'] > 0
                    ? "Publish: {$match['drafts']} draft record(s) match; put them first in the next review wave."
                    : 'Write or source a page for this query (no record matches).';
                $gaps[] = $entry;
            } elseif ($q->position !== null && $q->position >= 4 && $q->position <= 20) {
                $entry['action'] = 'Strengthen the matching page: the query in its title, h1 and description; links to it from its cuisine and collection.';
                $striking[] = $entry;
            }
        }
        foreach ($pages as $p) {
            $pos = $p->position === null ? null : (int) round($p->position);
            if ($pos === null || $pos < 1 || $pos > 10 || $p->impressions < (int) ($this->config['low_ctr_min_impressions'] ?? 50) || $p->ctr === null) {
                continue;
            }
            $expected = self::EXPECTED_CTR[$pos];
            if ($p->ctr < $expected * 0.5) {
                $lowCtr[] = ['page' => $p->item, 'impressions' => $p->impressions, 'clicks' => $p->clicks, 'ctr' => $p->ctr, 'position' => $p->position,
                    'expected_ctr' => $expected, 'action' => 'Rewrite the title and meta description so the result says what the page gives (dish, era, book).'];
            }
        }

        return [
            'period' => ['from' => (string) $start, 'to' => (string) $end],
            'striking' => array_slice($striking, 0, $limit),
            'low_ctr' => array_slice($lowCtr, 0, $limit),
            'gaps' => array_slice($gaps, 0, $limit),
            'totals' => [
                'queries' => (clone $rows)->where('dimension', P::DIMENSION_QUERY)->count(),
                'pages' => (clone $rows)->where('dimension', P::DIMENSION_PAGE)->count(),
                'clicks' => (int) (clone $rows)->where('dimension', P::DIMENSION_QUERY)->sum('clicks'),
                'impressions' => (int) (clone $rows)->where('dimension', P::DIMENSION_QUERY)->sum('impressions'),
                'striking' => count($striking), 'low_ctr' => count($lowCtr), 'gaps' => count($gaps),
            ],
        ];
    }

    /** Search intent from the words of the query (transparent rules). */
    public static function intent(string $query): string
    {
        $q = ' '.mb_strtolower($query).' ';
        foreach ((array) config('archive_catalog.cultures') as $label) {
            $label = mb_strtolower((string) $label);
            if ($label !== '' && str_contains($q, ' '.$label.' ') && str_contains($q, ' recipes ')) {
                return 'hub: a cuisine page';
            }
        }

        return match (true) {
            (bool) preg_match('/\b(history|origin|origins|what is|what was|who invented|meaning)\b/u', $q) => 'informational: context and history',
            (bool) preg_match('/\b(how to|how do|how long|make|making)\b/u', $q) => 'how-to: a recipe page with clear steps',
            (bool) preg_match('/\brecipes\b/u', $q) => 'collection: a list or theme page',
            default => 'recipe: one recipe page',
        };
    }

    /** @return list<string> */
    public static function terms(string $query): array
    {
        $words = preg_split('/[^\p{L}\p{N}\'-]+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($words, fn ($w) => mb_strlen($w) >= 3 && ! in_array($w, self::STOP, true))));
    }

    /**
     * Published pages whose title holds every term of the query; drafts that do.
     *
     * @return array{published: list<array{title: string, url: string}>, drafts: int}
     */
    private function match(string $query): array
    {
        $terms = self::terms($query);
        if ($terms === []) {
            return ['published' => [], 'drafts' => 0];
        }
        $where = function ($q) use ($terms) {
            foreach ($terms as $t) {
                $q->where('archive_recipes.title', 'like', '%'.addcslashes($t, '%_\\').'%');
            }

            return $q;
        };
        $published = $where(ArchiveRecipe::query()->visibleOnSite(PublicationPermission::SCOPE_LISTING))
            ->orderBy('archive_recipes.title')->limit(3)
            ->get(['archive_recipes.id', 'archive_recipes.title', 'archive_recipes.collection', 'archive_recipes.source_slug'])
            ->map(fn (ArchiveRecipe $r) => ['title' => $r->title, 'url' => $r->url()])->all();
        $drafts = $published === [] ? $where(ArchiveRecipe::query()->where('archive_recipes.status', '<>', ArchiveRecipe::STATUS_PUBLISHED))->count() : 0;

        return ['published' => $published, 'drafts' => $drafts];
    }
}
