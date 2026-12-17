<?php

namespace Tests\Feature\Stage2;

use App\Models\ArchiveRecipe;
use App\Models\Person;
use App\Models\RightsAssessment;
use App\Models\RightsComponent;
use App\Models\SourceContributor;
use App\Support\Publication\PublicationGate;
use App\Support\Publication\PublicationPermissions;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * Plan 2.7: a legal status is never computed from dates. An author who died in
 * 1828, a verified edition year, an open-access scan or a legacy "public
 * domain" claim do not make a recipe publishable.
 */
class RightsNotDerivedTest extends TestCase
{
    use GrantsPublication;
    use MakesArchiveRecords;
    use ResetsDatabase;

    public function test_old_dates_and_legacy_claims_do_not_publish(): void
    {
        $source = $this->makeSource(['title' => 'The Virginia Housewife', 'year' => 1860, 'cleared' => false, 'link' => 'https://www.gutenberg.org/ebooks/12519']);
        $person = Person::create(['display_name' => 'Mary Randolph', 'sort_name' => 'Randolph, Mary', 'death_year' => 1828]);
        SourceContributor::create(['source_id' => $source->id, 'person_id' => $person->id, 'role' => 'author', 'attribution_status' => 'catalogue']);
        $this->assertTrue($source->fresh()->edition_year_verified);

        $id = $this->insertArchive(['collection' => 'ye-old-american', 'source_slug' => 'gumbo', 'license_claimed' => 'public-domain',
            'rights_basis_us' => 'US: published before 1931', 'rights_basis_eu' => 'EU: E2, author died 1828']);
        DB::table('archive_recipes')->where('id', $id)->update(['bibliographic_source_id' => $source->id, 'integrity_status' => 'ok']);

        $recipe = ArchiveRecipe::findOrFail($id);
        $result = app(PublicationGate::class)->evaluate($recipe);
        $this->assertFalse($result->allowed);
        $this->assertContains('rights_not_cleared:original_text:US', $result->reasons);
        $this->assertSame(0, RightsAssessment::query()->where('status', 'cleared')->count());

        try {
            app(PublicationPermissions::class)->grant('archive_recipe', $id, 'Jane Doe', 'old book');
            $this->fail('Grant must be refused while rights are not cleared.');
        } catch (\RuntimeException) {
        }
        $this->get('/historical-recipes/ye-old-american/gumbo')->assertNotFound();
    }

    public function test_cleared_needs_a_person_a_basis_and_a_written_explanation(): void
    {
        $component = RightsComponent::create(['source_id' => $this->makeSource(['cleared' => false, 'components' => ['original_text']])->id, 'component' => 'notes', 'present' => true]);
        $base = ['component_id' => $component->id, 'jurisdiction' => 'US', 'status' => 'cleared', 'evidence_ids' => [], 'decided_at' => now()];

        foreach ([
            ['decided_by_type' => 'process', 'decided_by' => 'a-script', 'basis' => 'public_domain_assessed', 'basis_text' => 'author died 1828'],
            ['decided_by_type' => 'person', 'decided_by' => 'Jane Doe', 'basis' => 'public_domain_assessed', 'basis_text' => ''],
            ['decided_by_type' => 'person', 'decided_by' => 'Jane Doe', 'basis' => 'none', 'basis_text' => 'because'],
            ['decided_by_type' => 'person', 'decided_by' => '', 'basis' => 'license', 'basis_text' => 'because'],
        ] as $i => $attempt) {
            try {
                RightsAssessment::create($base + $attempt);
                $this->fail("Attempt {$i} must be refused.");
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertSame(0, RightsAssessment::query()->count());
    }

    /**
     * Static check: only RightsAssessor creates rights assessments, and no
     * code that decides rights or publication reads a date of death, an
     * edition year or a legacy year.
     */
    public function test_no_code_path_derives_rights_from_dates(): void
    {
        $creators = [];
        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            $code = $file->getContents();
            if (preg_match('/RightsAssessment::(create|query\(\)->create|insert)|DB::table\(\s*[\'"]rights_assessments[\'"]\s*\)\s*->\s*(insert|update)/', $code)) {
                $creators[] = $file->getRelativePathname();
            }
        }
        $this->assertSame(['Support/Attribution/RightsAssessor.php'], $creators);

        foreach (['Support/Publication', 'Support/Attribution/RightsAssessor.php', 'Console/Commands/RightsAssess.php', 'Models/RightsAssessment.php', 'Models/PublicationPermission.php'] as $path) {
            $files = is_dir(app_path($path)) ? iterator_to_array(Finder::create()->files()->in(app_path($path))->name('*.php')) : [new \SplFileInfo(app_path($path))];
            foreach ($files as $file) {
                $code = file_get_contents($file->getPathname());
                foreach (['death_year', 'birth_year', 'edition_year', 'source_year', 'first_published', 'digitised_on', 'license_claimed', 'rights_basis'] as $field) {
                    $this->assertStringNotContainsString($field, $code, "{$file->getFilename()} must not read {$field}");
                }
            }
        }
    }
}
