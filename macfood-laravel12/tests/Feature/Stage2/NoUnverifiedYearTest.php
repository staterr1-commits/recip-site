<?php

namespace Tests\Feature\Stage2;

use App\Models\BibliographicReview;
use App\Models\BibliographicSource;
use App\Models\Person;
use App\Models\PublicationPermission;
use App\Models\SourceContributor;
use App\Support\Attribution\BibliographicReviewer;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * Plan 2.7: for a record whose edition year is unverified (edition_year = 1861
 * stored but not confirmed, legacy source_year 1861), no page output contains
 * that year — card, collection list, recipe page, search, <title>, meta
 * description, Open Graph and JSON-LD — nor any other date of the source.
 */
class NoUnverifiedYearTest extends TestCase
{
    use GrantsPublication;
    use MakesArchiveRecords;
    use ResetsDatabase;

    /** Years that must never appear: unverified edition, first edition, death, digitisation. */
    private const FORBIDDEN = ['1861', '1859', '1865', '2003'];

    private function visibleRecordWithUnverifiedYear(?string $decision = null): void
    {
        $source = $this->makeSource(['title' => 'The Book of Household Management']);
        $source->forceFill(['edition_year' => 1861, 'first_published_year_stated' => 1859, 'digitised_on' => '2003-11-01'])->save();
        if ($decision !== null) {
            app(BibliographicReviewer::class)->decide($source, 'edition_year', $decision, '1861', 'test', [], 'Jane Doe');
        }
        $person = Person::create(['display_name' => 'Isabella Beeton', 'sort_name' => 'Beeton', 'death_year' => 1865]);
        SourceContributor::create(['source_id' => $source->id, 'person_id' => $person->id, 'role' => 'author', 'attribution_status' => 'catalogue']);

        $id = $this->insertArchive(['source_slug' => 'boiled-suet-pudding', 'title' => 'Boiled Suet Pudding', 'title_original' => 'Boiled Suet Pudding']);
        $this->grantPublication(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id, $source->fresh());
    }

    private function assertNoForbiddenYear(string $html, string $where): void
    {
        foreach (self::FORBIDDEN as $year) {
            $this->assertStringNotContainsString($year, $html, "{$year} found in {$where}");
        }
    }

    public function test_unverified_year_is_nowhere(): void
    {
        $this->visibleRecordWithUnverifiedYear();
        $this->assertSame('unverified', BibliographicSource::firstOrFail()->edition_year_status);

        $page = $this->get('/historical-recipes/victorian-britain/boiled-suet-pudding')->assertOk()->assertSee('Boiled Suet Pudding');
        $html = $page->getContent();
        $this->assertNoForbiddenYear($html, 'recipe page');

        preg_match('#<title>(.*?)</title>#s', $html, $title);
        preg_match('#<meta name="description" content="([^"]*)"#', $html, $meta);
        preg_match('#<meta property="og:description" content="([^"]*)"#', $html, $og);
        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $ld);
        $this->assertNotEmpty($title[1] ?? '');
        $this->assertNotEmpty($meta[1] ?? '');
        $this->assertNotEmpty($og[1] ?? '');
        $this->assertNotEmpty($ld[1] ?? '');
        $data = json_decode($ld[1], true);
        $this->assertArrayNotHasKey('datePublished', $data['isBasedOn']);
        $this->assertSame('Isabella Beeton', $data['author']['name']);

        $this->assertNoForbiddenYear($this->get('/historical-recipes/victorian-britain')->assertOk()->assertSee('Boiled Suet Pudding')->getContent(), 'collection list');
        $this->assertNoForbiddenYear($this->get('/search?q=suet')->assertOk()->assertSee('Boiled Suet Pudding')->getContent(), 'search results');
        $this->assertNoForbiddenYear($this->get('/historical-recipes')->assertOk()->getContent(), 'index');
    }

    public function test_conflicting_year_is_nowhere(): void
    {
        $this->visibleRecordWithUnverifiedYear(BibliographicReview::CONFLICT);
        $this->assertSame('conflict', BibliographicSource::firstOrFail()->edition_year_status);

        $this->assertNoForbiddenYear($this->get('/historical-recipes/victorian-britain/boiled-suet-pudding')->assertOk()->getContent(), 'recipe page');
        $this->assertNoForbiddenYear($this->get('/search?q=suet')->assertOk()->getContent(), 'search');
    }

    public function test_once_a_person_verifies_the_year_it_is_shown(): void
    {
        $this->visibleRecordWithUnverifiedYear(BibliographicReview::VERIFIED);

        $this->get('/historical-recipes/victorian-britain/boiled-suet-pudding')->assertOk()
            ->assertSee('Historical recipe · 1861')
            ->assertDontSee('1859')->assertDontSee('1865')->assertDontSee('2003');
        $this->get('/search?q=suet')->assertOk()->assertSee('Historical · 1861');
    }
}
