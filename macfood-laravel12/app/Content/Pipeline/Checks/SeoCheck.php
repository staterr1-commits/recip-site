<?php

namespace App\Content\Pipeline\Checks;

use App\Content\Pipeline\ContentBrief;
use App\Content\Pipeline\Generation\GeneratedDraft;
use App\Content\Pipeline\Serp\SerpProvider;
use App\Models\ArchiveRecipe;
use App\Models\RecipeEdition;
use App\Seo\Audit\TextNormalizer;

/**
 * Stage 5: duplicates and SEO. A draft is refused when another record with
 * the same normalised title has (nearly) the same ingredients and already
 * has an edition or was drafted earlier in this run; the site would then
 * carry two pages for one recipe. Title and description lengths follow the
 * meta-tag audit. SERP results are used only to flag a title that copies a
 * ranking page.
 */
final class SeoCheck
{
    /** @var array<string, list<array{id:int, words:list<string>}>> drafted in this run, by title */
    private array $runTitles = [];

    /** @var array<string, list<int>>|null normalised title => record ids, built once per run */
    private ?array $titleIndex = null;

    public function __construct(private readonly SerpProvider $serp, private readonly array $cfg) {}

    /** @return list<int> other non-duplicate records whose normalised title matches */
    private function sameTitle(string $key, int $except): array
    {
        if ($this->titleIndex === null) {
            $this->titleIndex = [];
            ArchiveRecipe::query()->whereNull('duplicate_of_id')->select(['id', 'title'])
                ->orderBy('id')->chunkById(5000, function ($rows) {
                    foreach ($rows as $row) {
                        $this->titleIndex[TextNormalizer::text($row->title)][] = (int) $row->id;
                    }
                });
        }

        return array_slice(array_values(array_diff($this->titleIndex[$key] ?? [], [$except])), 0, 200);
    }

    public function check(ContentBrief $brief, GeneratedDraft $draft): array
    {
        $problems = [];
        $warnings = [];
        $key = TextNormalizer::text($brief->title);
        $words = Text::words(implode(' ', $brief->ingredients));

        // Duplicates inside the archive: same title, near-identical ingredients.
        $twins = [];
        $ids = $this->sameTitle($key, $brief->recordId);
        $candidates = $ids === [] ? collect() : ArchiveRecipe::query()->whereKey($ids)->get(['id', 'title', 'ingredients']);
        $edited = $ids === [] ? [] : RecipeEdition::query()->whereIn('archive_recipe_id', $ids)->pluck('archive_recipe_id')->all();
        foreach ($candidates as $other) {
            $sim = Text::jaccard($words, Text::words(implode(' ', $other->ingredientLines())));
            if ($sim >= (float) $this->cfg['seo']['max_ingredient_similarity']) {
                $twins[] = ['id' => $other->id, 'similarity' => round($sim, 3), 'has_edition' => in_array($other->id, $edited, true)];
                if (in_array($other->id, $edited, true)) {
                    $problems[] = "duplicate_of_edited_record:{$other->id}";
                }
            }
        }
        foreach ($this->runTitles[$key] ?? [] as $earlier) {
            if (Text::jaccard($words, $earlier['words']) >= (float) $this->cfg['seo']['max_ingredient_similarity']) {
                $problems[] = "duplicate_of_run_draft:{$earlier['id']}";
            }
        }
        $sameTitle = $candidates->count();
        if ($sameTitle > 0) {
            $warnings[] = "title_shared_with_records:{$sameTitle}";
        }

        // Lengths (as in the meta-tag audit).
        $t = mb_strlen($draft->title);
        $d = mb_strlen($draft->metaDescription);
        $tl = $this->cfg['seo']['title_length'];
        $dl = $this->cfg['seo']['description_length'];
        if ($t < $tl['min'] || $t > $tl['max']) {
            $problems[] = "title_length:{$t}";
        }
        if ($d < $dl['min'] || $d > $dl['max']) {
            $problems[] = "description_length:{$d}";
        }
        if (! str_contains(TextNormalizer::text($draft->metaDescription), $key)) {
            $warnings[] = 'description_lacks_title_words';
        }

        // SERP: does our title copy a ranking page's title?
        $serp = $this->serp->search($key);
        $closest = 0.0;
        foreach ($serp['results'] as $r) {
            $closest = max($closest, Text::jaccard(Text::words($draft->title), Text::words($r['title'])));
        }
        if ($closest >= (float) $this->cfg['serp']['max_title_similarity']) {
            $warnings[] = sprintf('title_close_to_serp:%.2f', $closest);
        }

        if ($problems === []) {
            $this->runTitles[$key][] = ['id' => $brief->recordId, 'words' => $words];
        }

        return [
            'passed' => $problems === [], 'problems' => $problems, 'warnings' => $warnings,
            'query' => $key, 'twins' => $twins, 'serp_source' => $serp['source'],
            'serp_results' => count($serp['results']), 'serp_closest_title' => round($closest, 3),
            'serp_cost_usd' => $serp['cost_usd'],
            'title_length' => $t, 'description_length' => $d,
        ];
    }
}
