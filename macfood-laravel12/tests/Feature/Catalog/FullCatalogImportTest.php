<?php

namespace Tests\Feature\Catalog;

use App\Console\Commands\ArchiveCatalogImport;
use App\Models\ArchiveRecipe;
use App\Models\PublicationPermission;
use App\Support\Publication\PublicationGate;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;
use ZipArchive;

/**
 * Full-catalog import on an in-memory SQLite database and a fixture zip.
 * The real archive and the real database are never used here.
 */
class FullCatalogImportTest extends TestCase
{
    use GrantsPublication;
    use ResetsDatabase;

    private string $zip;

    private string $decisions;

    protected function setUp(): void
    {
        parent::setUp();
        $body = fn (string $i, string $d) => "## Ingredients\n\n- {$i}\n\n## Directions\n\n1. {$d}";
        $records = [
            'ye-old-american' => [
                $this->record('ye-old-american', 'american-historical', 'Boiled Pudding', 'boiled-pudding', 'American Cookery', '1796', $body('milk', 'Boil it.')),
                $this->record('ye-old-american', 'american-historical', 'Soft Soap', 'soft-soap', 'American Cookery', '1796', $body('lye', 'Boil.')),
            ],
            'svenska-koket' => [
                $this->record('svenska-koket', 'sweden', 'Kottbullar', 'kottbullar', 'Iduns kokbok', '1911', $body('beef', 'Fry.')),
                $this->record('svenska-koket', 'sweden', 'Kottbullar Again', 'kottbullar-again', 'Iduns kokbok', '1911', $body('Beef', 'fry')),
            ],
            'hollandse-keuken' => [
                $this->record('hollandse-keuken', 'netherlands', 'Wannee Dish', 'wannee-dish', 'Kookboek van de Amsterdamse Huishoudschool', '1910', $body('x', 'y')),
            ],
        ];

        $this->zip = tempnam(sys_get_temp_dir(), 'cat');
        $z = new ZipArchive;
        $z->open($this->zip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($records as $collection => $rows) {
            $z->addFromString("open-recipe-archive/collections/{$collection}/recipes.jsonl",
                implode("\n", array_map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE), $rows))."\n");
        }
        $z->close();
        $sha = hash_file('sha256', $this->zip);

        // Pilot decisions: the soap is a pilot "skip" (non-food).
        $this->decisions = tempnam(sys_get_temp_dir(), 'dec');
        $line = fn ($c, $r) => hash('sha256', json_encode($r, JSON_UNESCAPED_UNICODE));
        file_put_contents($this->decisions, json_encode(['meta' => ['archive_sha256' => $sha], 'records' => [
            ['key' => 'ye-old-american/boiled-pudding', 'record_sha256' => $line('ye-old-american', $records['ye-old-american'][0]), 'title_original' => 'Boiled Pudding', 'decision' => 'import', 'flags' => []],
            ['key' => 'ye-old-american/soft-soap', 'record_sha256' => $line('ye-old-american', $records['ye-old-american'][1]), 'title_original' => 'Soft Soap', 'decision' => 'skip', 'excluded_reason' => 'non_food'],
        ]]));

        config()->set('archive_pilot.decisions_path', $this->decisions);
        config()->set('archive_catalog.expected_sha256', $sha);
        config()->set('archive_catalog.expected_total', 5);
        config()->set('archive_catalog.sources', [
            'ye-old-american|American Cookery' => ['group' => 1, 'records' => 2],
            'svenska-koket|Iduns kokbok' => ['group' => 2, 'records' => 2],
            'hollandse-keuken|Kookboek van de Amsterdamse Huishoudschool' => ['group' => 3, 'records' => 1],
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->zip);
        @unlink($this->decisions);
        parent::tearDown();
    }

    private function record(string $collection, string $culture, string $title, string $slug, string $source, string $year, string $body): array
    {
        return ['title' => $title, 'slug' => $slug, 'collection' => $collection, 'collection_name' => ucfirst($collection), 'culture' => $culture,
            'author' => 'Author', 'body' => $body, 'source_title' => $source, 'source_url' => 'https://archive.org/details/x',
            'source_year' => $year, 'license' => 'public-domain', 'tags' => [$culture], 'export_date' => $year.'-01-01'];
    }

    private function import(array $extra = []): int
    {
        return $this->artisan('macfood:archive-catalog-import', ['zip' => $this->zip, '--confirm' => ArchiveCatalogImport::CONFIRM_WORD] + $extra)->run();
    }

    public function test_dry_run_and_missing_confirmation_write_nothing(): void
    {
        $this->artisan('macfood:archive-catalog-import', ['zip' => $this->zip, '--dry-run' => true])->assertSuccessful();
        $this->artisan('macfood:archive-catalog-import', ['zip' => $this->zip])->assertFailed();
        $this->assertSame(0, DB::table('archive_recipes')->count());
    }

    public function test_imports_every_record_as_a_non_public_draft(): void
    {
        $this->assertSame(0, $this->import());

        $rows = DB::table('archive_recipes')->get()->keyBy('source_slug');
        $this->assertCount(5, $rows);
        $this->assertSame(['draft'], $rows->pluck('status')->unique()->values()->all());
        $this->assertTrue($rows->every(fn ($r) => (bool) $r->needs_review));

        // Group 3: metadata only, no text stored.
        $this->assertSame('metadata_only', $rows['wannee-dish']->content_policy);
        $this->assertNull($rows['wannee-dish']->body_markdown);
        $this->assertNull($rows['wannee-dish']->ingredients);
        $this->assertSame('Wannee Dish', $rows['wannee-dish']->title_original);

        // Full text kept verbatim; culture and year from the archive.
        $this->assertStringContainsString('- milk', $rows['boiled-pudding']->body_markdown);
        $this->assertSame('american-historical', $rows['boiled-pudding']->culture);
        $this->assertSame(1796, (int) $rows['boiled-pudding']->source_year_num);
        $this->assertSame(2, (int) $rows['kottbullar']->rights_group);

        // Pilot skip kept with its reason; the case/punctuation twin is marked a duplicate.
        $this->assertSame('non_food', $rows['soft-soap']->exclusion_reason);
        $this->assertSame((int) $rows['kottbullar']->id, (int) $rows['kottbullar-again']->duplicate_of_id);
        $this->assertSame('exact_duplicate', $rows['kottbullar-again']->exclusion_reason);
        $this->assertNull($rows['kottbullar']->exclusion_reason);

        $this->artisan('macfood:archive-catalog-verify', ['zip' => $this->zip])->assertSuccessful();
        $this->assertSame(0, ArchiveRecipe::query()->visibleOnSite(PublicationPermission::SCOPE_LISTING)->count());
    }

    public function test_second_run_adds_nothing_and_keeps_originals(): void
    {
        $this->import();
        $before = DB::table('archive_recipes')->orderBy('id')->get(['id', 'record_sha256', 'body_markdown', 'title_original'])->toArray();
        $this->assertSame(0, $this->import());
        $this->assertEquals($before, DB::table('archive_recipes')->orderBy('id')->get(['id', 'record_sha256', 'body_markdown', 'title_original'])->toArray());
    }

    public function test_unknown_source_blocks_the_whole_import(): void
    {
        config()->set('archive_catalog.sources', ['ye-old-american|American Cookery' => ['group' => 1, 'records' => 2]]);
        $this->assertNotSame(0, $this->import());
        $this->assertSame(0, DB::table('archive_recipes')->count());
    }

    public function test_gate_refuses_metadata_only_and_excluded_records_even_with_every_permission(): void
    {
        $this->import();
        $gate = app(PublicationGate::class);
        foreach (['wannee-dish' => 'content_metadata_only', 'soft-soap' => 'catalog_excluded', 'kottbullar' => null] as $slug => $reason) {
            $id = (int) DB::table('archive_recipes')->where('source_slug', $slug)->value('id');
            DB::table('archive_recipes')->where('id', $id)->update(['needs_review' => false]);
            $this->setPublishedStatus(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id);
            $this->makeVisible(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id);

            $result = $gate->evaluate(ArchiveRecipe::query()->findOrFail($id), PublicationPermission::SCOPE_WEB_PAGE);
            $visible = ArchiveRecipe::query()->whereKey($id)->visibleOnSite(PublicationPermission::SCOPE_WEB_PAGE)->exists();
            $this->assertSame($result->allowed, $visible, $slug);
            if ($reason === null) {
                $this->assertTrue($result->allowed, $slug.': '.implode(', ', $result->reasons));
            } else {
                $this->assertContains($reason, $result->reasons, $slug);
            }
        }
    }
}
