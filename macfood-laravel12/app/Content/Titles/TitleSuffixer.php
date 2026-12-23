<?php

namespace App\Content\Titles;

use App\Content\Wave\WaveSelector;
use App\Models\ArchiveRecipe;
use App\Support\Archive\CatalogRecord;
use Illuminate\Support\Facades\DB;

/**
 * Gives every publishable-scope record whose title is shared with another
 * record (any source, case and punctuation ignored) a title suffix naming
 * the book; when the same title appears more than once in one book, a number
 * follows ("Common Sense in the Household#2"). The page adds the edition year
 * only when it is verified (AttributionPresenter, ArchiveRecipe::publicTitle):
 * "Apple Pie (Boston Cooking-School Cook Book, 1896)".
 *
 * Editorial only: title, title_original and every integrity column stay as
 * they are; only archive_recipes.title_suffix is written. Idempotent: the
 * suffixes are recomputed from scratch on every run.
 */
final class TitleSuffixer
{
    public const MAX_SHORT = 34;

    /** @return array{scope: int, shared: int, set: int, cleared: int, unchanged: int, numbered: int, changes: list<array>} */
    public function run(bool $write): array
    {
        $rows = DB::table('archive_recipes')->select(['id', 'title', 'title_original', 'origin_type', 'rights_group', 'source_title',
            'source_year', 'source_year_num', 'content_policy', 'exclusion_reason', 'duplicate_of_id', 'title_suffix'])->orderBy('id')->get();

        $count = [];
        foreach ($rows as $r) {
            $count[$k = self::norm(self::display($r))] = ($count[$k] ?? 0) + 1;
        }
        foreach (DB::table('recipes')->pluck('title') as $t) {
            $count[$k = self::norm((string) $t)] = ($count[$k] ?? 0) + 1;
        }

        $groups = WaveSelector::rightsGroups();
        $want = [];
        $scope = 0;
        foreach ($rows as $r) {
            if (! in_array((int) $r->rights_group, $groups, true) || $r->content_policy !== CatalogRecord::FULL_TEXT
                || $r->exclusion_reason !== null || $r->duplicate_of_id !== null) {
                $want[$r->id] = null;

                continue;
            }
            $scope++;
            $want[$r->id] = ($count[self::norm(self::display($r))] ?? 0) > 1 ? self::bookLabel((string) $r->source_title) : null;
        }

        // Same title twice in one book: number them in id order.
        $clash = [];
        foreach ($rows as $r) {
            if ($want[$r->id] !== null) {
                $clash[self::norm(self::display($r)).'|'.$want[$r->id]][] = $r->id;
            }
        }
        $numbered = 0;
        foreach ($clash as $ids) {
            if (count($ids) > 1) {
                foreach ($ids as $i => $id) {
                    $want[$id] .= '#'.($i + 1);
                    $numbered++;
                }
            }
        }

        $out = ['scope' => $scope, 'shared' => count(array_filter($want)), 'set' => 0, 'cleared' => 0, 'unchanged' => 0, 'numbered' => $numbered, 'changes' => []];
        $updates = [];
        foreach ($rows as $r) {
            $new = $want[$r->id];
            if ($new === $r->title_suffix) {
                $out['unchanged']++;

                continue;
            }
            $out[$new === null ? 'cleared' : 'set']++;
            if (count($out['changes']) < 20) {
                $out['changes'][] = ['id' => $r->id, 'title' => self::display($r), 'suffix' => $new];
            }
            $updates[$new ?? ''][] = $r->id;
        }
        if ($write) {
            DB::transaction(function () use ($updates) {
                foreach ($updates as $suffix => $ids) {
                    foreach (array_chunk($ids, 1000) as $chunk) {
                        DB::table('archive_recipes')->whereIn('id', $chunk)->update(['title_suffix' => $suffix === '' ? null : $suffix]);
                    }
                }
            });
        }

        return $out;
    }

    public static function display(object $r): string
    {
        return $r->origin_type === ArchiveRecipe::ORIGIN_GUTENBERG ? (string) ($r->title ?: $r->title_original) : (string) ($r->title_original ?: $r->title);
    }

    public static function norm(string $title): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($title)));
    }

    /** "The Boston Cooking-School Cook Book" → "Boston Cooking-School Cook Book". */
    public static function bookLabel(string $sourceTitle): string
    {
        return (string) (config('content_pipeline.titles.short_names.'.$sourceTitle) ?? self::shortTitle($sourceTitle));
    }

    public static function shortTitle(string $title): string
    {
        $t = trim((string) preg_replace('/\s+/u', ' ', $title));
        $t = (string) preg_replace('/^(the|a|an)\s+/iu', '', $t);
        $t = trim((string) preg_split('/\s*[;:(]|,\s|\s+—\s+|\s+-\s+|\.\s/u', $t)[0], ' .,');
        if (mb_strlen($t) > self::MAX_SHORT) {
            $cut = mb_substr($t, 0, self::MAX_SHORT + 1);
            $t = rtrim(mb_substr($cut, 0, (int) (mb_strrpos($cut, ' ') ?: self::MAX_SHORT)), ' ,;:-');
        }

        return $t === '' ? $title : $t;
    }
}
