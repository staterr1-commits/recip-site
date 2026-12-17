<?php

namespace Tests\Feature\Stage2;

use App\Models\ArchiveRecipe;
use App\Models\BibliographicSource;
use App\Models\PublicationPermission;
use App\Models\RightsComponent;
use App\Support\Publication\ComponentProfiles;
use App\Support\Publication\PublicationGate;
use App\Support\Publication\PublicationPermissions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * F1–F3: a source may be published only when it has a component profile and
 * every component that profile requires exists, is present and is cleared.
 * A missing required component, one marked not present, and a source of
 * unknown type are refused — in PHP (evaluate) and in SQL (applyVisibility)
 * alike — never ignored.
 */
class RequiredComponentsTest extends TestCase
{
    use GrantsPublication;
    use MakesArchiveRecords;
    use ResetsDatabase;

    /**
     * A published record of a source with the given components (all cleared),
     * with a granted permission written as a person's decision so that the
     * gate alone is tested.
     *
     * @param  list<string>|null  $components
     */
    private function record(string|false $profile, ?array $components, string $slug): ArchiveRecipe
    {
        $source = $this->makeSource(['title' => "Book {$slug}", 'profile' => $profile, 'components' => $components]);
        $id = $this->insertArchive(['source_slug' => $slug]);
        DB::table('archive_recipes')->where('id', $id)->update(['bibliographic_source_id' => $source->id, 'integrity_status' => 'ok']);
        PublicationPermission::create(['publishable_type' => 'archive_recipe', 'publishable_id' => $id, 'status' => 'granted',
            'rights_assessment_ids' => [], 'decided_by_type' => 'person', 'decided_by' => self::TEST_EDITOR, 'decided_at' => now()]);

        return ArchiveRecipe::findOrFail($id);
    }

    /**
     * @return array{0: bool, 1: list<string>} allowed (PHP and SQL agree on every scope), reasons
     */
    private function verdict(ArchiveRecipe $recipe): array
    {
        $gate = app(PublicationGate::class);
        $allowed = null;
        foreach (PublicationPermission::SCOPES as $scope) {
            $php = $gate->evaluate($recipe->fresh(), $scope)->allowed;
            $sql = ArchiveRecipe::query()->visibleOnSite($scope)->whereKey($recipe->id)->exists();
            $this->assertSame($php, $sql, "PHP and SQL disagree for scope {$scope}");
            $allowed ??= $php;
            $this->assertSame($allowed, $php);
        }

        return [$allowed, $gate->evaluate($recipe->fresh())->reasons];
    }

    public function test_complete_profile_with_every_component_cleared_is_allowed(): void
    {
        foreach (array_keys(ComponentProfiles::profiles()) as $i => $profile) {
            [$allowed, $reasons] = $this->verdict($this->record($profile, null, "complete-{$i}"));
            $this->assertTrue($allowed, "{$profile}: ".implode(', ', $reasons));
        }
    }

    public function test_each_missing_required_component_blocks_publication(): void
    {
        foreach (ComponentProfiles::profiles() as $profile => $required) {
            foreach ($required as $i => $missing) {
                $recipe = $this->record($profile, array_values(array_diff($required, [$missing])), "missing-{$profile}-{$i}");
                [$allowed, $reasons] = $this->verdict($recipe);
                $this->assertFalse($allowed, "{$profile} without {$missing}");
                $this->assertContains("required_component_missing:{$missing}", $reasons);
            }
        }
    }

    public function test_only_the_three_old_backfill_components_cleared_is_refused(): void
    {
        // The case the old gate let through (plan R-1).
        $recipe = $this->record('archive_print_original', ['original_text', 'editorial_additions', 'digital_edition'], 'old-three');

        [$allowed, $reasons] = $this->verdict($recipe);

        $this->assertFalse($allowed);
        foreach (['notes', 'illustrations', 'metadata'] as $name) {
            $this->assertContains("required_component_missing:{$name}", $reasons);
        }
        $this->get('/historical-recipes/victorian-britain/old-three')->assertNotFound();
    }

    public function test_required_component_marked_not_present_blocks_publication(): void
    {
        $recipe = $this->record('archive_print_original', null, 'not-present');
        $this->assertTrue($this->verdict($recipe)[0]);

        RightsComponent::where('source_id', $recipe->bibliographic_source_id)->where('component', 'illustrations')->firstOrFail()
            ->update(['present' => false]);

        [$allowed, $reasons] = $this->verdict($recipe);
        $this->assertFalse($allowed);
        $this->assertContains('required_component_not_present:illustrations', $reasons);
        $this->get('/historical-recipes/victorian-britain/not-present')->assertNotFound();
    }

    public function test_component_outside_the_profile_may_be_marked_not_present(): void
    {
        $recipe = $this->record('archive_print_original', null, 'extra');
        RightsComponent::create(['source_id' => $recipe->bibliographic_source_id, 'component' => 'translation', 'present' => false]);

        $this->assertTrue($this->verdict($recipe)[0]);
    }

    public function test_source_of_unknown_type_is_refused(): void
    {
        // No profile at all, though every component is present and cleared.
        $all = array_values(array_unique(array_merge(...array_values(ComponentProfiles::profiles()))));
        $recipe = $this->record(false, $all, 'no-profile');

        [$allowed, $reasons] = $this->verdict($recipe);
        $this->assertFalse($allowed);
        $this->assertContains('component_profile_unknown', $reasons);

        // A profile assigned, then taken away again.
        $other = $this->record('archive_print_original', null, 'profile-removed');
        $this->assertTrue($this->verdict($other)[0]);
        $slug = BibliographicSource::findOrFail($other->bibliographic_source_id)->slug;
        config()->set('macfood.publication.source_profiles', array_diff_key(config('macfood.publication.source_profiles'), [$slug => true]));

        [$allowed, $reasons] = $this->verdict($other);
        $this->assertFalse($allowed);
        $this->assertContains('component_profile_unknown', $reasons);
    }

    public function test_no_source_is_visible_when_no_profile_is_assigned_at_all(): void
    {
        $recipe = $this->record('archive_print_original', null, 'none-assigned');
        config()->set('macfood.publication.source_profiles', []);

        $this->assertFalse($this->verdict($recipe)[0]);
        $this->assertSame(0, ArchiveRecipe::query()->visibleOnSite(PublicationPermission::SCOPE_LISTING)->count());
    }

    public function test_switching_to_a_stricter_profile_blocks_until_its_extra_component_exists(): void
    {
        $recipe = $this->record('archive_print_original', null, 'translated');
        $slug = BibliographicSource::findOrFail($recipe->bibliographic_source_id)->slug;
        config()->set("macfood.publication.source_profiles.{$slug}", 'archive_print_translation');

        [$allowed, $reasons] = $this->verdict($recipe);
        $this->assertFalse($allowed);
        $this->assertContains('required_component_missing:translation', $reasons);
    }

    public function test_grant_is_refused_while_a_required_component_is_missing(): void
    {
        $source = $this->makeSource(['title' => 'Incomplete', 'components' => ['original_text']]);
        $id = $this->insertArchive(['source_slug' => 'incomplete']);
        DB::table('archive_recipes')->where('id', $id)->update(['bibliographic_source_id' => $source->id, 'integrity_status' => 'ok']);

        $this->expectException(RuntimeException::class);
        app(PublicationPermissions::class)->grant(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id, self::TEST_EDITOR, 'test');
    }

    public function test_configuration_errors_fail_closed(): void
    {
        $profiles = config('macfood.publication.component_profiles');

        config()->set('macfood.publication.component_profiles', $profiles + ['broken' => ['original_text', 'cover_art']]);
        $this->assertThrows(fn () => ComponentProfiles::profiles(), InvalidArgumentException::class);

        config()->set('macfood.publication.component_profiles', $profiles + ['no_text' => ['illustrations']]);
        $this->assertThrows(fn () => ComponentProfiles::profiles(), InvalidArgumentException::class);

        config()->set('macfood.publication.component_profiles', $profiles);
        config()->set('macfood.publication.source_profiles', ['some-book' => 'no_such_profile']);
        $this->assertThrows(fn () => ComponentProfiles::assignments(), InvalidArgumentException::class);

        config()->set('macfood.publication.source_profiles', ['Some-Book' => 'archive_print_original']);
        $this->assertThrows(fn () => ComponentProfiles::assignments(), InvalidArgumentException::class);
    }

    public function test_sources_and_components_are_validated(): void
    {
        $this->assertThrows(fn () => BibliographicSource::create(['slug' => 'Mixed-Case', 'title_full' => 'x', 'title_short' => 'x', 'legacy_values' => []]), LogicException::class);
        $this->assertThrows(fn () => BibliographicSource::create(['slug' => 'trailing-space ', 'title_full' => 'x', 'title_short' => 'x', 'legacy_values' => []]), LogicException::class);

        $source = $this->makeSource(['title' => 'Valid']);
        $this->assertThrows(fn () => RightsComponent::create(['source_id' => $source->id, 'component' => 'cover_art', 'present' => true]), LogicException::class);
        $this->assertThrows(fn () => RightsComponent::create(['source_id' => $source->id, 'component' => 'Notes', 'present' => true]), LogicException::class);
    }
}
