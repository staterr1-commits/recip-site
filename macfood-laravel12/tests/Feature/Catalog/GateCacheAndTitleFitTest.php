<?php

namespace Tests\Feature\Catalog;

use App\Models\ArchiveRecipe;
use App\Models\PublicationPermission;
use App\Support\Catalog\GateCache;
use App\Support\Seo\TitleFit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * The browse page caches counts and page ids under a fingerprint of the
 * gate's tables: a change of a record is seen at once, and every row shown
 * is checked again by the gate. Long titles keep their year and number.
 */
class GateCacheAndTitleFitTest extends TestCase
{
    use GrantsPublication;
    use ResetsDatabase;

    private ?int $batch = null;

    private function insertRecipe(string $slug, string $title): int
    {
        $batch = $this->batch ??= DB::table('archive_import_batches')->insertGetId([
            'archive_sha256' => str_repeat('c', 64), 'source_repository' => 'test', 'source_commit' => 'test',
            'selection_version' => 'test', 'status' => 'completed', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = DB::table('archive_recipes')->insertGetId([
            'batch_id' => $batch, 'collection' => 'ye-old-american', 'source_slug' => $slug,
            'md_path' => "collections/ye-old-american/recipes/{$slug}.md", 'jsonl_line' => 1,
            'record_sha256' => hash('sha256', 'gate-cache'.$slug), 'quality_flags' => '[]', 'needs_review' => false,
            'title' => $title, 'title_original' => $title, 'body_markdown' => '',
            'ingredients' => json_encode(['an egg']), 'directions' => json_encode(['Boil it']),
            'source_author' => 'Eliza Leslie', 'source_title' => "Miss Leslie's Complete Cookery", 'source_year' => '1851',
            'source_url' => 'https://www.gutenberg.org/ebooks/60025', 'license_claimed' => 'public-domain', 'rights_group' => 1,
            'rights_basis_us' => 'US: published before 1931', 'rights_basis_eu' => 'EU: E1', 'text_layer' => 'English original',
            'editor_credit' => 'open-recipe-archive (Unlicense)', 'status' => ArchiveRecipe::STATUS_PUBLISHED,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->makeVisible(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id);

        return $id;
    }

    public function test_browse_sees_a_hidden_record_at_once_even_in_the_same_second(): void
    {
        $this->insertRecipe('gate-cache-apple', 'Gate Cache Apple Pudding');
        $pear = $this->insertRecipe('gate-cache-pear', 'Gate Cache Pear Pudding');
        DB::table('archive_recipes')->update(['updated_at' => '2026-12-23 10:00:00']);
        Once::flush();

        $this->get('/historical-recipes/browse')->assertOk()
            ->assertSee('Gate Cache Apple Pudding')->assertSee('Gate Cache Pear Pudding');
        $before = GateCache::fingerprint();

        // Same updated_at, same count, same max id: only the status changes.
        DB::table('archive_recipes')->where('id', $pear)->update(['status' => ArchiveRecipe::STATUS_DRAFT, 'updated_at' => '2026-12-23 10:00:00']);
        Once::flush();

        $this->assertNotSame($before, GateCache::fingerprint());
        $this->get('/historical-recipes/browse')->assertOk()
            ->assertSee('Gate Cache Apple Pudding')->assertDontSee('Gate Cache Pear Pudding');
    }

    public function test_cached_numbers_are_recomputed_when_the_gate_state_changes(): void
    {
        $calls = 0;
        $compute = function () use (&$calls) {
            return ++$calls;
        };
        $this->assertSame(1, GateCache::remember('t', [], $compute));
        $this->assertSame(1, GateCache::remember('t', [], $compute));

        $this->insertRecipe('gate-cache-plum', 'Gate Cache Plum Pudding');
        Once::flush();
        $this->assertSame(2, GateCache::remember('t', [], $compute));
    }

    public function test_long_titles_keep_the_year_and_number_that_tell_them_apart(): void
    {
        $one = TitleFit::fit('A White Fricandeau of Veal (English and Australian Cookery, 1864)');
        $two = TitleFit::fit('A White Fricandeau of Veal (English and Australian Cookery, 1864, no. 2)');
        $this->assertNotSame($one, $two);
        $this->assertLessThanOrEqual(65, mb_strlen($two));
        $this->assertStringEndsWith('1864, no. 2)', $two);

        $long = TitleFit::fit('To Pickle Part of a Round of Beef for Hanging Up In The Smoke House Long Time (Household Management, 1861, no. 2)');
        $this->assertLessThanOrEqual(65, mb_strlen($long));
        $this->assertStringEndsWith('(1861, no. 2)', $long);

        $this->assertSame('Short (Book, 1900)', TitleFit::fit('Short (Book, 1900)'));
        $this->assertLessThanOrEqual(65, mb_strlen(TitleFit::fit(str_repeat('Plain words without brackets ', 5))));
    }
}
