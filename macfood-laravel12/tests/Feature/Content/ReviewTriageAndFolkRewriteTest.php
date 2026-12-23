<?php

namespace Tests\Feature\Content;

use App\Console\Commands\ContentReviewSheetCommand;
use App\Content\Folk\MockFolkRewriter;
use App\Content\Folk\TextSimilarity;
use App\Support\Gutenberg\GutenbergRecord;
use App\Support\Owner\DecisionFiles;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

class ReviewTriageAndFolkRewriteTest extends TestCase
{
    use MakesArchiveRecords;
    use ResetsDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/mf-triage-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->beforeApplicationDestroyed(function () {
            array_map('unlink', glob($this->dir.'/*') ?: []);
            @rmdir($this->dir);
        });
    }

    public function test_triage_approves_only_rows_whose_every_flag_is_minor_and_writes_nothing(): void
    {
        $minor = $this->insertArchive(['source_slug' => 'm', 'needs_review' => true, 'quality_flags' => json_encode(['r4_review', 'ingredients_from_prose'])]);
        $critical = $this->insertArchive(['source_slug' => 'c', 'needs_review' => true, 'quality_flags' => json_encode(['r4_review', 'incomplete'])]);
        $this->artisan('content:review-sheet', ['--export' => $this->dir.'/s.csv'])->assertSuccessful();

        $this->artisan('content:review-sheet', ['--triage' => $this->dir.'/s.csv', '--out' => $this->dir.'/t.csv'])->assertFailed(); // needs --by and --date
        $this->artisan('content:review-sheet', ['--triage' => $this->dir.'/s.csv', '--out' => $this->dir.'/t.csv', '--by' => 'Rule test', '--date' => '2026-12-23'])->assertSuccessful();
        $this->assertSame(2, DB::table('archive_recipes')->where('needs_review', true)->count(), 'triage writes no database row');

        $this->artisan('content:review-sheet', ['--apply' => $this->dir.'/t.csv'])->assertSuccessful();
        $this->assertFalse((bool) DB::table('archive_recipes')->where('id', $minor)->value('needs_review'));
        $this->assertTrue((bool) DB::table('archive_recipes')->where('id', $critical)->value('needs_review'), 'a critical flag waits for a person');
        $this->assertStringContainsString('editor_review:approve:2026-12-23:Rule test', (string) DB::table('archive_recipes')->where('id', $minor)->value('quality_flags'));
        $this->assertSame(['incomplete'], ContentReviewSheetCommand::criticalFlags('r4_review; incomplete'));
    }

    public function test_the_second_queue_package_has_empty_decisions_and_the_anonymous_basis(): void
    {
        config(['second_queue' => ['The Manila Cook Book' => ['category' => 'B', 'year' => '1919', 'author' => '—', 'usable' => 1],
            'Iduns kokbok' => ['category' => 'C', 'year' => '1911', 'author' => 'Elisabeth Östman', 'usable' => 1]]]);
        $this->insertArchive(['source_slug' => 'a', 'rights_group' => 2, 'collection' => 'filipino-kitchen', 'source_title' => 'The Manila Cook Book']);
        $this->insertArchive(['source_slug' => 'b', 'rights_group' => 2, 'collection' => 'svenska-koket', 'source_title' => 'Iduns kokbok']);

        $rows = DecisionFiles::secondQueueRows(['B'], 'anonymous 19th-century editions');
        $this->assertCount(1, $rows);
        $this->assertSame(['', '', ''], [$rows[0]['DECISION'], $rows[0]['DECIDED_BY'], $rows[0]['DECIDED_AT']]);
        $this->assertStringContainsString('free 70 years after publication (1989)', $rows[0]['eu_basis_proposed']);
        $this->assertStringContainsString('published 1919: not a 19th-century edition', $rows[0]['open_question']);
    }

    public function test_similarity_refuses_copied_wording_but_not_reused_ingredient_facts(): void
    {
        $source = 'Take the calf feet, scald them well and boil them slowly for four hours in plenty of salted water, then strain the broth.';
        $facts = ['Calf feet', 'Salted water'];
        $copy = TextSimilarity::compare('Scald them well and boil them slowly for four hours in plenty of salted water.', $source, $facts);
        $this->assertGreaterThan(0.5, $copy['containment']);
        $this->assertGreaterThan(7, $copy['longest_common_run']);

        $own = TextSimilarity::compare('Rinse the calf feet. Simmer them gently in salted water until tender, then pass the liquid through a sieve.', $source, $facts);
        $this->assertSame(0.0, $own['containment']);
        $this->assertLessThanOrEqual(3, $own['longest_common_run']);
    }

    public function test_rewrite_folk_uses_only_the_dish_and_ingredients_and_writes_nothing(): void
    {
        config(['second_queue' => ['Iduns kokbok' => ['category' => 'C', 'year' => '1911', 'author' => 'Elisabeth Östman', 'usable' => 1]]]);
        foreach (['x1', 'x2', 'x3'] as $slug) {
            $this->insertArchive(['source_slug' => $slug, 'rights_group' => 2, 'collection' => 'svenska-koket', 'source_title' => 'Iduns kokbok',
                'title' => 'Fish Soup', 'ingredients' => json_encode(['2 pounds of cod', 'onion', 'butter']), 'directions' => json_encode(['Boil the cod with the onion for twenty minutes and finish with butter.'])]);
        }
        $before = DB::table('archive_recipes')->get()->toJson();
        $this->artisan('content:rewrite-folk', ['--sample' => 2, '--out' => $this->dir.'/r.jsonl'])->assertSuccessful();
        $this->artisan('content:rewrite-folk', ['--provider' => 'anthropic', '--out' => $this->dir.'/p.jsonl'])->assertFailed(); // paid needs --allow-paid
        $this->assertSame($before, DB::table('archive_recipes')->get()->toJson(), 'nothing written');

        $rows = array_map(fn ($l) => json_decode($l, true), file($this->dir.'/r.jsonl', FILE_IGNORE_NEW_LINES));
        $this->assertCount(2, $rows);
        $this->assertSame('rewritten', $rows[0]['result']);
        $this->assertFalse($rows[0]['publishable'], 'mock steps are never publishable');
        $this->assertStringNotContainsString('twenty minutes', implode(' ', $rows[0]['steps']));
        $this->assertSame([], (new MockFolkRewriter)->rewrite('Toast', ['bread'])['steps'], 'too few facts');
    }

    public function test_gutenberg_titles_keep_roman_numerals_upper_case(): void
    {
        $this->assertSame('Baked Sardines--IV', GutenbergRecord::cleanTitle('BAKED SARDINES--IV.'));
        $this->assertSame('Soup No. II', GutenbergRecord::cleanTitle('SOUP NO. II'));
        $this->assertSame('Mixed Chili', GutenbergRecord::cleanTitle('MIXED CHILI'));
    }
}
