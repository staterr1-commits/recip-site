<?php

namespace Tests\Concerns;

use App\Models\ArchiveRecipe;
use Illuminate\Support\Facades\DB;

/**
 * Archive rows inserted with the query builder (the model never publishes).
 */
trait MakesArchiveRecords
{
    private ?int $archiveBatchId = null;

    protected function archiveBatch(): int
    {
        return $this->archiveBatchId ??= DB::table('archive_import_batches')->insertGetId([
            'archive_sha256' => str_repeat('e', 64), 'source_repository' => 'test', 'source_commit' => 'test',
            'selection_version' => 'test', 'status' => 'completed', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function insertArchive(array $overrides = []): int
    {
        $collection = $overrides['collection'] ?? 'victorian-britain';
        $slug = $overrides['source_slug'] ?? 'a-test-pudding';

        return DB::table('archive_recipes')->insertGetId(array_merge([
            'batch_id' => $this->archiveBatch(),
            'collection' => $collection,
            'source_slug' => $slug,
            'md_path' => "collections/{$collection}/recipes/{$slug}.md",
            'jsonl_line' => 1,
            'record_sha256' => hash('sha256', $collection.$slug),
            'quality_flags' => '[]',
            'needs_review' => false,
            'title' => 'A Test Pudding',
            'title_original' => 'A Test Pudding',
            'body_markdown' => "## Ingredients\n\n- suet\n\n## Directions\n\n1. Boil it.",
            'ingredients' => json_encode(['suet', 'flour']),
            'directions' => json_encode(['Boil it']),
            'source_author' => 'Legacy Author Name',
            'source_title' => 'The Book of Household Management',
            'source_year' => '1861',
            'source_url' => 'https://www.gutenberg.org/ebooks/10136',
            'license_claimed' => 'public-domain',
            'rights_group' => 1,
            'rights_basis_us' => 'US: published before 1931 (source_year from archive data; scan not verified online)',
            'rights_basis_eu' => 'EU: E2, author died 1865 (reference date, not verified online)',
            'text_layer' => 'English original; restructured by open-recipe-archive',
            'editor_credit' => 'open-recipe-archive (Unlicense)',
            'status' => ArchiveRecipe::STATUS_PUBLISHED,
            'created_at' => '2026-12-13 10:00:00',
            'updated_at' => '2026-12-13 10:00:00',
        ], $overrides));
    }
}
