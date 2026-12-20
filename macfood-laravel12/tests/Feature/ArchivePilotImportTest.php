<?php

namespace Tests\Feature;

use App\Console\Commands\ArchivePilotImport;
use App\Models\ArchiveImportBatch;
use App\Models\ArchiveRecipe;
use App\Models\Category;
use App\Models\Cuisine;
use App\Models\Recipe;
use App\Support\Archive\ArchiveZipReader;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ReadsSitemaps;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;
use ZipArchive;

/**
 * Runs only against an in-memory SQLite database and a small fixture zip
 * built in a temporary folder. The real archive and the real database are
 * never used here.
 */
class ArchivePilotImportTest extends TestCase
{
    use ReadsSitemaps;
    use ResetsDatabase;

    private string $zip;

    private string $decisionsPath;

    /** @var array<string, array> */
    private array $decisionOverrides = [];

    private string $allowedBody = "## Ingredients\n\n- 1 quart milk\n- 9 eggs\n\n## Directions\n\n1. Beat the eggs.\n2. Boil in a cloth.";

    protected function setUp(): void
    {
        parent::setUp();

        // The file tempnam() creates is the one used and removed: appending an
        // extension to its name used to leave the empty original behind.
        $this->zip = tempnam(sys_get_temp_dir(), 'ora');
        $records = [
            'ye-old-american' => [
                $this->record('ye-old-american', 'Boiled Pudding', 'boiled-pudding', 'American Cookery', 'Amelia Simmons', '1796', $this->allowedBody),
                $this->record('ye-old-american', 'Tomato Soup', 'tomato-soup', 'American Cookery', 'Amelia Simmons', '1796', "## Ingredients\n\n- tomatoes\n\n## Directions\n\n1. Stew."),
                $this->record('ye-old-american', 'Tomato Soup', 'tomato-soup-2', 'American Cookery', 'Amelia Simmons', '1796', "## Ingredients\n\n- tomatoes\n\n## Directions\n\n1. Stew."),
                $this->record('ye-old-american', 'Soft Soap', 'soft-soap', 'American Cookery', 'Amelia Simmons', '1796', "## Ingredients\n\n- lye\n\n## Directions\n\n1. Boil."),
            ],
            'hollandse-keuken' => [
                $this->record('hollandse-keuken', 'Wannee Dish', 'wannee-dish', 'Kookboek van de Amsterdamse Huishoudschool', 'C.J. Wannée', '1910', "## Ingredients\n\n- x\n\n## Directions\n\n1. y"),
            ],
            'svenska-koket' => [
                $this->record('svenska-koket', 'Deferred Dish', 'deferred-dish', 'Iduns kokbok', 'Elisabeth Östman', '1911', "## Ingredients\n\n- x\n\n## Directions\n\n1. y"),
            ],
            'kuchnia-polska' => [
                $this->record('kuchnia-polska', 'Another Deferred', 'another-deferred', 'Kuchnia polsko-amerykańska', '', '1917', "## Ingredients\n\n- x\n\n## Directions\n\n1. y"),
            ],
        ];

        $this->writeDecisions($records);

        $z = new ZipArchive;
        $z->open($this->zip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($records as $collection => $rows) {
            $z->addFromString("open-recipe-archive/collections/{$collection}/recipes.jsonl",
                implode("\n", array_map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE), $rows))."\n");
            foreach ($rows as $r) {
                $z->addFromString("open-recipe-archive/collections/{$collection}/recipes/{$r['slug']}.md",
                    "---\ntitle: \"{$r['title']}\"\n---\n\n{$r['body']}\n\n## Provenance\n\n- Source: x\n");
            }
        }
        $z->close();

        config()->set('archive_pilot.expected_sha256', hash_file('sha256', $this->zip));
        config()->set('archive_pilot.expected', ['total' => 7, 'allowed' => 4, 'excluded' => 1, 'deferred' => 2]);
        config()->set('archive_pilot.expected_decisions', ['import' => 2, 'skip' => 2]);
        $this->setDecisionsArchive(hash_file('sha256', $this->zip));
        // The fixture holds one of the fifteen real sources; every allowed source must exist in the archive.
        config()->set('archive_pilot.allowed', ['ye-old-american|American Cookery' => config('archive_pilot.allowed')['ye-old-american|American Cookery']]);
    }

    protected function tearDown(): void
    {
        @unlink($this->zip);
        @unlink($this->decisionsPath);
        parent::tearDown();
    }

    /**
     * Decisions as tools/archive_pilot/classify.py would write them for the fixture.
     */
    private function writeDecisions(array $records): void
    {
        $plan = [
            'ye-old-american/boiled-pudding' => ['decision' => 'import', 'flags' => ['incomplete'], 'incomplete_reasons' => ['fragment_start']],
            'ye-old-american/tomato-soup' => ['decision' => 'import', 'flags' => [], 'duplicate_group' => 'exact-01'],
            'ye-old-american/tomato-soup-2' => ['decision' => 'skip', 'excluded_reason' => 'exact_duplicate', 'duplicate_group' => 'exact-01', 'duplicate_of' => 'ye-old-american/tomato-soup', 'flags' => ['exact_duplicate']],
            'ye-old-american/soft-soap' => ['decision' => 'skip', 'excluded_reason' => 'non_food', 'flags' => []],
        ];
        $out = [];
        foreach ($records['ye-old-american'] as $r) {
            $key = 'ye-old-american/'.$r['slug'];
            $out[] = array_merge([
                'key' => $key, 'collection' => 'ye-old-american', 'slug' => $r['slug'],
                'record_sha256' => hash('sha256', json_encode($r, JSON_UNESCAPED_UNICODE)),
                'title_original' => $r['title'], 'title_suggestion' => null, 'excluded_reason' => null,
                'duplicate_of' => null, 'duplicate_group' => null, 'similar_to' => [], 'incomplete_reasons' => null,
            ], $plan[$key], $this->decisionOverrides[$key] ?? []);
        }
        if (isset($this->decisionsPath)) {
            @unlink($this->decisionsPath);
        }
        $this->decisionsPath = tempnam(sys_get_temp_dir(), 'orad');
        file_put_contents($this->decisionsPath, json_encode(['meta' => ['archive_sha256' => 'set-later'], 'records' => $out]));
        config()->set('archive_pilot.decisions_path', $this->decisionsPath);
    }

    private function setDecisionsArchive(string $sha): void
    {
        $data = json_decode(file_get_contents($this->decisionsPath), true);
        $data['meta']['archive_sha256'] = $sha;
        file_put_contents($this->decisionsPath, json_encode($data));
    }

    private function record(string $collection, string $title, string $slug, string $source, string $author, string $year, string $body): array
    {
        return [
            'title' => $title, 'slug' => $slug, 'collection' => $collection, 'collection_name' => $collection,
            'culture' => $collection, 'author' => $author, 'body' => $body, 'source_title' => $source,
            'source_url' => 'https://archive.org/details/example', 'source_year' => $year,
            'license' => 'public-domain', 'tags' => [], 'export_date' => "{$year}-01-01",
        ];
    }

    private function import(): void
    {
        $this->artisan('macfood:archive-pilot-import', ['zip' => $this->zip, '--confirm' => ArchivePilotImport::CONFIRM_WORD])->assertSuccessful();
    }

    public function test_classification_excluded_wins_and_unknown_is_deferred(): void
    {
        $config = config('archive_pilot');

        $this->assertSame(ArchiveZipReader::IMPORT, ArchiveZipReader::classify($config, 'ye-old-american', 'American Cookery'));
        $this->assertSame(ArchiveZipReader::EXCLUDED, ArchiveZipReader::classify($config, 'hollandse-keuken', 'Kookboek van de Amsterdamse Huishoudschool'));
        $this->assertSame(ArchiveZipReader::DEFERRED, ArchiveZipReader::classify($config, 'svenska-koket', 'Iduns kokbok'));
        $this->assertSame(ArchiveZipReader::DEFERRED, ArchiveZipReader::classify($config, 'unknown', 'Unknown'));

        $config['allowed']['hollandse-keuken|Kookboek van de Amsterdamse Huishoudschool'] = [];
        $this->assertSame(ArchiveZipReader::EXCLUDED, ArchiveZipReader::classify($config, 'hollandse-keuken', 'Kookboek van de Amsterdamse Huishoudschool'));
    }

    public function test_real_config_allows_exactly_fifteen_sources(): void
    {
        $config = require config_path('archive_pilot.php');

        $this->assertCount(15, $config['allowed']);
        $this->assertSame(['hollandse-keuken|Kookboek van de Amsterdamse Huishoudschool'], $config['excluded']);
        $this->assertSame(10953, $config['expected']['allowed']);
        $this->assertSame(54843, array_sum([$config['expected']['allowed'], $config['expected']['excluded'], $config['expected']['deferred']]));
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->artisan('macfood:archive-pilot-import', ['zip' => $this->zip, '--dry-run' => true])
            ->expectsOutputToContain('DRY RUN: nothing was written')
            ->assertSuccessful();

        $this->assertSame(0, ArchiveRecipe::count());
        $this->assertSame(0, ArchiveImportBatch::count());
    }

    public function test_real_import_refused_without_confirmation(): void
    {
        $this->artisan('macfood:archive-pilot-import', ['zip' => $this->zip])->assertFailed();
        $this->artisan('macfood:archive-pilot-import', ['zip' => $this->zip, '--confirm' => 'yes'])->assertFailed();

        $this->assertSame(0, ArchiveRecipe::count());
    }

    public function test_other_archive_is_refused(): void
    {
        config()->set('archive_pilot.expected_sha256', str_repeat('0', 64));

        $this->artisan('macfood:archive-pilot-import', ['zip' => $this->zip, '--dry-run' => true])->assertFailed();
    }

    public function test_import_takes_only_allowed_sources_as_verbatim_drafts_and_leaves_zip_and_recipes_alone(): void
    {
        $category = Category::create(['name' => 'Dessert', 'slug' => 'dessert']);
        $cuisine = Cuisine::create(['name' => 'British', 'slug' => 'british']);
        Recipe::create(['title' => 'Existing', 'slug' => 'existing', 'category_id' => $category->id, 'cuisine_id' => $cuisine->id, 'status' => 'draft']);
        $zipHash = hash_file('sha256', $this->zip);

        $this->import();

        $this->assertSame(2, ArchiveRecipe::count());
        $this->assertSame(['boiled-pudding', 'tomato-soup'], ArchiveRecipe::orderBy('source_slug')->pluck('source_slug')->all());
        $this->assertSame(0, ArchiveRecipe::where('collection', 'hollandse-keuken')->count());
        $this->assertSame(0, ArchiveRecipe::whereIn('collection', ['svenska-koket', 'kuchnia-polska'])->count());
        $this->assertSame(0, ArchiveRecipe::where('status', '!=', 'draft')->count());

        $r = ArchiveRecipe::where('source_slug', 'boiled-pudding')->firstOrFail();
        $this->assertSame($this->allowedBody, $r->body_markdown);
        $this->assertSame(['1 quart milk', '9 eggs'], $r->ingredients);
        $this->assertSame(['Beat the eggs.', 'Boil in a cloth.'], $r->directions);
        $this->assertSame('collections/ye-old-american/recipes/boiled-pudding.md', $r->md_path);
        $this->assertSame(1, $r->rights_group);
        $this->assertStringContainsString('E1', $r->rights_basis_eu);

        $this->assertSame(1, Recipe::count());
        $this->assertSame($zipHash, hash_file('sha256', $this->zip));
    }

    public function test_status_is_always_draft(): void
    {
        $this->import();

        $r = ArchiveRecipe::firstOrFail();
        $r->status = 'published';
        $r->save();

        $this->assertSame('draft', $r->fresh()->status);
    }

    public function test_reimport_does_not_duplicate(): void
    {
        $this->import();
        $this->import();

        $this->assertSame(2, ArchiveRecipe::count());
        $this->assertSame(2, ArchiveImportBatch::count());
    }

    public function test_verify_pre_import_and_post_import(): void
    {
        $this->artisan('macfood:archive-pilot-verify', ['zip' => $this->zip, '--pre-import' => true])->assertSuccessful();
        $this->artisan('macfood:archive-pilot-verify', ['zip' => $this->zip])->assertFailed();

        $this->import();

        $this->artisan('macfood:archive-pilot-verify', ['zip' => $this->zip])->assertSuccessful();
        $this->artisan('macfood:archive-pilot-verify', ['zip' => $this->zip, '--pre-import' => true])->assertFailed();

        ArchiveRecipe::where('source_slug', 'tomato-soup')->update(['body_markdown' => 'changed']);
        $this->artisan('macfood:archive-pilot-verify', ['zip' => $this->zip])->assertFailed();
    }

    public function test_rollback_needs_confirmation_and_removes_only_that_batch(): void
    {
        $this->import();
        $batch = ArchiveImportBatch::firstOrFail();

        $this->artisan('macfood:archive-pilot-rollback', ['--batch' => $batch->id, '--dry-run' => true])->assertSuccessful();
        $this->artisan('macfood:archive-pilot-rollback', ['--batch' => $batch->id])->assertFailed();
        $this->assertSame(2, ArchiveRecipe::count());

        $this->artisan('macfood:archive-pilot-rollback', ['--batch' => $batch->id, '--confirm' => "ROLLBACK-{$batch->id}"])->assertSuccessful();
        $this->assertSame(0, ArchiveRecipe::count());
        $this->assertSame('rolled_back', $batch->fresh()->status);
    }

    public function test_site_never_shows_archive_drafts(): void
    {
        $this->import();

        foreach (['/', '/search?q=Boiled', '/categories', '/cuisines', '/sitemap.xml'] as $url) {
            $this->getPageOrSitemap($url)->assertOk()->assertDontSee('Boiled Pudding')->assertDontSee('boiled-pudding');
        }
        $this->get('/recipes/boiled-pudding')->assertNotFound();
    }

    public function test_non_food_and_duplicates_are_skipped_and_marks_are_stored(): void
    {
        $this->import();

        $this->assertNull(ArchiveRecipe::where('source_slug', 'soft-soap')->first());
        $this->assertNull(ArchiveRecipe::where('source_slug', 'tomato-soup-2')->first());

        $kept = ArchiveRecipe::where('source_slug', 'tomato-soup')->firstOrFail();
        $this->assertSame('exact-01', $kept->duplicate_group);
        $this->assertSame([], $kept->quality_flags);
        $this->assertFalse($kept->needs_review);

        $pudding = ArchiveRecipe::where('source_slug', 'boiled-pudding')->firstOrFail();
        $this->assertSame(['incomplete'], $pudding->quality_flags);
        $this->assertSame(['fragment_start'], $pudding->incomplete_reasons);
        $this->assertTrue($pudding->needs_review);
        $this->assertSame($this->allowedBody, $pudding->body_markdown);
    }

    public function test_titles_are_never_corrected(): void
    {
        $this->decisionOverrides['ye-old-american/boiled-pudding'] = ['title_suggestion' => 'Corrected Title', 'flags' => ['ocr_homoglyph_suspected']];
        $this->rebuildDecisions();

        $this->import();

        $r = ArchiveRecipe::where('source_slug', 'boiled-pudding')->firstOrFail();
        $this->assertSame('Boiled Pudding', $r->title);
        $this->assertSame('Boiled Pudding', $r->title_original);
        $this->assertTrue($r->needs_review);
    }

    public function test_import_refused_without_matching_decisions(): void
    {
        config()->set('archive_pilot.decisions_path', '/nonexistent/decisions.json');
        $this->artisan('macfood:archive-pilot-import', ['zip' => $this->zip, '--dry-run' => true])->assertFailed();

        config()->set('archive_pilot.decisions_path', $this->decisionsPath);
        $this->setDecisionsArchive(str_repeat('a', 64));
        $this->artisan('macfood:archive-pilot-import', ['zip' => $this->zip, '--dry-run' => true])->assertFailed();

        $this->setDecisionsArchive(hash_file('sha256', $this->zip));
        $this->decisionOverrides['ye-old-american/tomato-soup'] = ['record_sha256' => str_repeat('b', 64)];
        $this->rebuildDecisions();
        $this->artisan('macfood:archive-pilot-import', ['zip' => $this->zip, '--confirm' => ArchivePilotImport::CONFIRM_WORD])->assertFailed();

        $this->assertSame(0, ArchiveRecipe::count());
    }

    public function test_verify_catches_a_skipped_record_in_the_table(): void
    {
        $this->import();
        $this->artisan('macfood:archive-pilot-verify', ['zip' => $this->zip])->assertSuccessful();

        $copy = ArchiveRecipe::where('source_slug', 'tomato-soup')->firstOrFail()->replicate();
        $copy->source_slug = 'soft-soap';
        $copy->save();

        $this->artisan('macfood:archive-pilot-verify', ['zip' => $this->zip])->assertFailed();
    }

    /** Package B1: integrity:check archive — identical imported records become "ok", only with --write. */
    public function test_integrity_check_marks_identical_records_ok(): void
    {
        $this->import();
        $this->artisan('integrity:check', ['type' => 'archive', 'path' => $this->zip])->assertSuccessful();
        $this->assertSame(['unchecked'], ArchiveRecipe::query()->distinct()->pluck('integrity_status')->all());

        $this->artisan('integrity:check', ['type' => 'archive', 'path' => $this->zip, '--write' => true])->assertSuccessful();
        $this->assertSame(['ok'], ArchiveRecipe::query()->distinct()->pluck('integrity_status')->all());
        $this->assertSame('draft', ArchiveRecipe::query()->distinct()->sole('status')->status, 'integrity never publishes');
    }

    /** Package B1: a changed or unknown record fails; an archive that is not the audited one refuses the whole check. */
    public function test_integrity_check_detects_changes_and_refuses_an_unaudited_archive(): void
    {
        $this->import();
        $pudding = ArchiveRecipe::where('source_slug', 'boiled-pudding')->firstOrFail();
        DB::table('archive_recipes')->where('id', $pudding->id)->update(['body_markdown' => $pudding->body_markdown.' (changed)']);
        $copy = ArchiveRecipe::where('source_slug', 'tomato-soup')->firstOrFail()->replicate();
        $copy->source_slug = 'not-in-archive';
        $copy->save();

        $this->artisan('integrity:check', ['type' => 'archive', 'path' => $this->zip, '--write' => true])->assertFailed();
        $this->assertSame(['boiled-pudding' => 'failed', 'not-in-archive' => 'failed', 'tomato-soup' => 'ok'],
            ArchiveRecipe::query()->orderBy('source_slug')->pluck('integrity_status', 'source_slug')->all());

        config()->set('archive_pilot.expected_sha256', str_repeat('c', 64));
        DB::table('archive_recipes')->update(['integrity_status' => 'unchecked']);
        $this->artisan('integrity:check', ['type' => 'archive', 'path' => $this->zip, '--write' => true])->assertFailed();
        config()->set('archive_pilot.expected_sha256', null);
        $this->artisan('integrity:check', ['type' => 'archive', 'path' => $this->zip, '--write' => true])->assertFailed();
        $this->assertSame(['unchecked'], ArchiveRecipe::query()->distinct()->pluck('integrity_status')->all());
    }

    private function rebuildDecisions(): void
    {
        $data = json_decode(file_get_contents($this->decisionsPath), true);
        foreach ($data['records'] as $i => $record) {
            $data['records'][$i] = array_merge($record, $this->decisionOverrides[$record['key']] ?? []);
        }
        file_put_contents($this->decisionsPath, json_encode($data));
    }

    public function test_parse_body_flags_anomalies_without_changing_text(): void
    {
        $parsed = ArchiveZipReader::parseBody("## Ingredients\n\n- a\nb\n\n## Directions\n\n1. one\ncontinued");

        $this->assertSame(['a', 'b'], $parsed['ingredients']);
        $this->assertSame(['one', 'continued'], $parsed['directions']);
        $this->assertCount(2, $parsed['anomalies']);
    }
}
