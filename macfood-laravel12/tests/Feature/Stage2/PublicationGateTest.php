<?php

namespace Tests\Feature\Stage2;

use App\Models\ArchiveRecipe;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use App\Models\RightsAssessment;
use App\Models\RightsComponent;
use App\Support\Attribution\RightsAssessor;
use App\Support\Publication\PublicationGate;
use App\Support\Publication\PublicationPermissions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * Plan 2.7: the four independent states. Of the 16 combinations only
 * published + granted + all rights cleared + integrity ok is allowed, and the
 * SQL rule used by listings and search agrees with evaluate() every time.
 */
class PublicationGateTest extends TestCase
{
    use GrantsPublication;
    use MakesArchiveRecords;
    use ResetsDatabase;

    private function build(bool $published, bool $granted, bool $cleared, bool $integrityOk, int $n): ArchiveRecipe
    {
        $source = $this->makeSource(['title' => "Book {$n}", 'cleared' => $cleared]);
        $id = $this->insertArchive(['source_slug' => "combo-{$n}", 'status' => $published ? 'published' : 'draft']);
        DB::table('archive_recipes')->where('id', $id)->update(['bibliographic_source_id' => $source->id, 'integrity_status' => $integrityOk ? 'ok' : 'unchecked']);

        $permissions = app(PublicationPermissions::class);
        if ($granted && $cleared) {
            $permissions->grant(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id, self::TEST_EDITOR, 'test');
        } elseif ($granted) {
            // Granted while rights were cleared, then the rights decision changed:
            // the service blocks it. To test the gate alone, write a granted row
            // through the model (a person) with an empty snapshot.
            PublicationPermission::create(['publishable_type' => 'archive_recipe', 'publishable_id' => $id, 'status' => 'granted',
                'rights_assessment_ids' => [], 'decided_by_type' => 'person', 'decided_by' => self::TEST_EDITOR, 'decided_at' => now()]);
        } else {
            $permissions->recordNotRequested(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id, 'test');
        }

        return ArchiveRecipe::findOrFail($id);
    }

    public function test_only_one_of_sixteen_combinations_is_allowed_and_sql_agrees(): void
    {
        $gate = app(PublicationGate::class);
        $allowed = [];
        $n = 0;
        foreach ([true, false] as $published) {
            foreach ([true, false] as $granted) {
                foreach ([true, false] as $cleared) {
                    foreach ([true, false] as $integrity) {
                        $recipe = $this->build($published, $granted, $cleared, $integrity, ++$n);
                        $result = $gate->evaluate($recipe);
                        $inSql = ArchiveRecipe::query()->visibleOnSite(PublicationPermission::SCOPE_WEB_PAGE)->whereKey($recipe->id)->exists();

                        $this->assertSame($result->allowed, $inSql, "PHP and SQL disagree for combination {$n}");
                        $this->assertSame($result->allowed, $result->reasons === []);
                        if ($result->allowed) {
                            $allowed[] = [$published, $granted, $cleared, $integrity];
                        }
                    }
                }
            }
        }

        $this->assertSame(16, $n);
        $this->assertSame([[true, true, true, true]], $allowed);
    }

    public function test_reasons_name_every_failing_state(): void
    {
        $recipe = $this->build(false, false, false, false, 1);
        $reasons = app(PublicationGate::class)->evaluate($recipe)->reasons;

        $this->assertContains('editorial_status_not_published', $reasons);
        $this->assertContains('integrity_not_ok', $reasons);
        $this->assertContains('permission_not_requested', $reasons);
        $this->assertContains('rights_not_cleared:original_text:US', $reasons);
        $this->assertContains('rights_not_cleared:editorial_additions:EU', $reasons);
    }

    /**
     * @return array<string, array{0: callable}>
     */
    public static function refusals(): array
    {
        return [
            'open needs_review' => [fn (ArchiveRecipe $r) => DB::table('archive_recipes')->where('id', $r->id)->update(['needs_review' => true])],
            'integrity failed' => [fn (ArchiveRecipe $r) => DB::table('archive_recipes')->where('id', $r->id)->update(['integrity_status' => 'failed'])],
            'no source' => [fn (ArchiveRecipe $r) => DB::table('archive_recipes')->where('id', $r->id)->update(['bibliographic_source_id' => null])],
            'withdrawn' => [fn (ArchiveRecipe $r) => DB::table('archive_recipes')->where('id', $r->id)->update(['status' => 'withdrawn'])],
            'later permission revoked' => [fn (ArchiveRecipe $r) => app(PublicationPermissions::class)->revoke('archive_recipe', $r->id, 'Jane Doe', 'test')],
            'later permission pending' => [fn (ArchiveRecipe $r) => PublicationPermission::create(['publishable_type' => 'archive_recipe', 'publishable_id' => $r->id, 'status' => 'pending',
                'rights_assessment_ids' => [], 'decided_by_type' => 'person', 'decided_by' => 'Jane Doe', 'decided_at' => now()])],
            'rights not cleared in EU only' => [function (ArchiveRecipe $r) {
                $c = RightsComponent::query()->where('source_id', $r->fresh()->bibliographic_source_id)->firstOrFail();
                app(RightsAssessor::class)->assess($c, 'EU', RightsAssessment::PENDING_REVIEW, 'none', 'reopened', 'person', 'Jane Doe');
            }],
            'cleared decision revoked' => [function (ArchiveRecipe $r) {
                $c = RightsComponent::query()->where('source_id', $r->fresh()->bibliographic_source_id)->firstOrFail();
                app(RightsAssessor::class)->revoke(PublicationGate::currentAssessment($c->id, 'US'), 'Jane Doe', 'test');
            }],
            'cleared decision expired' => [function (ArchiveRecipe $r) {
                $c = RightsComponent::query()->where('source_id', $r->fresh()->bibliographic_source_id)->firstOrFail();
                app(RightsAssessor::class)->assess($c, 'US', RightsAssessment::CLEARED, 'license', 'licence until 2020', 'person', 'Jane Doe',
                    'X-Licence', [], now()->subYears(10), now()->subYears(5));
            }],
            'cleared decision not yet valid' => [function (ArchiveRecipe $r) {
                $c = RightsComponent::query()->where('source_id', $r->fresh()->bibliographic_source_id)->firstOrFail();
                app(RightsAssessor::class)->assess($c, 'US', RightsAssessment::CLEARED, 'license', 'licence from next year', 'person', 'Jane Doe',
                    'X-Licence', [], now()->addYear());
            }],
            'new present component without decision' => [fn (ArchiveRecipe $r) => RightsComponent::create(['source_id' => $r->fresh()->bibliographic_source_id, 'component' => 'translation', 'present' => true])],
        ];
    }

    #[DataProvider('refusals')]
    public function test_each_single_problem_refuses_in_php_and_sql(callable $break): void
    {
        $recipe = $this->build(true, true, true, true, 1);
        $this->assertTrue(app(PublicationGate::class)->evaluate($recipe)->allowed);

        $break($recipe);
        $recipe = $recipe->fresh();

        $this->assertFalse(app(PublicationGate::class)->evaluate($recipe)->allowed);
        $this->assertFalse(ArchiveRecipe::query()->visibleOnSite(PublicationPermission::SCOPE_WEB_PAGE)->whereKey($recipe->id)->exists());
    }

    public function test_a_component_that_is_not_present_does_not_block(): void
    {
        $recipe = $this->build(true, true, true, true, 1);
        RightsComponent::create(['source_id' => $recipe->bibliographic_source_id, 'component' => 'translation', 'present' => false]);

        $this->assertTrue(app(PublicationGate::class)->evaluate($recipe->fresh())->allowed);
    }

    public function test_scope_is_respected(): void
    {
        $source = $this->makeSource();
        $id = $this->insertArchive();
        $this->grantPublication(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id, $source, ['web_page']);
        $recipe = ArchiveRecipe::findOrFail($id);

        $this->assertTrue(app(PublicationGate::class)->evaluate($recipe, 'web_page')->allowed);
        foreach (['listing', 'search', 'sitemap', 'structured_data'] as $scope) {
            $this->assertFalse(app(PublicationGate::class)->evaluate($recipe, $scope)->allowed, $scope);
            $this->assertFalse(ArchiveRecipe::query()->visibleOnSite($scope)->whereKey($id)->exists(), $scope);
        }
    }

    public function test_grant_is_refused_while_rights_are_not_cleared(): void
    {
        $source = $this->makeSource(['cleared' => false]);
        $id = $this->insertArchive();
        DB::table('archive_recipes')->where('id', $id)->update(['bibliographic_source_id' => $source->id, 'integrity_status' => 'ok']);

        $this->expectException(\RuntimeException::class);
        app(PublicationPermissions::class)->grant('archive_recipe', $id, 'Jane Doe', 'test');
    }

    public function test_only_a_person_can_grant_or_clear(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PublicationPermission::create(['publishable_type' => 'recipe', 'publishable_id' => 1, 'status' => 'granted',
            'rights_assessment_ids' => [], 'decided_by_type' => 'process', 'decided_by' => 'a-script', 'decided_at' => now()]);
    }

    public function test_modern_recipe_without_source_is_never_visible(): void
    {
        $recipe = Recipe::create(['title' => 'Soup', 'slug' => 'soup', 'status' => 'published', 'locale' => 'en']);
        DB::table('recipes')->where('id', $recipe->id)->update(['status' => 'published', 'integrity_status' => 'ok']);

        $result = app(PublicationGate::class)->evaluate($recipe->fresh());
        $this->assertFalse($result->allowed);
        $this->assertContains('source_missing', $result->reasons);
        $this->assertFalse(Recipe::query()->visibleOnSite('web_page')->whereKey($recipe->id)->exists());
    }
}
