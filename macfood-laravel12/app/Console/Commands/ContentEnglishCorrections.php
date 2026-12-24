<?php

namespace App\Console\Commands;

use App\Models\ArchiveRecipe;
use App\Models\RecipeEdition;
use App\Support\Text\PublicText;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Applies a reviewed list of English corrections (obvious OCR and
 * typesetting errors) as a new edition of each record. The archived original
 * is never changed: the page shows the edition with its notes and keeps the
 * original text one click away.
 *
 * Every correction must match the current text exactly once, or the record is
 * skipped and reported. Without --apply nothing is written (dry run). An
 * edition is a draft unless --approve is given. Re-running is safe: a record
 * whose approved edition already holds the corrected text is left alone.
 */
class ContentEnglishCorrections extends Command
{
    protected $signature = 'content:english-corrections
        {file=database/corrections/english_2026-12-23.php : reviewed corrections list}
        {--apply : write the editions (default: dry run)}
        {--approve : approve the editions (an editorial decision; nothing is published)}';

    protected $description = 'Apply reviewed English corrections as record editions (originals unchanged)';

    public function handle(): int
    {
        $path = base_path((string) $this->argument('file'));
        if (! is_file($path)) {
            $this->error("No such file: {$path}");

            return self::FAILURE;
        }
        $byRecord = [];
        foreach ((array) require $path as $c) {
            [$id, $part, $from, $to, $why] = $c;
            if (! in_array($part, ['title', 'ingredients', 'steps'], true) || $from === $to) {
                $this->error("Invalid correction for #{$id}");

                return self::FAILURE;
            }
            $byRecord[(int) $id][] = compact('part', 'from', 'to', 'why');
        }

        $done = $skipped = $same = 0;
        foreach ($byRecord as $id => $corrections) {
            $recipe = ArchiveRecipe::with('editions')->find($id);
            if ($recipe === null || $recipe->isMetadataOnly()) {
                $this->warn("#{$id}: no record with text; skipped");
                $skipped++;

                continue;
            }
            [$ingredients, $steps] = $recipe->readingLines();
            $title = $recipe->displayTitle();
            $notes = [];
            $ok = true;
            foreach ($corrections as $c) {
                $target = match ($c['part']) {
                    'title' => [$title],
                    'ingredients' => $ingredients,
                    'steps' => $steps,
                };
                $hits = array_sum(array_map(fn ($l) => substr_count($l, $c['from']), $target));
                // Already in the text the record reads now (e.g. the list title of a
                // Gutenberg record set by an earlier run): nothing to change.
                if ($hits === 0 && array_sum(array_map(fn ($l) => substr_count($l, $c['to']), $target)) === 1) {
                    $notes[] = $c['why'];

                    continue;
                }
                if ($hits !== 1) {
                    $this->warn("#{$id}: “{$c['from']}” found {$hits} times in {$c['part']}; record skipped");
                    $ok = false;
                    break;
                }
                $target = array_map(fn ($l) => str_replace($c['from'], $c['to'], $l), $target);
                match ($c['part']) {
                    'title' => $title = $target[0],
                    'ingredients' => $ingredients = $target,
                    'steps' => $steps = $target,
                };
                $notes[] = $c['why'];
            }
            if (! $ok) {
                $skipped++;

                continue;
            }
            $current = $recipe->editions->where('status', RecipeEdition::STATUS_APPROVED)->where('based_on_sha256', $recipe->record_sha256)->sortByDesc('version')->first();
            $g = $recipe->origin_type === ArchiveRecipe::ORIGIN_GUTENBERG;
            if ($current && PublicText::lines((array) $current->directions, $g) === $steps && PublicText::lines((array) $current->ingredients, $g) === $ingredients && PublicText::title($current->title) === $title) {
                $same++;
                if ($this->option('apply') && $this->option('approve')) {
                    $this->syncTitle($recipe, $title);
                }

                continue;
            }
            $note = 'Corrected obvious transcription errors: '.implode('; ', array_unique($notes)).'. Nothing else was changed.';
            $this->line("#{$id} {$title}: ".implode('; ', $notes));
            if ($this->option('apply')) {
                DB::transaction(function () use ($recipe, $title, $ingredients, $steps, $note) {
                    $edition = RecipeEdition::createFor($recipe, [
                        'title' => $title, 'ingredients' => $ingredients, 'directions' => $steps, 'editor_notes' => $note,
                    ]);
                    if ($this->option('approve')) {
                        $edition->update(['status' => RecipeEdition::STATUS_APPROVED, 'approved_at' => now()]);
                        $this->syncTitle($recipe, $title);
                    }
                });
            }
            $done++;
        }
        $mode = $this->option('apply') ? ($this->option('approve') ? 'applied and approved' : 'applied as drafts') : 'dry run';
        $this->info("{$mode}: {$done} record(s); unchanged {$same}; skipped {$skipped}");

        return $skipped > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Lists show the cleaned title column of a Gutenberg record; it follows
     * the approved title (title_original, the heading as printed, and every
     * column of the integrity hash stay as they are).
     */
    private function syncTitle(ArchiveRecipe $recipe, string $title): void
    {
        if ($recipe->origin_type === ArchiveRecipe::ORIGIN_GUTENBERG && $title !== $recipe->displayTitle()) {
            // Only this column: a model save stores a published record as a
            // draft (the model never publishes), which would take it off the site.
            DB::table('archive_recipes')->where('id', $recipe->id)->update(['title' => $title, 'updated_at' => now()]);
            $this->line("#{$recipe->id}: list title set to “{$title}”");
        }
    }
}
