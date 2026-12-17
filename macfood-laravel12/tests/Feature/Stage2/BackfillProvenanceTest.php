<?php

namespace Tests\Feature\Stage2;

use App\Models\ArchiveRecipe;
use App\Models\BibliographicSource;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use App\Models\RightsAssessment;
use App\Models\RightsComponent;
use App\Support\Attribution\AttributionBackfill;
use App\Support\Publication\ComponentProfiles;
use App\Support\Publication\PublicationGate;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * F3–F6 on synthetic data only:
 *  - the legacy recipes are recorded as TheMealDB when every record names it,
 *    with every component of the legacy_themealdb profile;
 *  - every archive book gets every component an archive profile can require,
 *    and no profile (unknown type until a person decides);
 *  - old values are kept byte for byte, including variants that differ only
 *    by letter case, trailing spaces, accents or a no-break space;
 *  - nothing is granted and no editorial status changes.
 */
class BackfillProvenanceTest extends TestCase
{
    use MakesArchiveRecords;
    use ResetsDatabase;

    /** Spellings a case- and accent-insensitive, PAD SPACE collation would treat as one value. */
    private const AUTHOR_VARIANTS = ['Mrs Smith', 'mrs smith', 'Mrs Smith ', "Mrs Sm\u{00ED}th", "Mrs\u{00A0}Smith"];

    private function insertRecipe(int $i, array $overrides = []): void
    {
        DB::table('recipes')->insert(array_merge([
            'title' => "Dish {$i}", 'slug' => "dish-{$i}", 'legacy_id' => $i, 'external_id' => (string) (52000 + $i),
            'source_name' => 'TheMealDB', 'source_url' => "https://www.themealdb.com/meal/{$i}", 'license' => null,
            'image_url' => "https://www.themealdb.com/images/media/meals/{$i}.jpg", 'image_credit' => null, 'image_license' => null,
            'status' => $i === 1 ? 'published' : 'draft', 'locale' => 'en',
            'created_at' => '2026-12-12 10:00:00', 'updated_at' => '2026-12-12 10:00:00',
        ], $overrides));
    }

    public function test_legacy_recipes_are_recorded_as_themealdb(): void
    {
        foreach ([1, 2, 3] as $i) {
            $this->insertRecipe($i, $i === 3 ? ['image_url' => null] : []);
        }

        $this->assertSame(0, Artisan::call('attribution:backfill', ['--execute' => true, '--database' => DB::connection()->getDatabaseName()]));

        $source = BibliographicSource::where('slug', AttributionBackfill::THEMEALDB_SOURCE_SLUG)->firstOrFail();
        $this->assertSame(0, BibliographicSource::where('slug', AttributionBackfill::LEGACY_SOURCE_SLUG)->count());
        $this->assertStringContainsString('TheMealDB', $source->title_full);
        $this->assertSame('TheMealDB', $source->digital_copy_provider);
        $this->assertSame(['TheMealDB'], $source->legacy_values['source_name']);
        $this->assertSame(['www.themealdb.com' => 2], $source->legacy_values['image_url_hosts']);
        $this->assertStringContainsString('from TheMealDB', $source->legacy_values['note']);
        $this->assertSame('legacy_themealdb', ComponentProfiles::profileOf($source->slug));

        $components = RightsComponent::where('source_id', $source->id)->orderBy('id')->pluck('component')->all();
        $this->assertSame(ComponentProfiles::components('legacy_themealdb'), $components);
        $notes = RightsComponent::where('source_id', $source->id)->pluck('notes')->implode("\n");
        $this->assertStringNotContainsString('Origin of the text unknown', $notes);
        $this->assertStringNotContainsString('origin of their text is unknown', $notes.$source->legacy_values['note']);
        $this->assertStringContainsString('2 of 3 records have recipes.image_url (hosts: www.themealdb.com)', $notes);

        // Every component undetermined; nothing visible, not even the record whose old status is "published".
        $this->assertSame(5 * 2, RightsAssessment::where('status', 'undetermined')->count());
        $this->assertSame(0, Recipe::query()->visibleOnSite('web_page')->count());
        $this->assertNotContains('component_profile_unknown', PublicationGate::rightsProblems($source->id));
        $this->assertContains('rights_not_cleared:illustrations:US', PublicationGate::rightsProblems($source->id));
        $this->get('/recipes/dish-1')->assertNotFound();
    }

    public function test_legacy_recipes_with_other_source_names_get_no_profile(): void
    {
        $this->insertRecipe(1);
        $this->insertRecipe(2, ['source_name' => 'themealdb']);

        $this->assertSame(0, Artisan::call('attribution:backfill', ['--execute' => true, '--database' => DB::connection()->getDatabaseName()]));

        $source = BibliographicSource::where('slug', AttributionBackfill::LEGACY_SOURCE_SLUG)->firstOrFail();
        $this->assertSame(['TheMealDB', 'themealdb'], $source->legacy_values['source_name']);
        $this->assertNull(ComponentProfiles::profileOf($source->slug));
        $this->assertContains('component_profile_unknown', PublicationGate::rightsProblems($source->id));
    }

    public function test_archive_books_get_every_component_and_no_profile(): void
    {
        $this->insertArchive(['source_slug' => 'a']);
        $this->insertArchive(['collection' => 'ottoman-turkish', 'source_slug' => 'b', 'source_title' => 'Turkish Cookery Book']);

        $this->assertSame(0, Artisan::call('attribution:backfill', ['--execute' => true, '--database' => DB::connection()->getDatabaseName()]));

        $expected = AttributionBackfill::archiveComponents();
        $this->assertSame(['original_text', 'editorial_additions', 'translation', 'notes', 'illustrations', 'digital_edition', 'metadata'], $expected);
        foreach (BibliographicSource::whereNotNull('legacy_key')->get() as $source) {
            $this->assertSame($expected, RightsComponent::where('source_id', $source->id)->orderBy('id')->pluck('component')->all());
            $this->assertNull(ComponentProfiles::profileOf($source->slug), 'no archive book has a type until a person decides');
            $this->assertContains('component_profile_unknown', PublicationGate::rightsProblems($source->id));
        }
    }

    public function test_variants_differing_only_by_case_spaces_or_accents_are_kept_byte_for_byte(): void
    {
        foreach (self::AUTHOR_VARIANTS as $i => $author) {
            $this->insertArchive(['source_slug' => "v{$i}", 'source_author' => $author, 'source_year' => $i % 2 ? '1861 ' : '1861']);
        }
        $this->insertArchive(['source_slug' => 'v-null', 'source_author' => null]);
        $old = DB::table('archive_recipes')->orderBy('id')->get(['id', 'source_author', 'source_year'])->map(fn ($r) => (array) $r)->all();

        $this->assertSame(0, Artisan::call('attribution:backfill', ['--execute' => true, '--database' => DB::connection()->getDatabaseName()]));

        $source = BibliographicSource::whereNotNull('legacy_key')->firstOrFail();
        $expected = self::AUTHOR_VARIANTS;
        sort($expected, SORT_STRING);
        $this->assertSame(array_merge([null], $expected), $source->legacy_values['source_author']);
        $this->assertSame(['1861', '1861 '], $source->legacy_values['source_year']);
        $this->assertSame(['The Book of Household Management'], $source->legacy_values['source_title_variants']);
        $this->assertSame(['victorian-britain'], $source->legacy_values['collection_variants']);
        $this->assertTrue(app(AttributionBackfill::class)->legacyValuesMatch());

        // The old values themselves are untouched, byte for byte.
        $this->assertSame($old, DB::table('archive_recipes')->orderBy('id')->get(['id', 'source_author', 'source_year'])->map(fn ($r) => (array) $r)->all());

        // Losing one variant (as a collation-based DISTINCT would) is detected.
        $legacy = $source->legacy_values;
        $legacy['source_author'] = array_values(array_filter($legacy['source_author'], fn ($v) => $v !== 'Mrs Smith '));
        DB::table('bibliographic_sources')->where('id', $source->id)->update(['legacy_values' => json_encode($legacy)]);
        $this->assertFalse(app(AttributionBackfill::class)->legacyValuesMatch());
    }

    public function test_byte_distinct_never_merges_by_collation(): void
    {
        $this->assertSame([null, 'A', 'a', 'a ', "a\u{00A0}", "\u{00E1}"], AttributionBackfill::byteDistinct(['a', 'A', null, 'a ', "\u{00E1}", 'a', null, "a\u{00A0}"]));
        $this->assertSame(['01', '1', '1.0'], AttributionBackfill::byteDistinct(['1', '01', '1.0', '1']));
    }

    public function test_checksum_sees_a_trailing_space_and_letter_case(): void
    {
        $id = $this->insertArchive(['source_author' => 'Eliza Acton']);
        $backfill = app(AttributionBackfill::class);
        $before = $backfill->snapshot();

        DB::table('archive_recipes')->where('id', $id)->update(['source_author' => 'Eliza Acton ']);
        $this->assertNotSame($before, $backfill->snapshot());

        DB::table('archive_recipes')->where('id', $id)->update(['source_author' => 'eliza acton']);
        $this->assertNotSame($before, $backfill->snapshot());

        DB::table('archive_recipes')->where('id', $id)->update(['source_author' => 'Eliza Acton']);
        $this->assertSame($before, $backfill->snapshot());
    }

    public function test_no_permission_is_granted_and_no_editorial_status_changes(): void
    {
        $this->insertArchive(['source_slug' => 'p', 'status' => 'published']);
        $this->insertArchive(['source_slug' => 'r', 'status' => 'in_review', 'needs_review' => true]);
        $this->insertArchive(['source_slug' => 'd', 'status' => 'draft']);
        $this->insertRecipe(1);
        $this->insertRecipe(2);
        $statusBefore = AttributionBackfill::statusCounts();
        $rowsBefore = DB::table('archive_recipes')->orderBy('id')->get(['id', 'status', 'needs_review', 'updated_at'])->map(fn ($r) => (array) $r)->all();

        $this->assertSame(0, Artisan::call('attribution:backfill', ['--execute' => true, '--database' => DB::connection()->getDatabaseName(), '--report' => $report = storage_path('framework/testing/backfill-provenance.json')]));

        $this->assertSame($statusBefore, AttributionBackfill::statusCounts());
        $this->assertSame($rowsBefore, DB::table('archive_recipes')->orderBy('id')->get(['id', 'status', 'needs_review', 'updated_at'])->map(fn ($r) => (array) $r)->all());
        $this->assertSame(0, PublicationPermission::where('status', '<>', 'not_requested')->count());
        $this->assertSame(0, PublicationPermission::where('decided_by_type', 'person')->count());
        $this->assertSame(0, RightsAssessment::where('decided_by_type', 'person')->count());
        $this->assertSame(0, RightsAssessment::where('status', '<>', 'undetermined')->count());
        $this->assertSame(0, ArchiveRecipe::query()->visibleOnSite('web_page')->count() + Recipe::query()->visibleOnSite('web_page')->count());

        $checks = json_decode(File::get($report), true)['checks'];
        File::delete($report);
        foreach (['editorial_status_unchanged', 'every_archive_record_linked_once', 'required_components_created', 'no_decision_in_a_persons_name', 'granted_is_zero', 'cleared_is_zero', 'visible_pages_is_zero', 'legacy_values_match_old_columns', 'old_columns_checksums_unchanged'] as $check) {
            $this->assertTrue($checks[$check]['pass'], $check);
        }
    }

    public function test_templates_never_show_legacy_image_urls(): void
    {
        $hits = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            if (preg_match('/image_url|image_credit|image_license/', $file->getContents())) {
                $hits[] = $file->getRelativePathname();
            }
        }
        $this->assertSame([], $hits, 'A template shows legacy images: an illustrations rights decision would be needed first.');

        $schema = (new \ReflectionMethod(Recipe::class, 'toSchemaOrg'));
        $code = implode('', array_slice(file($schema->getFileName()), $schema->getStartLine() - 1, $schema->getEndLine() - $schema->getStartLine() + 1));
        $this->assertDoesNotMatchRegularExpression('/image_url|image_credit|image_license/', $code);
    }
}
