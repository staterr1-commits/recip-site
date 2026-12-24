<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Cuisine;
use App\Models\Recipe;
use App\Support\Legacy\LegacyDumpReader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ImportLegacyRecipes extends Command
{
    protected $signature = 'macfood:import-legacy {dump : Path to the legacy MariaDB .sql dump (read-only)}';

    protected $description = 'Import recipes from the legacy MacFood SQL dump without modifying the dump';

    public function handle(): int
    {
        $reader = new LegacyDumpReader($this->argument('dump'));
        $hashBefore = $reader->sha256();
        $rows = $reader->rows();
        $this->info('Rows read from dump: '.count($rows));

        DB::transaction(function () use ($rows) {
            $categories = [];
            $cuisines = [];

            foreach ($rows as $row) {
                $category = $this->lookup(Category::class, $categories, $row['category']);
                $cuisine = $this->lookup(Cuisine::class, $cuisines, $row['area']);

                $recipe = Recipe::updateOrCreate(
                    ['legacy_id' => (int) $row['id']],
                    [
                        'external_id' => $row['external_id'],
                        'source_name' => 'TheMealDB',
                        'title' => $row['title'],
                        'slug' => $this->uniqueSlug($row['title'], (int) $row['id']),
                        'category_id' => $category,
                        'cuisine_id' => $cuisine,
                        'ingredients_raw' => $row['ingredients'],
                        'instructions' => $row['instructions'],
                        'image_url' => $row['thumb'] !== '' ? $row['thumb'] : null,
                        'status' => 'draft',
                        'locale' => 'en',
                        'legacy_created_at' => $row['created_at'],
                    ],
                );

                $recipe->ingredients()->delete();
                $recipe->ingredients()->createMany(LegacyDumpReader::splitIngredients($row['ingredients']));
            }
        });

        $hashAfter = $reader->sha256();
        $this->line("Dump sha256 before: {$hashBefore}");
        $this->line("Dump sha256 after:  {$hashAfter}");
        if ($hashBefore !== $hashAfter) {
            $this->error('Dump file changed during import!');

            return self::FAILURE;
        }

        $this->info('Import finished. Recipes in database: '.Recipe::count());

        return self::SUCCESS;
    }

    /**
     * @param  class-string<Category|Cuisine>  $model
     * @param  array<string,int>  $cache
     */
    private function lookup(string $model, array &$cache, ?string $name): ?int
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }

        // A legacy country name becomes the cuisine adjective; the slug stays as before.
        $slug = Str::slug($name);
        if ($model === Cuisine::class) {
            $name = Cuisine::normalName($name);
        }

        return $cache[$name] ??= $model::firstOrCreate(['name' => $name], ['slug' => $slug])->id;
    }

    private function uniqueSlug(string $title, int $legacyId): string
    {
        $slug = Str::slug($title) ?: 'recipe';
        $taken = Recipe::where('slug', $slug)->where('legacy_id', '!=', $legacyId)->exists();

        return $taken ? "{$slug}-{$legacyId}" : $slug;
    }
}
