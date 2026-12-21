<?php

namespace App\Seo\Audit\Checks;

use App\Models\PublicationPermission;
use App\Models\SeoAuditIssue as I;
use App\Seo\Audit\AuditContext;
use App\Seo\Audit\TextNormalizer;
use Illuminate\Support\Facades\DB;

/**
 * Group 5: duplicate detection, levels L0 (stored text identical) and L1
 * (identical after normalisation). Compares the recipe text and the
 * ingredient lists of recipes and historical records. Reports only: nothing
 * is changed, hidden, blocked or deleted.
 */
final class DuplicateContentCheck implements Check
{
    public function group(): string
    {
        return I::GROUP_DUPLICATES;
    }

    public function run(AuditContext $context): void
    {
        /** @var array<string, array<string, list<string>>> $index kind => hash => members */
        $index = ['body_l0' => [], 'body_l1' => [], 'ingredients_l0' => [], 'ingredients_l1' => []];
        $records = $empty = 0;

        $ingredients = [];
        foreach (DB::table('recipe_ingredients')->select(['id', 'recipe_id', 'quantity', 'name'])->orderBy('recipe_id')->orderBy('position')->cursor() as $row) {
            $ingredients[(int) $row->recipe_id][] = trim(($row->quantity !== null && $row->quantity !== '' ? $row->quantity.' ' : '').$row->name);
        }
        foreach (DB::table('recipes')->select(['id', 'instructions'])->orderBy('id')->cursor() as $row) {
            $records++;
            $empty += $this->index($index, PublicationPermission::TYPE_RECIPE.':'.$row->id, (string) $row->instructions, $ingredients[(int) $row->id] ?? []);
        }
        unset($ingredients);

        foreach (DB::table('archive_recipes')->select(['id', 'body_markdown', 'ingredients'])->orderBy('id')->cursor() as $row) {
            $records++;
            $lines = json_decode((string) $row->ingredients, true);
            $lines = is_array($lines) ? array_map(fn ($l) => is_scalar($l) ? (string) $l : '', $lines) : [];
            $empty += $this->index($index, PublicationPermission::TYPE_ARCHIVE_RECIPE.':'.$row->id, (string) $row->body_markdown, $lines);
        }
        $context->recordsChecked = max($context->recordsChecked, $records);

        $this->report($context, $index['body_l0'], [], 'duplicate_text_exact', 'L0: identical recipe text');
        $this->report($context, $index['body_l1'], $index['body_l0'], 'duplicate_text_normalized', 'L1: recipe text identical after normalisation');
        $this->report($context, $index['ingredients_l0'], [], 'duplicate_ingredients_exact', 'L0: identical ingredient list');
        $this->report($context, $index['ingredients_l1'], $index['ingredients_l0'], 'duplicate_ingredients_normalized', 'L1: ingredient list identical after normalisation (order ignored)');

        if ($empty > 0) {
            $context->add($this->group(), 'duplicate_check_empty_text', I::INFO, 'summary', 'empty_text',
                "{$empty} records have no recipe text or no ingredients; empty values were not compared.", 'Complete or review these records.', ['records' => $empty]);
        }
        $context->add($this->group(), 'near_duplicates_not_checked', I::NOT_VERIFIED, 'summary', 'L2-L3',
            "Near-duplicates (levels L2–L3: similar but not identical text) were not checked; E1 compares {$records} records at levels L0–L1 only.",
            'Plan the similarity levels L2–L3 as a separate stage.', ['records' => $records]);
    }

    /**
     * @param  array<string, array<string, list<string>>>  $index
     * @param  list<string>  $lines
     * @return int 1 when a text or ingredient list was empty
     */
    private function index(array &$index, string $member, string $body, array $lines): int
    {
        $empty = 0;
        if (trim($body) !== '') {
            $index['body_l0'][hash('sha256', $body)][] = $member;
            $normalized = TextNormalizer::text($body);
            if ($normalized !== '') {
                $index['body_l1'][hash('sha256', $normalized)][] = $member;
            }
        } else {
            $empty = 1;
        }

        $raw = implode("\n", $lines);
        if (trim($raw) !== '') {
            $index['ingredients_l0'][hash('sha256', $raw)][] = $member;
            $normalized = TextNormalizer::ingredients($lines);
            if ($normalized !== '') {
                $index['ingredients_l1'][hash('sha256', $normalized)][] = $member;
            }
        } else {
            $empty = 1;
        }

        return $empty;
    }

    /**
     * One issue per group of two or more records. An L1 group with exactly
     * the members of an L0 group is not reported again.
     *
     * @param  array<string, list<string>>  $groups
     * @param  array<string, list<string>>  $exact
     */
    private function report(AuditContext $context, array $groups, array $exact, string $code, string $label): void
    {
        $known = [];
        foreach ($exact as $members) {
            if (count($members) > 1) {
                $known[implode(',', $members)] = true;
            }
        }
        foreach ($groups as $hash => $members) {
            if (count($members) < 2 || isset($known[implode(',', $members)])) {
                continue;
            }
            $public = array_values(array_filter($members, fn (string $m) => $this->isPublic($context, $m)));
            $severity = count($public) > 1 ? I::WARNING : I::INFO;
            $context->add($this->group(), $code, $severity, 'entity', $members[0],
                "{$label}: ".count($members).' records ('.count($public).' with a public page).',
                count($public) > 1
                    ? 'Duplicate public pages compete in search: decide editorially which page stays and point the others to it.'
                    : 'Review editorially before any of these records is published; nothing was changed by the audit.',
                ['hash' => $hash, 'records' => count($members), 'public' => $public, 'members' => array_slice($members, 0, 50)]);
        }
    }

    private function isPublic(AuditContext $context, string $member): bool
    {
        [$type, $id] = explode(':', $member, 2);

        return $context->gate->allows($type, (int) $id, PublicationPermission::SCOPE_WEB_PAGE);
    }
}
