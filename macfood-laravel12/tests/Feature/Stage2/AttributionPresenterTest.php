<?php

namespace Tests\Feature\Stage2;

use App\Models\BibliographicReview;
use App\Models\BibliographicSource;
use App\Models\Person;
use App\Models\SourceContributor;
use App\Support\Attribution\AttributionPresenter;
use App\Support\Attribution\BibliographicReviewer;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * Plan 2.7: a year is shown only when the edition year is verified by a
 * person; no other date is ever used in its place.
 */
class AttributionPresenterTest extends TestCase
{
    use GrantsPublication;
    use ResetsDatabase;

    private function source(array $attributes = []): BibliographicSource
    {
        return BibliographicSource::create(array_merge([
            'slug' => 'src-'.uniqid(), 'title_full' => 'The Full Title', 'title_short' => 'Short Title',
            'legacy_values' => ['source_year' => ['1861']],
        ], $attributes));
    }

    public function test_verified_edition_year_is_shown(): void
    {
        $source = $this->makeSource(['year' => 1853]);
        $a = AttributionPresenter::forSource($source);

        $this->assertSame(1853, $a->editionYearForDisplay());
        $this->assertSame('1850s', $a->eraKey());
        $this->assertSame(1853, $a->sourceBlock()['year']);
        $this->assertNull($a->sourceBlock()['year_note']);
    }

    public function test_unverified_conflict_missing_and_not_applicable_years_are_never_shown(): void
    {
        $unverified = $this->source(['edition_year' => 1861]);
        $this->assertNull(AttributionPresenter::forSource($unverified)->editionYearForDisplay());
        $this->assertNull(AttributionPresenter::forSource($unverified)->eraKey());

        $conflict = $this->source(['edition_year' => 1887]);
        app(BibliographicReviewer::class)->decide($conflict, 'edition_year', BibliographicReview::CONFLICT, '1887', 'Contents contradict the title page', [], 'Jane Doe');
        $this->assertSame(BibliographicSource::YEAR_CONFLICT, $conflict->fresh()->edition_year_status);
        $this->assertNull(AttributionPresenter::forSource($conflict->fresh())->editionYearForDisplay());

        $this->assertNull(AttributionPresenter::forSource($this->source())->editionYearForDisplay());
        $this->assertNull(AttributionPresenter::forSource(null)->editionYearForDisplay());

        $na = $this->source(['edition_year_status' => BibliographicSource::YEAR_NOT_APPLICABLE]);
        $this->assertNull(AttributionPresenter::forSource($na)->editionYearForDisplay());
        $this->assertNull(AttributionPresenter::forSource($na)->sourceBlock()['year_note']);
    }

    public function test_other_dates_are_never_returned_as_edition_year(): void
    {
        $source = $this->source([
            'first_published_year_stated' => 1859,
            'digitised_on' => '2003-11-01',
            'edition_year' => null,
        ]);
        $person = Person::create(['display_name' => 'Isabella Beeton', 'sort_name' => 'Beeton, Isabella', 'death_year' => 1865]);
        SourceContributor::create(['source_id' => $source->id, 'person_id' => $person->id, 'role' => 'author', 'attribution_status' => 'catalogue']);

        $a = AttributionPresenter::forSource($source->fresh());
        $this->assertNull($a->editionYearForDisplay());
        $block = json_encode($a->sourceBlock());
        foreach (['1859', '1865', '2003', '1861'] as $year) {
            $this->assertStringNotContainsString($year, $block);
        }
    }

    public function test_a_flag_without_the_verified_status_is_not_enough(): void
    {
        // The model refuses an inconsistent pair, so the presenter never sees one.
        $this->expectException(\LogicException::class);
        $this->source(['edition_year' => 1861])->forceFill(['edition_year_verified' => true])->save();
    }

    public function test_year_status_can_only_be_changed_by_a_decision(): void
    {
        $source = $this->source(['edition_year' => 1861]);
        $this->expectException(\LogicException::class);
        $source->forceFill(['edition_year_status' => 'verified', 'edition_year_verified' => true])->save();
    }

    public function test_author_line_follows_the_attribution_status(): void
    {
        $catalogue = $this->makeSource(['authors' => [['Eliza Leslie', 'catalogue']]]);
        $this->assertSame('Eliza Leslie', AttributionPresenter::forSource($catalogue)->authorLine());
        $this->assertSame(['Eliza Leslie'], AttributionPresenter::forSource($catalogue)->confirmedAuthors());

        $two = $this->makeSource(['authors' => [['F. L. Gillette', 'title_page'], ['Hugo Ziemann', 'title_page']]]);
        $this->assertSame('F. L. Gillette and Hugo Ziemann', AttributionPresenter::forSource($two)->authorLine());

        $attributed = $this->makeSource(['authors' => [['Judith Cohen Montefiore', 'attributed']]]);
        $this->assertSame('attributed to Judith Cohen Montefiore', AttributionPresenter::forSource($attributed)->authorLine());
        $this->assertSame([], AttributionPresenter::forSource($attributed)->confirmedAuthors());

        $unconfirmed = $this->makeSource(['authors' => [['Turabi Efendi', 'unconfirmed']]]);
        $this->assertNull(AttributionPresenter::forSource($unconfirmed)->authorLine());
    }

    public function test_a_process_cannot_verify(): void
    {
        $source = $this->source(['edition_year' => 1861]);
        $this->expectException(\InvalidArgumentException::class);
        BibliographicReview::create([
            'source_id' => $source->id, 'field' => 'edition_year', 'decision' => 'verified', 'decided_value' => '1861',
            'rationale' => 'script', 'evidence_ids' => [], 'reviewer_type' => 'process', 'reviewer' => 'a-script', 'reviewed_at' => now(),
        ]);
    }

    public function test_process_proposal_never_changes_the_year_status(): void
    {
        $source = $this->source();
        app(BibliographicReviewer::class)->propose($source, 'edition_year', '1861', 'From a catalogue record', [], 'v3-attribution-check');

        $fresh = $source->fresh();
        $this->assertSame('unverified', $fresh->edition_year_status);
        $this->assertFalse($fresh->edition_year_verified);
        $this->assertNull($fresh->edition_year);
    }
}
