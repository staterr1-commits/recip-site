<?php

namespace Tests\Feature\Stage2;

use App\Models\ArchiveRecipe;
use App\Models\BibliographicReview;
use App\Models\BibliographicSource;
use App\Models\PublicationPermission;
use App\Models\RightsAssessment;
use App\Models\RightsComponent;
use App\Support\Attribution\RightsAssessor;
use App\Support\Publication\PublicationGate;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * Append-only decision history, the editorial status rule of ArchiveRecipe and
 * the decision commands (identified person, confirmation, --dry-run).
 */
class DecisionRecordsTest extends TestCase
{
    use GrantsPublication;
    use MakesArchiveRecords;
    use ResetsDatabase;

    public function test_reviews_assessments_and_permissions_cannot_be_edited_or_deleted(): void
    {
        $source = $this->makeSource(['year' => 1853]);
        $review = BibliographicReview::firstOrFail();
        $assessment = RightsAssessment::firstOrFail();
        $id = $this->insertArchive();
        $this->grantPublication('archive_recipe', $id, $source);
        $permission = PublicationPermission::firstOrFail();

        foreach ([
            fn () => $review->update(['decision' => 'unverified']),
            fn () => $review->delete(),
            fn () => $assessment->update(['status' => 'rejected']),
            fn () => $assessment->update(['basis_text' => 'rewritten']),
            fn () => $assessment->delete(),
            fn () => $permission->update(['status' => 'revoked']),
            fn () => $permission->delete(),
        ] as $i => $change) {
            try {
                $change();
                $this->fail("Change {$i} must be refused.");
            } catch (\LogicException) {
            }
        }

        // Revocation fields may be filled once, through the assessor.
        app(RightsAssessor::class)->revoke($assessment->fresh(), 'Jane Doe', 'test');
        $this->expectException(\LogicException::class);
        $assessment->fresh()->forceFill(['revoked_by' => 'Someone Else'])->save();
    }

    public function test_the_model_never_publishes_but_keeps_other_editorial_states(): void
    {
        $id = $this->insertArchive(['status' => 'draft']);
        $recipe = ArchiveRecipe::findOrFail($id);

        $recipe->status = ArchiveRecipe::STATUS_PUBLISHED;
        $recipe->save();
        $this->assertSame('draft', $recipe->fresh()->status);

        $recipe->status = ArchiveRecipe::STATUS_IN_REVIEW;
        $recipe->save();
        $this->assertSame('in_review', $recipe->fresh()->status);

        $recipe->status = 'anything';
        $recipe->save();
        $this->assertSame('draft', $recipe->fresh()->status);
    }

    public function test_review_command_needs_a_person_and_confirmation(): void
    {
        $source = BibliographicSource::create(['slug' => 'beeton', 'title_full' => 'B', 'title_short' => 'B', 'legacy_values' => []]);
        $args = ['source' => 'beeton', '--field' => 'edition_year', '--decision' => 'verified', '--value' => '1861', '--rationale' => 'Title page'];

        $this->assertSame(1, Artisan::call('attribution:review', $args), 'no reviewer');
        $this->assertSame(1, Artisan::call('attribution:review', $args + ['--reviewer' => 'Jane Doe', '--no-interaction' => true]), 'no confirmation');
        $this->assertSame(0, Artisan::call('attribution:review', $args + ['--reviewer' => 'Jane Doe', '--dry-run' => true]));
        $this->assertSame(0, BibliographicReview::count());
        $this->assertFalse($source->fresh()->edition_year_verified);

        $this->assertSame(0, Artisan::call('attribution:review', $args + ['--reviewer' => 'Jane Doe', '--yes' => true]));
        $this->assertTrue($source->fresh()->edition_year_verified);
        $this->assertSame(1861, $source->fresh()->edition_year);
        $this->assertSame('Jane Doe', BibliographicReview::firstOrFail()->reviewer);

        $this->assertSame(1, Artisan::call('attribution:review', ['source' => 'beeton', '--field' => 'edition_year', '--decision' => 'verified',
            '--value' => 'about 1860', '--rationale' => 'x', '--reviewer' => 'Jane Doe', '--yes' => true]), 'not a year');
    }

    public function test_rights_and_publication_commands(): void
    {
        // Every required component cleared by a person except original_text, which the commands below decide.
        $source = $this->makeSource(['cleared' => false]);
        foreach (RightsComponent::where('source_id', $source->id)->where('component', '<>', 'original_text')->get() as $component) {
            $this->clear($component);
        }
        $id = $this->insertArchive();
        DB::table('archive_recipes')->where('id', $id)->update(['bibliographic_source_id' => $source->id, 'integrity_status' => 'ok']);

        $this->assertSame(1, Artisan::call('publication:grant', ['type' => 'archive_recipe', 'id' => $id, '--by' => 'Jane Doe', '--reason' => 'x', '--yes' => true]));
        $this->assertStringContainsString('rights_not_cleared', Artisan::output());

        $assess = fn (array $extra) => Artisan::call('rights:assess', ['source' => $source->slug, 'component' => 'original_text', 'jurisdiction' => 'US', '--status' => 'cleared', '--yes' => true] + $extra);
        $this->assertSame(1, $assess(['--basis' => 'public_domain_assessed', '--basis-text' => 'checked']), 'no person');
        $this->assertSame(1, $assess(['--decided-by' => 'Jane Doe', '--basis' => 'public_domain_assessed']), 'no basis text');
        $this->assertSame(0, $assess(['--decided-by' => 'Jane Doe', '--basis' => 'public_domain_assessed', '--basis-text' => 'checked', '--dry-run' => true]));
        $originalText = RightsComponent::where('source_id', $source->id)->where('component', 'original_text')->firstOrFail();
        $this->assertSame(0, RightsAssessment::where('component_id', $originalText->id)->where('status', 'cleared')->count());

        $this->assertSame(0, $assess(['--decided-by' => 'Jane Doe', '--basis' => 'public_domain_assessed', '--basis-text' => 'Checked by J. Doe']));
        $this->assertSame(0, Artisan::call('rights:assess', ['source' => $source->slug, 'component' => 'original_text', 'jurisdiction' => 'EU', '--status' => 'cleared',
            '--decided-by' => 'Jane Doe', '--basis' => 'public_domain_assessed', '--basis-text' => 'Checked by J. Doe', '--yes' => true]));

        $this->assertSame(0, Artisan::call('publication:grant', ['type' => 'archive_recipe', 'id' => $id, '--by' => 'Jane Doe', '--reason' => 'Approved', '--yes' => true]));
        $this->assertTrue(app(PublicationGate::class)->evaluate(ArchiveRecipe::findOrFail($id))->allowed);
        $this->get('/historical-recipes/victorian-britain/a-test-pudding')->assertOk();

        $us = PublicationGate::currentAssessment($originalText->id, 'US');
        $this->assertSame(0, Artisan::call('rights:revoke', ['assessment' => $us->id, '--by' => 'Jane Doe', '--reason' => 'Doubt', '--yes' => true]));
        $this->get('/historical-recipes/victorian-britain/a-test-pudding')->assertNotFound();
    }
}
