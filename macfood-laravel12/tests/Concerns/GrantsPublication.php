<?php

namespace Tests\Concerns;

use App\Models\BibliographicReview;
use App\Models\BibliographicSource;
use App\Models\PublicationPermission;
use App\Models\RightsAssessment;
use App\Models\RightsComponent;
use App\Support\Attribution\BibliographicReviewer;
use App\Support\Attribution\RightsAssessor;
use App\Support\Publication\ComponentProfiles;
use App\Support\Publication\PublicationGate;
use App\Support\Publication\PublicationPermissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Test fixtures only: makes a record pass the publication gate the way a
 * person would — rights cleared with rights:assess, permission granted with
 * publication:grant — through the real services, never by writing the
 * decision tables directly.
 */
trait GrantsPublication
{
    protected const TEST_EDITOR = 'Test Editor';

    /**
     * A source with present components, optionally with a verified edition
     * year and authors decided by a person.
     *
     * The source gets a component profile (default archive_print_original,
     * false for none) assigned in the test's configuration, and by default
     * every component that profile requires.
     *
     * @param  array{title?: string, year?: ?int, year_decision?: string, authors?: list<array{0: string, 1: string}>, link?: ?string, components?: list<string>, cleared?: bool, profile?: string|false}  $o
     */
    protected function makeSource(array $o = []): BibliographicSource
    {
        $title = $o['title'] ?? 'A Test Cookery Book';
        $source = BibliographicSource::create([
            'slug' => Str::slug($title).'-'.Str::lower(Str::random(6)),
            'title_full' => $title,
            'title_short' => $title,
            'title_source' => 'title_page',
            'digital_copy_provider' => isset($o['link']) ? 'Project Gutenberg' : null,
            'digital_copy_url' => $o['link'] ?? null,
            'transcription_layer' => $o['layer'] ?? null,
            'legacy_values' => ['note' => 'test fixture'],
        ]);

        $reviewer = app(BibliographicReviewer::class);
        if (array_key_exists('year', $o) && $o['year'] !== null) {
            $reviewer->decide($source, 'edition_year', $o['year_decision'] ?? BibliographicReview::VERIFIED, (string) $o['year'], 'Test: title page', [], self::TEST_EDITOR);
        }
        foreach ($o['authors'] ?? [] as [$name, $status]) {
            $reviewer->decide($source, 'author', BibliographicReview::VERIFIED, $name, 'Test: catalogue', [], self::TEST_EDITOR, $status);
        }

        $profile = $o['profile'] ?? 'archive_print_original';
        if ($profile !== false) {
            config()->set('macfood.publication.source_profiles.'.$source->slug, $profile);
        }

        foreach ($o['components'] ?? ($profile !== false ? ComponentProfiles::components($profile) : ['original_text']) as $name) {
            $component = RightsComponent::create(['source_id' => $source->id, 'component' => $name, 'present' => true]);
            if ($o['cleared'] ?? true) {
                $this->clear($component);
            }
        }

        return $source->fresh();
    }

    protected function clear(RightsComponent $component, ?array $jurisdictions = null): void
    {
        foreach ($jurisdictions ?? PublicationGate::requiredJurisdictions() as $jurisdiction) {
            app(RightsAssessor::class)->assess($component, $jurisdiction, RightsAssessment::CLEARED, 'public_domain_assessed',
                'Test fixture: decision recorded by a person.', 'person', self::TEST_EDITOR);
        }
    }

    /**
     * Links the record to the source, marks integrity ok and grants publication.
     *
     * @param  list<string>|null  $scopes
     */
    protected function grantPublication(string $type, int $id, BibliographicSource $source, ?array $scopes = null): void
    {
        $table = $type === PublicationPermission::TYPE_ARCHIVE_RECIPE ? 'archive_recipes' : 'recipes';
        DB::table($table)->where('id', $id)->update(['bibliographic_source_id' => $source->id, 'integrity_status' => 'ok']);
        app(PublicationPermissions::class)->grant($type, $id, self::TEST_EDITOR, 'Test fixture', $scopes);
    }

    /**
     * Test fixture only: sets the editorial status "published" directly. The
     * application can publish only through EditorialDecisions (editorial:publish);
     * a model save always stores "draft".
     */
    protected function setPublishedStatus(string $type, int $id): void
    {
        $table = $type === PublicationPermission::TYPE_ARCHIVE_RECIPE ? 'archive_recipes' : 'recipes';
        DB::table($table)->where('id', $id)->update(['status' => 'published']);
    }

    /**
     * One shared, fully cleared source per test for records whose source does not matter.
     */
    protected function defaultSource(): BibliographicSource
    {
        return $this->defaultTestSource ??= $this->makeSource();
    }

    protected function makeVisible(string $type, int $id, ?BibliographicSource $source = null): void
    {
        $this->grantPublication($type, $id, $source ?? $this->defaultSource());
    }

    protected ?BibliographicSource $defaultTestSource = null;
}
