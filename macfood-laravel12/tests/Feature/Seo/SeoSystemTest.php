<?php

namespace Tests\Feature\Seo;

use App\Content\Engine\Demand\WikipediaDemandProvider;
use App\Models\ArchiveRecipe;
use App\Models\SeoAuditIssue as I;
use App\Models\SeoSearchPerformance;
use App\Models\User;
use App\Seo\Audit\Checks\InternalLinksCheck;
use App\Seo\Audit\HtmlPage;
use App\Seo\Audit\LocalHttpClient;
use App\Seo\Content\RecipeMarkupQuality;
use App\Seo\Search\SearchExportImporter;
use App\Seo\Search\SearchOpportunities;
use App\Support\Seo\PageJumps;
use App\Support\Seo\PageOneUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\E1\SeoAuditTestCase;

/**
 * The SEO system of 2026-12-23: cuisine aliases (no links to missing cuisine
 * pages), Recipe markup only for records that read as recipes, the heading
 * outline, the internal-link audit, search-console import and opportunities,
 * the free Wikipedia demand signal and the admin SEO workspace.
 */
class SeoSystemTest extends SeoAuditTestCase
{
    private function admin(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['is_admin' => true])->save();

        return $user;
    }

    // --- Cuisine aliases ---------------------------------------------------

    public function test_an_alias_culture_is_shown_on_its_cuisine_page_and_never_linked_to_a_missing_page(): void
    {
        $this->archive('british-pie', overrides: ['culture' => 'british', 'title' => 'Raised Pork Pie', 'title_original' => 'Raised Pork Pie']);
        $this->archive('odd-dish', overrides: ['culture' => 'atlantis', 'title' => 'Sea Cake', 'title_original' => 'Sea Cake']);

        $this->get('/historical-recipes/cuisine/united-kingdom')->assertOk()->assertSee('Raised Pork Pie')
            ->assertDontSee('noindex', false);
        $this->get('/historical-recipes/cuisine/british')->assertRedirect(route('archive-recipes.cuisine', 'united-kingdom'))->assertStatus(301);

        $pie = ArchiveRecipe::query()->where('source_slug', 'british-pie')->firstOrFail();
        $this->get($pie->url())->assertOk()
            ->assertSee('href="'.route('archive-recipes.cuisine', 'united-kingdom').'"', false)
            ->assertDontSee(route('archive-recipes.cuisine', 'british'), false);
        // No cuisine page for an unknown code: the label is plain text, not a dead link.
        $odd = ArchiveRecipe::query()->where('source_slug', 'odd-dish')->firstOrFail();
        $this->get($odd->url())->assertOk()->assertSee('<span class="mf-chip">Atlantis</span>', false)
            ->assertDontSee('/historical-recipes/cuisine/atlantis', false);

        // One sitemap URL per cuisine; the alias is never listed.
        $this->get('/sitemap-pages.xml')->assertOk()
            ->assertSee(route('archive-recipes.cuisine', 'united-kingdom'), false)
            ->assertDontSee('/historical-recipes/cuisine/british', false);
        // The browse filter of the cuisine includes its alias records.
        $this->get('/historical-recipes/browse?culture=united-kingdom')->assertOk()->assertSee('Raised Pork Pie');
    }

    // --- Recipe markup -----------------------------------------------------

    public function test_recipe_markup_needs_real_ingredient_lines_and_names_a_cuisine_not_a_collection(): void
    {
        $this->archive('good-pudding', overrides: ['culture' => 'united-kingdom']);
        $this->archive('household-hints', overrides: [
            'title' => 'Cultivation of Flowers', 'title_original' => 'Cultivation of Flowers',
            'ingredients' => json_encode([
                'some times wash the leaves with a sponge, when the weather is too cold for them',
                'a stronger soil. Roses that are planted round a house, should have a little care',
            ]),
        ]);

        $good = ArchiveRecipe::query()->where('source_slug', 'good-pudding')->firstOrFail();
        $html = $this->get($good->url())->assertOk()->getContent();
        $this->assertStringContainsString('"@type":"Recipe"', $html);
        $this->assertStringContainsString('"recipeCuisine":"British"', $html);
        $this->assertStringNotContainsString('"recipeCuisine":"Victorian Britain"', $html);

        $hints = ArchiveRecipe::query()->where('source_slug', 'household-hints')->firstOrFail();
        $html = $this->get($hints->url())->assertOk()->getContent();
        $this->assertStringNotContainsString('"@type":"Recipe"', $html);
        $this->assertStringContainsString('"@type":"BreadcrumbList"', $html, 'the page keeps its breadcrumbs');

        $this->assertTrue(RecipeMarkupQuality::ingredientsLookFragmented([]));
        $this->assertFalse(RecipeMarkupQuality::ingredientsLookFragmented(['2 eggs', 'a pinch of salt']));

        // The audit names the reason instead of reporting a template bug.
        $run = $this->audit();
        $this->assertSame(I::WARNING, $this->issues($run, 'recipe_markup_withheld')->sole()->severity);
        $this->assertCount(0, $this->issues($run, 'structured_data_missing'));
    }

    // --- Headings, links, thin content ------------------------------------

    public function test_the_main_content_starts_with_its_h1_and_the_menu_has_no_headings(): void
    {
        $id = $this->archive('outline-pudding');
        $page = HtmlPage::parse($this->get(ArchiveRecipe::findOrFail($id)->url())->getContent());
        $this->assertSame(1, $page->headings[0][0], 'first heading inside <main> is the h1');
        $this->assertGreaterThan(30, $page->mainWords);

        $html = $this->get('/')->getContent();
        $this->assertStringContainsString('<p class="mf-mnav-h" id="mf-menu-explore">Explore</p>', $html);
        $browse = HtmlPage::parse($this->get('/historical-recipes/browse')->getContent());
        $levels = array_column($browse->headings, 0);
        $this->assertSame(1, $levels[0]);
        $this->assertSame(2, $levels[1], 'the filter group has an h2 before its h3 facets');
    }

    public function test_the_audit_follows_internal_links_and_finds_no_dead_ends_on_a_healthy_site(): void
    {
        $this->archive('linked-one', overrides: ['culture' => 'italian']);
        $this->archive('linked-two', overrides: ['culture' => 'italy']);
        $run = $this->audit();

        $this->assertSame('e1.2', $run->algorithm_version);
        $this->assertCount(0, $this->issues($run, 'broken_internal_link'));
        $this->assertCount(0, $this->issues($run, 'link_graph_incomplete'));
        $this->assertCount(0, $this->issues($run, 'orphan_page'));
        $this->assertCount(0, $this->issues($run, 'heading_level_skip'));
    }

    public function test_link_normalisation_keeps_only_pages_of_this_site(): void
    {
        $from = url('/historical-recipes/victorian-britain');
        $this->assertSame(url('/historical-recipes/victorian-britain?page=2'), InternalLinksCheck::normalize('?page=2', $from));
        $this->assertSame(url('/about'), InternalLinksCheck::normalize('/about#team', $from));
        $this->assertSame(rtrim(url('/'), '/').'/', InternalLinksCheck::normalize(url('/'), $from));
        $this->assertNull(InternalLinksCheck::normalize('https://example.org/x', $from));
        $this->assertNull(InternalLinksCheck::normalize('mailto:a@b.c', $from));
        $this->assertNull(InternalLinksCheck::normalize('/admin/catalog', $from));
        $this->assertNull(InternalLinksCheck::normalize('/search?q=pie', $from));
    }

    public function test_page_one_has_a_single_address_and_short_titles_say_what_the_page_is(): void
    {
        $this->assertSame('https://x.test/a', PageOneUrl::strip('https://x.test/a?page=1'));
        $this->assertSame('https://x.test/a?culture=italy', PageOneUrl::strip('https://x.test/a?culture=italy&page=1'));
        $this->assertSame('https://x.test/a?page=2', PageOneUrl::strip('https://x.test/a?page=2'));
        $this->assertNull(PageOneUrl::strip(null));

        foreach (range(1, 30) as $i) {
            $this->archive("p-{$i}", overrides: ['title' => sprintf('Pudding %02d', $i), 'title_original' => sprintf('Pudding %02d', $i)]);
        }
        $html = $this->get('/historical-recipes/victorian-britain?page=2')->assertOk()->getContent();
        $this->assertStringNotContainsString('page=1"', $html);
        $this->assertStringContainsString('href="'.route('archive-recipes.collection', 'victorian-britain').'" rel="prev"', $html);

        $one = ArchiveRecipe::query()->where('source_slug', 'p-1')->firstOrFail();
        $this->get($one->url())->assertSee('<title>Pudding 01 — historical recipe | MacFood</title>', false);
    }

    public function test_long_lists_keep_every_page_within_five_clicks_of_the_first(): void
    {
        $this->assertSame([], PageJumps::for(1, 8));
        $this->assertContains(220, PageJumps::for(1, 225));
        foreach ([12, 225, 1000] as $last) {
            $depth = [1 => 0];
            $queue = [1];
            while ($queue !== []) {
                $c = array_shift($queue);
                foreach (array_merge([$c - 1, $c + 1, $last], PageJumps::for($c, $last)) as $p) {
                    if ($p >= 1 && $p <= $last && ! isset($depth[$p])) {
                        $depth[$p] = $depth[$c] + 1;
                        $queue[] = $p;
                    }
                }
            }
            $this->assertCount($last, $depth);
            $this->assertLessThanOrEqual(5, max($depth), "list of {$last} pages");
        }
    }

    public function test_audit_renders_are_not_rate_limited_but_visitors_are(): void
    {
        $internal = Request::create('/historical-recipes/browse');
        $internal->attributes->set(LocalHttpClient::INTERNAL_ATTRIBUTE, true);
        $visitor = Request::create('/historical-recipes/browse');
        // A header cannot set the attribute.
        $visitor->headers->set(LocalHttpClient::INTERNAL_ATTRIBUTE, '1');

        $limiter = RateLimiter::limiter('listing');
        $this->assertSame(PHP_INT_MAX, $limiter($internal)->maxAttempts);
        $this->assertSame((int) config('macfood.rate_limits.listing'), $limiter($visitor)->maxAttempts);
    }

    // --- Search performance --------------------------------------------------

    private function gscZip(): string
    {
        $path = sys_get_temp_dir().'/gsc-'.bin2hex(random_bytes(6)).'.zip';
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('Queries.csv', "\u{FEFF}Top queries,Clicks,Impressions,CTR,Position\n".
            "test pudding recipe,3,120,2.5%,7.4\n".
            "how to make pork pie,0,80,0%,35\n".
            "lobster thermidor,0,40,0%,48\n".
            "tiny query,0,2,0%,9\n");
        $zip->addFromString('Pages.csv', "Top pages,Clicks,Impressions,CTR,Position\n".
            url('/historical-recipes/victorian-britain/test-pudding').",1,400,0.25%,3.1\n");
        $zip->close();

        return $path;
    }

    public function test_a_search_console_export_is_imported_and_turned_into_work(): void
    {
        $this->archive('test-pudding', overrides: ['title' => 'Test Pudding', 'title_original' => 'Test Pudding']);
        $this->archive('pork-pie-draft', visible: false, overrides: ['title' => 'Pork Pie', 'title_original' => 'Pork Pie', 'status' => ArchiveRecipe::STATUS_DRAFT]);
        $zip = $this->gscZip();

        $this->artisan('seo:search:import', ['file' => $zip, '--from' => '2027-01-01', '--to' => '2027-01-28'])->assertSuccessful();
        $this->assertSame(5, SeoSearchPerformance::query()->count());
        // The same period again replaces, it does not duplicate.
        $this->artisan('seo:search:import', ['file' => $zip, '--from' => '2027-01-01', '--to' => '2027-01-28'])->assertSuccessful();
        $this->assertSame(5, SeoSearchPerformance::query()->count());
        $this->assertEqualsWithDelta(0.025, SeoSearchPerformance::query()->where('item', 'test pudding recipe')->value('ctr'), 0.0001);

        $o = (new SearchOpportunities(['min_impressions' => 10, 'low_ctr_min_impressions' => 50]))->build();
        $this->assertSame(['test pudding recipe'], array_column($o['striking'], 'query'));
        $this->assertSame('Test Pudding', $o['striking'][0]['published_matches'][0]['title']);
        $gaps = collect($o['gaps'])->keyBy('query');
        $this->assertStringStartsWith('Publish: 1 draft', $gaps['how to make pork pie']['action']);
        $this->assertStringStartsWith('Write or source', $gaps['lobster thermidor']['action']);
        $this->assertFalse($gaps->has('tiny query'), 'below the impressions threshold');
        $this->assertCount(1, $o['low_ctr']);

        $this->artisan('seo:opportunities')->assertSuccessful();
        $this->artisan('seo:search:import', ['file' => $zip])->assertFailed();
        unlink($zip);
    }

    public function test_csv_formats_and_intent_rules(): void
    {
        [$dim, $rows] = SearchExportImporter::parse("Keyword,Clicks,Impressions,CTR,Position\n\"apple pie, old\",1,\"1,200\",0.05,4\n");
        $this->assertSame(SeoSearchPerformance::DIMENSION_QUERY, $dim);
        $this->assertSame(['item' => 'apple pie, old', 'clicks' => 1, 'impressions' => 1200, 'ctr' => 0.05, 'position' => 4.0], $rows[0]);
        $this->expectException(\InvalidArgumentException::class);
        SearchExportImporter::parse("Country,Clicks\nUA,1\n");
    }

    public function test_search_intent_rules(): void
    {
        $this->assertStringStartsWith('how-to', SearchOpportunities::intent('how to make seed cake'));
        $this->assertStringStartsWith('informational', SearchOpportunities::intent('history of plum pudding'));
        $this->assertStringStartsWith('hub', SearchOpportunities::intent('british recipes from 1861'));
        $this->assertStringStartsWith('collection', SearchOpportunities::intent('christmas pudding recipes'));
        $this->assertStringStartsWith('recipe', SearchOpportunities::intent('seed cake'));
        $this->assertSame(['seed', 'cake'], SearchOpportunities::terms('Old fashioned seed cake recipe'));
    }

    // --- Free demand signal --------------------------------------------------

    public function test_wikipedia_demand_is_free_labelled_and_read_from_page_views(): void
    {
        Http::fake([
            'en.wikipedia.org/*' => function ($request) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY), $q);
                if (($q['list'] ?? '') === 'search') {
                    return Http::response(['query' => ['search' => $q['srsearch'] === 'veal' ? [['title' => 'Veal (meat)']] : []]]);
                }
                $pages = [];
                foreach (explode('|', $q['titles']) as $t) {
                    $pages[] = match ($t) {
                        'Potato soup' => ['title' => $t, 'pageviews' => ['2026-12-01' => 100, '2026-12-02' => null, '2026-12-03' => 50]],
                        'Veal (meat)' => ['title' => $t, 'pageviews' => ['2026-12-01' => 7]],
                        default => ['title' => $t, 'missing' => true],
                    };
                }

                return Http::response(['query' => ['pages' => $pages]]);
            },
        ]);
        $p = new WikipediaDemandProvider(['days' => 60, 'pause_ms' => 0]);
        $this->assertFalse($p->paid());
        $this->assertSame(0.0, $p->estimate(1000));
        $this->assertSame('potato soup', WikipediaDemandProvider::topic('historical potato soup recipes'));

        $r = $p->volumes(['historical potato soup recipes', 'historical veal recipes', 'historical zzz recipes']);
        $this->assertSame('WIKIPEDIA_PAGEVIEWS', $r['label']);
        $this->assertSame(0.0, $r['cost_usd']);
        $this->assertSame(150, $r['rows']['historical potato soup recipes']['volume']);
        $this->assertSame(7, $r['rows']['historical veal recipes']['volume']);
        $this->assertSame('Veal (meat)', $r['rows']['historical veal recipes']['article']);
        $this->assertNull($r['rows']['historical zzz recipes']['volume'], 'unknown stays unknown');
        // 1 batch of titles, 2 searches (veal, zzz), 1 batch for the found title.
        $this->assertSame(4, $p->requests);
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://en.wikipedia.org/w/api.php') && $request->hasHeader('User-Agent'));
    }

    public function test_wikipedia_rate_limit_stops_the_run_without_guessing(): void
    {
        Http::fake(['en.wikipedia.org/*' => Http::response('Too many requests', 429, ['Retry-After' => '1'])]);
        $p = new WikipediaDemandProvider(['pause_ms' => 0]);
        $r = $p->volumes(['historical potato soup recipes']);
        $this->assertTrue($p->rateLimited);
        $this->assertNull($r['rows']['historical potato soup recipes']['volume']);
    }

    // --- Admin workspace -----------------------------------------------------

    public function test_the_admin_seo_workspace_and_the_record_panel(): void
    {
        $id = $this->archive('panel-pudding');
        $this->audit();

        $this->get('/admin/seo')->assertRedirect();
        $this->actingAs(User::factory()->create())->get('/admin/seo')->assertForbidden();

        $admin = $this->admin();
        $this->actingAs($admin)->get('/admin/seo')->assertOk()
            ->assertSee('Technical audit')->assertSee('Recommendations waiting for a decision')
            ->assertSee('No search data yet')->assertSee('Topic clusters to fill next');
        $this->actingAs($admin)->get('/admin/seo/findings')->assertOk()->assertSee('SEO findings');
        $this->actingAs($admin)->get(route('admin.catalog.show', $id))->assertOk()
            ->assertSee('Search (SEO)')->assertSee('Recipe markup is output')->assertSee('Last audit');
    }
}
