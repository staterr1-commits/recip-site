<?php

namespace Tests\Feature\Stage2;

use App\Models\ArchiveRecipe;
use App\Models\BibliographicReview;
use App\Models\BibliographicSource;
use App\Models\EvidenceItem;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use App\Models\RightsAssessment;
use App\Models\RightsComponent;
use App\Support\Attribution\AttributionBackfill;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * Plan 2.5 / 2.7: LegacyPreservationTest and BackfillCreatesNoVerifiedTest.
 * The backfill keeps every old value byte for byte, writes only new columns
 * and leaves 0 verified years, 0 cleared rights, 0 granted permissions and
 * 0 visible pages.
 */
class BackfillTest extends TestCase
{
    use MakesArchiveRecords;
    use ResetsDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Two books, one with records whose legacy values differ (two years, two authors).
        $this->insertArchive(['source_slug' => 'a', 'status' => 'draft']);
        $this->insertArchive(['source_slug' => 'b', 'status' => 'draft', 'source_year' => '1863', 'source_author' => null, 'needs_review' => true]);
        $this->insertArchive(['collection' => 'ye-old-american', 'source_slug' => 'c', 'status' => 'draft', 'source_title' => "Miss Leslie's Complete Cookery",
            'source_year' => '1851', 'source_author' => 'Eliza Leslie', 'source_url' => 'https://www.gutenberg.org/ebooks/60025',
            'rights_basis_eu' => 'EU: E1, published 1880 or earlier (source_year from archive data)']);
        // A published-looking legacy row must still not become visible.
        $this->insertArchive(['collection' => 'ye-old-american', 'source_slug' => 'd', 'source_title' => "Miss Leslie's Complete Cookery",
            'source_year' => '1851', 'source_author' => 'Eliza Leslie', 'source_url' => 'https://www.gutenberg.org/ebooks/60025']);
        foreach (['Soup', 'Stew', 'Pie'] as $i => $title) {
            DB::table('recipes')->insert(['title' => $title, 'slug' => strtolower($title), 'legacy_id' => $i + 1, 'license' => null, 'source_name' => 'MacFood',
                'status' => $i === 2 ? 'published' : 'draft', 'locale' => 'en', 'created_at' => '2026-12-12 10:00:00', 'updated_at' => '2026-12-12 10:00:00']);
        }
    }

    private function rows(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_dry_run_checks_everything_and_writes_nothing(): void
    {
        $archive = $this->rows('archive_recipes');

        $this->assertSame(0, Artisan::call('attribution:backfill', ['--dry-run' => true]));
        $this->assertStringContainsString('dry run: all checks passed, everything rolled back', Artisan::output());

        $this->assertSame($archive, $this->rows('archive_recipes'));
        $this->assertSame(0, BibliographicSource::count());
        $this->assertSame(0, PublicationPermission::count());
        $this->assertSame(0, RightsAssessment::count());
    }

    public function test_execute_preserves_legacy_values_and_creates_no_decision(): void
    {
        $before = app(AttributionBackfill::class)->snapshot();
        $oldArchive = $this->rows('archive_recipes');

        $this->assertSame(1, Artisan::call('attribution:backfill', ['--execute' => true]), 'needs --database');
        $this->assertSame(0, Artisan::call('attribution:backfill', ['--execute' => true, '--database' => DB::connection()->getDatabaseName()]));

        // Old columns byte for byte, same counts.
        $this->assertSame($before, app(AttributionBackfill::class)->snapshot());
        $new = ['bibliographic_source_id', 'source_locator', 'recipe_year', 'recipe_year_status', 'integrity_status', 'integrity_checked_at'];
        $this->assertSame(
            array_map(fn ($r) => array_diff_key($r, array_flip($new)), $oldArchive),
            array_map(fn ($r) => array_diff_key($r, array_flip($new)), $this->rows('archive_recipes'))
        );

        // Sources: one per (collection, source_title) + one legacy MacFood source.
        $this->assertSame(3, BibliographicSource::count());
        $beeton = BibliographicSource::where('legacy_key', 'victorian-britain|The Book of Household Management')->firstOrFail();
        $this->assertNull($beeton->edition_year);
        $this->assertSame('unverified', $beeton->edition_year_status);
        $this->assertFalse($beeton->edition_year_verified);
        $this->assertSame(['1861', '1863'], $beeton->legacy_values['source_year']);
        $this->assertSame([null, 'Legacy Author Name'], $beeton->legacy_values['source_author']);
        $this->assertSame('Project Gutenberg', $beeton->digital_copy_provider);
        $this->assertSame('10136', $beeton->digital_copy_identifier);
        $this->assertTrue(app(AttributionBackfill::class)->legacyValuesMatch());

        $legacy = BibliographicSource::where('slug', AttributionBackfill::LEGACY_SOURCE_SLUG)->firstOrFail();
        $this->assertSame('not_applicable', $legacy->edition_year_status);
        $this->assertSame(3, Recipe::where('bibliographic_source_id', $legacy->id)->where('origin_kind', 'legacy_macfood')->count());
        $this->assertSame(0, ArchiveRecipe::whereNull('bibliographic_source_id')->count());

        // Rights: components present, every assessment undetermined, legacy claims only in notes.
        // Every component an archive profile can require (7) per book, the 5 of the legacy profile.
        $this->assertSame(2 * 7 + 5, RightsComponent::count());
        $this->assertSame((2 * 7 + 5) * 2, RightsAssessment::count());
        $this->assertSame((2 * 7 + 5) * 2, RightsAssessment::where('status', 'undetermined')->where('decided_by_type', 'process')->count());
        $this->assertStringStartsWith('Legacy claim, not a decision', RightsComponent::where('source_id', $beeton->id)->where('component', 'original_text')->value('notes'));

        // 0 verified, 0 cleared, 0 granted, 0 visible; one not_requested permission per record.
        $this->assertSame(0, BibliographicSource::where('edition_year_verified', true)->count());
        $this->assertSame(0, RightsAssessment::where('status', 'cleared')->count());
        $this->assertSame(0, PublicationPermission::where('status', 'granted')->count());
        $this->assertSame(4 + 3, PublicationPermission::where('status', 'not_requested')->count());
        $this->assertSame(0, ArchiveRecipe::query()->visibleOnSite('web_page')->count() + Recipe::query()->visibleOnSite('web_page')->count());
        $this->get('/historical-recipes/ye-old-american/d')->assertNotFound();
        $this->get('/recipes/pie')->assertNotFound();

        // Not a second time.
        $this->assertSame(1, Artisan::call('attribution:backfill', ['--dry-run' => true]));
        $this->assertStringContainsString('already run', Artisan::output());
    }

    public function test_proposals_record_evidence_but_verify_nothing(): void
    {
        Artisan::call('attribution:backfill', ['--execute' => true, '--database' => DB::connection()->getDatabaseName()]);

        $this->assertSame(0, Artisan::call('attribution:propose-from-evidence', ['--execute' => true]));

        $leslie = BibliographicSource::where('legacy_key', "ye-old-american|Miss Leslie's Complete Cookery")->firstOrFail();
        $proposal = BibliographicReview::where('source_id', $leslie->id)->where('field', 'edition_year')->firstOrFail();
        $this->assertSame('1853', $proposal->decided_value);
        $this->assertSame('unverified', $proposal->decision);
        $this->assertSame('process', $proposal->reviewer_type);
        $this->assertSame('v3-attribution-check', $proposal->reviewer);
        $this->assertSame('unverified', $leslie->fresh()->edition_year_status);
        $this->assertNull($leslie->fresh()->edition_year);

        $evidence = EvidenceItem::where('subject_id', $leslie->id)->get();
        $this->assertCount(2, $evidence);
        foreach ($evidence as $item) {
            $this->assertSame($item->stored_sha256, hash_file('sha256', database_path('data/'.$item->stored_path)));
        }
        // archive.org originals (outside Git) are never the stored evidence: only their redacted copies are.
        foreach (EvidenceItem::all() as $item) {
            $this->assertDoesNotMatchRegularExpression('#/ia_[A-Za-z0-9_-]+\.json$#', $item->stored_path);
        }

        // Beeton: V3 found no confirmed year, so the proposal carries none.
        $beeton = BibliographicSource::where('legacy_key', 'victorian-britain|The Book of Household Management')->firstOrFail();
        $this->assertNull(BibliographicReview::where('source_id', $beeton->id)->where('field', 'edition_year')->value('decided_value'));

        $this->assertSame(0, BibliographicSource::where('edition_year_verified', true)->count());
        $this->assertSame(0, BibliographicReview::where('decision', '!=', 'unverified')->count());
        $this->assertSame(1, Artisan::call('attribution:propose-from-evidence', ['--execute' => true]), 'not twice');
    }

    public function test_only_test_databases_are_accepted(): void
    {
        $this->assertTrue(AttributionBackfill::isAllowedDatabase('sqlite', ':memory:'));
        $this->assertTrue(AttributionBackfill::isAllowedDatabase('mariadb', 'macfood_import_test'));
        $this->assertTrue(AttributionBackfill::isAllowedDatabase('mysql', 'macfood_stage2_test'));
        $this->assertFalse(AttributionBackfill::isAllowedDatabase('mariadb', 'macfood'));
        $this->assertFalse(AttributionBackfill::isAllowedDatabase('mysql', 'production'));
        $this->assertFalse(AttributionBackfill::isAllowedDatabase('pgsql', 'macfood_test'));
    }
}
