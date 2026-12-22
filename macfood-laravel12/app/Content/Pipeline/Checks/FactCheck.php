<?php

namespace App\Content\Pipeline\Checks;

use App\Content\Pipeline\ContentBrief;
use App\Content\Pipeline\Generation\GeneratedDraft;
use App\Models\ArchiveRecipe;

/**
 * Stage 4: does the draft say only what the source says, and is the source
 * still the one the brief was made from? Rule-based and deterministic; the
 * AI reviewer's list is added as a second, independent opinion.
 */
final class FactCheck
{
    private const UNIT_WORDS = ['minute', 'minutes', 'hour', 'hours', 'degree', 'degrees', '°', 'fahrenheit', 'celsius', 'gas mark', 'serves', 'servings', 'calories'];

    /**
     * @param  list<string>  $reviewerUnsupported
     * @return array{passed: bool, problems: list<string>, warnings: list<string>, provenance: array}
     */
    public function check(ContentBrief $brief, GeneratedDraft $draft, ArchiveRecipe $fresh, array $reviewerUnsupported, array $allowedRightsGroups): array
    {
        $problems = [];
        $warnings = [];

        // Provenance: the record is unchanged since the brief, still cleared
        // for rights, and its source fields are filled.
        if ($fresh->record_sha256 !== $brief->basedOnSha256) {
            $problems[] = 'source_changed_since_brief';
        }
        if (! in_array((int) $fresh->rights_group, $allowedRightsGroups, true) || $fresh->isMetadataOnly()) {
            $problems[] = 'source_rights_not_cleared';
        }
        $provenance = [
            'archive_recipe_id' => $fresh->id,
            'record_sha256' => $fresh->record_sha256,
            'collection' => $fresh->collection,
            'source_title' => $fresh->source_title,
            'source_year' => $fresh->source_year,
            'source_url' => $fresh->source_url,
            'license_claimed' => $fresh->license_claimed,
            'rights_group' => (int) $fresh->rights_group,
            'rights_basis_us' => $fresh->rights_basis_us,
            'rights_basis_eu' => $fresh->rights_basis_eu,
            'text_layer' => $fresh->text_layer,
            'bibliographic_source_id' => $fresh->bibliographic_source_id,
        ];
        foreach (['source_title', 'source_url', 'license_claimed', 'rights_basis_us', 'rights_basis_eu'] as $field) {
            if (trim((string) $fresh->{$field}) === '') {
                $problems[] = "provenance_missing_{$field}";
            }
        }
        if ($fresh->bibliographic_source_id === null) {
            $warnings[] = 'no_bibliographic_source_record';
        }

        // Ingredients: same number, same order, each line still the same line.
        if (count($draft->ingredients) !== count($brief->ingredients)) {
            $problems[] = sprintf('ingredient_count_changed:%d->%d', count($brief->ingredients), count($draft->ingredients));
        }
        foreach ($brief->ingredients as $i => $source) {
            $edited = $draft->ingredients[$i] ?? '';
            if (Text::jaccard(Text::words($source), Text::words($edited)) < 0.6) {
                $problems[] = 'ingredient_changed:'.($i + 1);
            }
        }

        // Steps: everything the source says is still there, nothing much new.
        $src = Text::words(implode(' ', $brief->steps));
        $out = Text::words(implode(' ', $draft->steps));
        $coverage = $src === [] ? 1.0 : count(array_intersect(array_unique($src), $out)) / count(array_unique($src));
        $added = array_values(array_diff(array_unique($out), $src));
        if ($coverage < 0.9) {
            $problems[] = sprintf('steps_lost_content:%.2f', $coverage);
        }
        if (count($added) > max(3, (int) ceil(0.15 * count(array_unique($src))))) {
            $problems[] = 'steps_added_content:'.implode(',', array_slice($added, 0, 6));
        }

        // Numbers, times, temperatures and forbidden facts.
        $sourceText = implode("\n", [$brief->title, ...$brief->ingredients, ...$brief->steps]);
        $allowed = array_merge(Text::numbers($sourceText), [(string) count($brief->ingredients), (string) count($brief->steps)]);
        foreach (Text::numbers($draft->fullText()) as $n) {
            if (! in_array($n, $allowed, true)) {
                $problems[] = "number_not_in_source:{$n}";
            }
        }
        $lowerSource = mb_strtolower($sourceText);
        $lowerDraft = mb_strtolower($draft->fullText());
        foreach (self::UNIT_WORDS as $unit) {
            if (preg_match('/(^|\W)'.preg_quote($unit, '/').'(\W|$)/u', $lowerDraft) && ! str_contains($lowerSource, $unit)) {
                $problems[] = "unit_not_in_source:{$unit}";
            }
        }
        foreach ($brief->forbidden as $fact) {
            if ($fact !== '' && str_contains($lowerDraft, mb_strtolower($fact))) {
                $problems[] = 'names_unverified_fact:'.$fact;
            }
        }

        foreach ($reviewerUnsupported as $claim) {
            $problems[] = 'reviewer:'.mb_substr($claim, 0, 120);
        }

        return ['passed' => $problems === [], 'problems' => array_values(array_unique($problems)), 'warnings' => $warnings, 'provenance' => $provenance, 'step_coverage' => round($coverage, 3)];
    }
}
