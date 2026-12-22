<?php

namespace App\Console\Commands;

use App\Models\Recipe;
use App\Support\Legacy\LegacyDumpReader;
use Illuminate\Console\Command;

class VerifyLegacyImport extends Command
{
    protected $signature = 'macfood:verify-legacy {dump : Path to the legacy MariaDB .sql dump (read-only)}';

    protected $description = 'Compare every imported recipe field-by-field with the legacy SQL dump';

    public function handle(): int
    {
        $reader = new LegacyDumpReader($this->argument('dump'));
        $rows = $reader->rows();

        $recipes = Recipe::with(['category', 'cuisine', 'ingredients'])->get()->keyBy('legacy_id');

        $checks = [
            'recipe present' => 0, 'external_id' => 0, 'title' => 0, 'category' => 0,
            'cuisine (area)' => 0, 'image_url (thumb)' => 0, 'ingredients_raw' => 0,
            'ingredient rows' => 0, 'instructions' => 0, 'created_at' => 0,
        ];
        $failures = [];
        $ingredientLinesDump = 0;
        $ingredientRowsDb = 0;
        $images = 0;

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $recipe = $recipes->get($id);
            if (! $recipe) {
                $failures[] = "legacy id {$id}: missing";

                continue;
            }
            $checks['recipe present']++;

            $expectedLines = array_values(array_filter(explode("\n", $row['ingredients']), fn ($l) => trim($l) !== ''));
            $ingredientLinesDump += count($expectedLines);
            $ingredientRowsDb += $recipe->ingredients->count();
            if ($recipe->image_url) {
                $images++;
            }

            $pairs = [
                'external_id' => [$row['external_id'], $recipe->external_id],
                'title' => [$row['title'], $recipe->title],
                'category' => [$row['category'], $recipe->category?->name],
                'cuisine (area)' => [$row['area'], $recipe->cuisine?->name],
                'image_url (thumb)' => [$row['thumb'], $recipe->image_url],
                'ingredients_raw' => [$row['ingredients'], $recipe->ingredients_raw],
                'ingredient rows' => [$expectedLines, $recipe->ingredients->pluck('raw')->all()],
                'instructions' => [$row['instructions'], $recipe->instructions],
                'created_at' => [$row['created_at'], $recipe->legacy_created_at?->format('Y-m-d H:i:s')],
            ];

            foreach ($pairs as $field => [$expected, $actual]) {
                if ($expected === $actual) {
                    $checks[$field]++;
                } else {
                    $failures[] = "legacy id {$id}: {$field} differs";
                }
            }
        }

        $total = count($rows);
        $this->table(['Check', 'Matching', 'Of'], collect($checks)->map(fn ($n, $k) => [$k, $n, $total])->values()->all());
        $this->line("Recipes in dump: {$total}; recipes in database: ".Recipe::count());
        $this->line("Ingredient lines in dump: {$ingredientLinesDump}; ingredient rows in database: {$ingredientRowsDb}");
        $this->line('Image URLs in dump: '.collect($rows)->filter(fn ($r) => $r['thumb'] !== '')->count()."; in database: {$images}");
        $this->line('Dump sha256: '.$reader->sha256());

        $extra = Recipe::whereNotIn('legacy_id', collect($rows)->pluck('id')->map(fn ($v) => (int) $v))->count();
        if ($extra > 0) {
            $failures[] = "{$extra} recipes in database not present in dump";
        }

        if ($failures !== []) {
            $this->error(count($failures).' mismatches:');
            foreach (array_slice($failures, 0, 50) as $f) {
                $this->line(" - {$f}");
            }

            return self::FAILURE;
        }

        $this->info("OK: all {$total} recipes match the dump exactly.");

        return self::SUCCESS;
    }
}
