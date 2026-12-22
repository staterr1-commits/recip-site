<?php

namespace Tests\Feature\E1;

use App\Models\Category;
use App\Models\Cuisine;
use App\Models\PublicationPermission;
use App\Models\SeoAuditIssue as I;
use App\Models\SeoAuditRun;
use App\Seo\Audit\AuditContext;
use App\Seo\Audit\Checks\IndexingCheck;
use App\Seo\Audit\Checks\StructuredDataCheck;
use App\Seo\Audit\GateSnapshot;
use App\Seo\Audit\HtmlPage;
use App\Seo\Audit\LocalHttpClient;
use App\Seo\Audit\PageTarget;
use App\Seo\Audit\RenderedPage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Stage E1 — the five check groups, each with a finding it must report and a
 * case it must leave alone, and the not_verified cases.
 */
class SeoAuditChecksTest extends SeoAuditTestCase
{
    private const WEB = PublicationPermission::SCOPE_WEB_PAGE;

    private const SITEMAP = PublicationPermission::SCOPE_SITEMAP;

    private const LISTING = PublicationPermission::SCOPE_LISTING;

    /**
     * Replaces the page at $uri (and keeps its route name) for this test.
     */
    private function serve(string $uri, string $name, string $body, string $type = 'text/html; charset=UTF-8'): void
    {
        Route::get($uri, fn () => response($body, 200, ['Content-Type' => $type]))->name($name);
        Route::getRoutes()->refreshNameLookups();
    }

    private function html(string $head, string $body = '<h1>Heading</h1>'): string
    {
        return "<!DOCTYPE html><html lang=\"en\"><head><meta charset=\"utf-8\">{$head}</head><body><main>{$body}</main></body></html>";
    }

    private function headTags(string $title, string $url, string $robots = 'index,follow', string $description = 'A description of this page that is long enough for the guideline.'): string
    {
        return "<title>{$title}</title><meta name=\"description\" content=\"{$description}\"><meta name=\"robots\" content=\"{$robots}\"><link rel=\"canonical\" href=\"{$url}\">";
    }

    /**
     * @param  list<string>  $codes
     */
    private function assertCodes(SeoAuditRun $run, string $group, array $codes, string $severity): void
    {
        $found = $run->issues()->where('check_group', $group)->where('severity', $severity)->pluck('check_code')->unique()->sort()->values()->all();
        foreach ($codes as $code) {
            $this->assertContains($code, $found, "{$group}: expected {$severity} {$code}");
        }
    }

    private function context(array $pages): AuditContext
    {
        $context = new AuditContext(new LocalHttpClient(app()), GateSnapshot::read(), (array) config('seo_ai.audit'));
        $context->pages = $pages;

        return $context;
    }

    // Group 1 — robots meta against the publication gate

    public function test_indexing_follows_the_gate_on_a_consistent_site(): void
    {
        $soups = Category::create(['name' => 'Soups', 'slug' => 'soups']);
        Category::create(['name' => 'Empty', 'slug' => 'empty']);
        $visible = $this->recipe('barley-soup');
        DB::table('recipes')->where('id', $visible->id)->update(['category_id' => $soups->id]);
        $this->recipe('page-only-soup', true, [self::WEB, self::LISTING]);
        $this->recipe('draft-soup', false);
        $this->archive('draft-pie', false);

        $run = $this->audit();

        $this->assertSame([], $this->issues($run)->where('check_group', I::GROUP_INDEXING)->pluck('check_code')->all(),
            'page-only recipe is noindex, the empty category is noindex, drafts answer 404');
        $this->assertSame(SeoAuditRun::STATUS_COMPLETED, $run->status);
    }

    public function test_an_indexable_page_the_gate_keeps_out_of_the_sitemap_is_critical(): void
    {
        $id = $this->archive('page-only-pie', true, [self::WEB]);

        $issue = $this->issues($this->audit(), 'indexable_without_gate_permission')->sole();

        $this->assertSame(I::CRITICAL, $issue->severity);
        $this->assertSame('archive_recipe:'.$id, $issue->subject_key);
        $this->assertSame('entity', $issue->subject_type);
        $this->assertNotSame('', $issue->recommendation);
    }

    public function test_noindex_on_a_public_page_and_a_missing_robots_tag_are_reported(): void
    {
        $this->serve('/about', 'about', $this->html($this->headTags('About MacFood here', route('about'), 'noindex,follow')));
        $this->serve('/terms', 'terms', $this->html('<title>Terms of use here</title><link rel="canonical" href="'.route('terms').'">'));

        $run = $this->audit();

        $this->assertSame(route('about'), $this->issues($run, 'noindex_on_indexable_page')->sole()->subject_key);
        $this->assertSame(route('terms'), $this->issues($run, 'robots_meta_missing')->sole()->subject_key);
    }

    public function test_a_reachable_refused_record_and_an_unparsed_page(): void
    {
        $context = $this->context([
            new RenderedPage(new PageTarget('http://localhost/recipes/x', PageTarget::KIND_HIDDEN, 'recipe:7', false), 200, '', HtmlPage::parse('<html><body>x</body></html>')),
            new RenderedPage(new PageTarget('http://localhost/recipes/y', PageTarget::KIND_HIDDEN, 'recipe:8', false), 404, '', HtmlPage::parse('')),
            new RenderedPage(new PageTarget('http://localhost/recipes/z', PageTarget::KIND_RECIPE, 'recipe:9', true, false), 200, '', HtmlPage::parse('')),
            new RenderedPage(new PageTarget('http://localhost/recipes/w', PageTarget::KIND_RECIPE, 'recipe:10', true, false), 500, '', HtmlPage::parse('')),
        ]);

        (new IndexingCheck)->run($context);
        $issues = collect($context->issues())->keyBy('check_code');

        $this->assertSame(['recipe:7', I::CRITICAL], [$issues['gate_refused_page_reachable']['subject_key'], $issues['gate_refused_page_reachable']['severity']]);
        $this->assertSame(['recipe:9', I::NOT_VERIFIED], [$issues['html_not_parsed']['subject_key'], $issues['html_not_parsed']['severity']]);
        $this->assertSame(['recipe:10', I::CRITICAL], [$issues['page_unavailable']['subject_key'], $issues['page_unavailable']['severity']]);
        $this->assertCount(3, $issues, 'the 404 of a refused record is correct');
    }

    public function test_pages_and_refused_records_beyond_the_limits_are_not_verified(): void
    {
        $this->recipe('barley-soup');
        $this->recipe('draft-one', false);
        $this->recipe('draft-two', false);
        $this->recipe('draft-three', false);
        config()->set('seo_ai.audit.hidden_probe_limit', 1);

        $run = $this->audit(['max_pages' => 2]);

        $limit = $this->issues($run, 'page_limit_reached')->sole();
        $this->assertSame(I::NOT_VERIFIED, $limit->severity);
        $this->assertSame(8, $limit->details['skipped'], '9 public pages + 1 recipe, 2 rendered');
        $probe = $this->issues($run, 'hidden_records_not_probed')->sole();
        $this->assertSame(I::NOT_VERIFIED, $probe->severity);
        $this->assertSame(['probed' => 1, 'refused_records' => 3], $probe->details);
        $this->assertSame(2 + 1 + 4, $run->pages_checked, '2 pages, 1 probe, robots.txt, sitemap index, pages and recipes files');
    }

    // Group 2 — robots.txt and sitemap

    public function test_the_real_robots_and_sitemap_have_no_critical_issue(): void
    {
        $this->recipe('barley-soup');
        $this->archive('mutton-pie');

        $run = $this->audit();

        $this->assertSame(0, $run->issues()->where('check_group', I::GROUP_ROBOTS_SITEMAP)->where('severity', I::CRITICAL)->count());
        $this->assertSame([], $this->issues($run, 'sitemap_missing_record')->all());
        $this->assertSame([], $this->issues($run, 'sitemap_gate_forbidden')->all());
    }

    public function test_robots_txt_blocking_the_site_without_a_sitemap(): void
    {
        $this->serve('/robots.txt', 'robots', "User-agent: *\nDisallow: /\n", 'text/plain; charset=UTF-8');

        $run = $this->audit();

        $this->assertCodes($run, I::GROUP_ROBOTS_SITEMAP, ['robots_blocks_site'], I::CRITICAL);
        $this->assertCodes($run, I::GROUP_ROBOTS_SITEMAP, ['robots_sitemap_missing'], I::WARNING);
    }

    public function test_an_invalid_sitemap_is_critical(): void
    {
        $this->serve('/sitemap.xml', 'sitemap', '<?xml version="1.0"?><urlset><url><loc>http://localhost/</loc>', 'application/xml');

        $this->assertCodes($this->audit(), I::GROUP_ROBOTS_SITEMAP, ['sitemap_invalid_xml'], I::CRITICAL);
    }

    public function test_sitemap_urls_are_checked_against_the_gate(): void
    {
        $listed = $this->recipe('barley-soup');
        $this->recipe('forgotten-soup');
        $draft = $this->recipe('draft-soup', false);
        $locs = [route('recipes.show', $listed), route('recipes.show', $listed), route('recipes.show', $draft), 'http://localhost/no-such-page', 'https://example.org/elsewhere', route('search')];
        $xml = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .implode('', array_map(fn ($u) => "<url><loc>{$u}</loc></url>", $locs)).'</urlset>';
        $this->serve('/sitemap.xml', 'sitemap', $xml, 'application/xml');

        $run = $this->audit();

        $this->assertSame(route('recipes.show', $listed), $this->issues($run, 'sitemap_duplicate_url')->sole()->subject_key);
        $this->assertSame('recipe:'.$draft->id, $this->issues($run, 'sitemap_gate_forbidden')->sole()->subject_key);
        $this->assertSame('http://localhost/no-such-page', $this->issues($run, 'sitemap_url_unknown')->sole()->subject_key);
        $this->assertSame('https://example.org/elsewhere', $this->issues($run, 'sitemap_url_not_local')->sole()->subject_key);
        $this->assertSame(I::WARNING, $this->issues($run, 'sitemap_missing_record')->sole()->severity);
        $this->assertCount(2, $this->issues($run, 'sitemap_url_disallowed')->merge($this->issues($run, 'sitemap_non_content_url')), 'search: disallowed and not content');
        $this->assertSame(I::CRITICAL, $this->issues($run, 'sitemap_gate_forbidden')->sole()->severity);
    }

    public function test_an_external_sitemap_file_is_not_fetched_and_not_verified(): void
    {
        $xml = '<?xml version="1.0"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>https://cdn.example.org/s.xml</loc></sitemap></sitemapindex>';
        $this->serve('/sitemap.xml', 'sitemap', $xml, 'application/xml');

        $run = $this->audit();

        $this->assertCodes($run, I::GROUP_ROBOTS_SITEMAP, ['sitemap_file_not_local'], I::CRITICAL);
        $this->assertCodes($run, I::GROUP_ROBOTS_SITEMAP, ['sitemap_file_not_checked'], I::NOT_VERIFIED);
    }

    // Group 3 — title, description, canonical, H1

    public function test_meta_tags_presence_and_counts(): void
    {
        $this->serve('/about', 'about', $this->html(
            '<meta name="robots" content="index,follow"><link rel="canonical" href="http://localhost/about"><link rel="canonical" href="http://localhost/x">',
            '<p>No heading</p>'
        ));

        $run = $this->audit();
        $about = fn (string $code) => $this->issues($run, $code)->where('subject_key', route('about'));

        $this->assertSame(I::CRITICAL, $about('title_missing')->sole()->severity);
        $this->assertSame(I::CRITICAL, $about('canonical_multiple')->sole()->severity);
        $this->assertSame(I::WARNING, $about('description_missing')->sole()->severity);
        $this->assertSame(I::WARNING, $about('h1_missing')->sole()->severity);
    }

    public function test_duplicate_titles_and_descriptions_among_indexable_pages(): void
    {
        $same = 'One shared title for both';
        $this->serve('/privacy-policy', 'privacy', $this->html($this->headTags($same, route('privacy'))));
        $this->serve('/terms', 'terms', $this->html($this->headTags($same, 'https://example.org/terms')));
        $this->serve('/about', 'about', $this->html($this->headTags('About title', route('about'), 'noindex,follow')).'<!-- -->');

        $run = $this->audit();

        $title = $this->issues($run, 'title_duplicate')->where('details.value', $same)->sole();
        $this->assertEqualsCanonicalizing([route('privacy'), route('terms')], $title->details['urls']);
        $description = $this->issues($run, 'description_duplicate')->where('details.value', 'A description of this page that is long enough for the guideline.')->sole();
        $this->assertEqualsCanonicalizing([route('privacy'), route('terms')], $description->details['urls'], 'the noindex page is not counted');
        $this->assertSame(route('terms'), $this->issues($run, 'canonical_not_local')->sole()->subject_key);
    }

    public function test_duplicates_on_noindex_pages_are_ignored_and_lengths_are_info(): void
    {
        $long = str_repeat('Long title ', 10);
        $this->serve('/privacy-policy', 'privacy', $this->html($this->headTags('Same', route('privacy'), 'noindex')));
        $this->serve('/terms', 'terms', $this->html($this->headTags('Same', route('terms'), 'noindex')));
        $this->serve('/about', 'about', $this->html($this->headTags($long, route('about'))));

        $run = $this->audit();

        $this->assertSame([], $this->issues($run, 'title_duplicate')->where('details.value', 'Same')->all());
        $lengths = $this->issues($run, 'title_length')->pluck('severity', 'subject_key');
        $this->assertSame(I::INFO, $lengths[route('about')]);
        $this->assertSame(I::INFO, $lengths[route('terms')], '"Same" is shorter than 10 characters');
    }

    // Group 4 — JSON-LD

    public function test_recipe_json_ld_without_image_is_a_warning_and_validation_is_not_verified(): void
    {
        $id = $this->archive('mutton-pie');
        $this->archive('no-data-pie', true, [self::WEB, self::SITEMAP, self::LISTING]);

        $run = $this->audit();

        $image = $this->issues($run, 'recipe_image_missing')->sole();
        $this->assertSame([I::WARNING, 'archive_recipe:'.$id], [$image->severity, $image->subject_key]);
        $this->assertSame([], $this->issues($run, 'json_ld_invalid')->all());
        $this->assertSame([], $this->issues($run, 'recipe_name_missing')->all());
        $this->assertSame([], $this->issues($run, 'structured_data_not_allowed')->all(), 'no JSON-LD without the structured_data scope');
        $this->assertSame(I::NOT_VERIFIED, $this->issues($run, 'rich_results_not_validated')->sole()->severity);
        // Recipe pages carry a BreadcrumbList only with the structured_data scope:
        // mutton-pie has it, no-data-pie does not (x-breadcrumbs follows the gate).
        $this->assertSame(['recipe_pages' => 2, 'without' => 1], $this->issues($run, 'breadcrumb_list_absent')->sole()->details);
    }

    public function test_invalid_json_ld_recipe_without_name_and_broken_breadcrumbs(): void
    {
        $scripts = '<script type="application/ld+json">{"@type": "Recipe", </script>'
            .'<script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":"Recipe","name":" ","image":"http://localhost/i.jpg"},'
            .'{"@type":"BreadcrumbList","itemListElement":[{"@type":"ListItem","position":1,"name":"Home"},{"@type":"ListItem","position":2,"name":"About"}]}]}</script>'
            .'<script type="application/ld+json">[]</script>';
        $this->serve('/about', 'about', $this->html($this->headTags('About MacFood here', route('about')).$scripts));

        $run = $this->audit();

        $this->assertCodes($run, I::GROUP_STRUCTURED_DATA, ['json_ld_invalid', 'recipe_name_missing'], I::CRITICAL);
        $this->assertCodes($run, I::GROUP_STRUCTURED_DATA, ['breadcrumb_list_invalid'], I::WARNING);
        $this->assertSame([], $this->issues($run, 'recipe_image_missing')->all());
        // The 3 blocks of the test page, plus the site's own: WebSite on the home
        // page and a BreadcrumbList on each of the 7 other rendered pages.
        $this->assertSame(['json_ld_blocks' => 3 + 8], $this->issues($run, 'rich_results_not_validated')->sole()->details);
    }

    public function test_structured_data_must_follow_the_gate(): void
    {
        $recipeLd = '<script type="application/ld+json">{"@type":"Recipe","name":"Pie","image":"http://localhost/p.jpg"}</script>';
        $context = $this->context([
            new RenderedPage(new PageTarget('http://localhost/a', PageTarget::KIND_ARCHIVE_RECIPE, 'archive_recipe:1', true, false), 200, '', HtmlPage::parse($this->html($recipeLd))),
            new RenderedPage(new PageTarget('http://localhost/b', PageTarget::KIND_RECIPE, 'recipe:2', true, true), 200, '', HtmlPage::parse($this->html(''))),
        ]);

        (new StructuredDataCheck)->run($context);
        $issues = collect($context->issues())->keyBy('check_code');

        $this->assertSame(['archive_recipe:1', I::CRITICAL], [$issues['structured_data_not_allowed']['subject_key'], $issues['structured_data_not_allowed']['severity']]);
        $this->assertSame(['recipe:2', I::WARNING], [$issues['structured_data_missing']['subject_key'], $issues['structured_data_missing']['severity']]);
    }

    // Group 5 — duplicates L0–L1

    public function test_exact_and_normalised_duplicates_are_reported_without_changing_records(): void
    {
        $text = "Boil the barley.\nServe it hot.";
        $a = $this->recipe('soup-a', true, null, $text, ['2 eggs', '1 cup flour']);
        $b = $this->recipe('soup-b', true, null, $text, ['1 cup flour', '2 eggs']);
        $c = $this->recipe('soup-c', false, null, 'boil the BARLEY  serve it hot!', ['3 leeks']);
        $p1 = $this->archive('pie-one', false, null, ['body_markdown' => '## Pie', 'ingredients' => json_encode(['suet'])]);
        $p2 = $this->archive('pie-two', false, null, ['body_markdown' => '## Pie', 'ingredients' => json_encode(['lard'])]);
        $data = $this->dataFingerprint();

        $run = $this->audit();

        $exact = $this->issues($run, 'duplicate_text_exact')->keyBy(fn ($i) => implode(',', $i->details['members']));
        $this->assertSame(I::WARNING, $exact["recipe:{$a->id},recipe:{$b->id}"]->severity, 'two public pages');
        $this->assertSame(I::INFO, $exact["archive_recipe:{$p1},archive_recipe:{$p2}"]->severity, 'not public');

        $normalized = $this->issues($run, 'duplicate_text_normalized')->sole();
        $this->assertSame(["recipe:{$a->id}", "recipe:{$b->id}", "recipe:{$c->id}"], $normalized->details['members']);
        $this->assertSame(["recipe:{$a->id}", "recipe:{$b->id}"], $normalized->details['public']);

        $ingredients = $this->issues($run, 'duplicate_ingredients_normalized')->sole();
        $this->assertSame(["recipe:{$a->id}", "recipe:{$b->id}"], $ingredients->details['members'], 'order ignored at L1');
        $this->assertSame([], $this->issues($run, 'duplicate_ingredients_exact')->all(), 'different order is not an L0 match');

        $this->assertSame(I::NOT_VERIFIED, $this->issues($run, 'near_duplicates_not_checked')->sole()->severity);
        $this->assertSame(5, $run->records_checked);
        $this->assertSame($data, $this->dataFingerprint(), 'duplicates are reported, never changed');
    }

    public function test_issues_beyond_the_limit_are_counted_and_summarised(): void
    {
        config()->set('seo_ai.audit.max_issues_per_code', 1);
        foreach (['a', 'b', 'c'] as $n) {
            $this->archive("pie-{$n}1", false, null, ['body_markdown' => "## Pie {$n}"]);
            $this->archive("pie-{$n}2", false, null, ['body_markdown' => "## Pie {$n}"]);
        }

        $run = $this->audit();

        $stored = $this->issues($run, 'duplicate_text_exact');
        $this->assertCount(2, $stored);
        $this->assertSame(['not_stored' => 2], $stored->firstWhere('subject_type', 'summary')->details);
        $infos = $run->issues()->where('severity', I::INFO)->where('subject_type', '!=', 'summary')->count()
            + $run->issues()->where('severity', I::INFO)->where('subject_type', 'summary')->get()->sum(fn ($i) => $i->details['not_stored']);
        $this->assertSame($run->info_count, $infos, 'the run counts every finding');
    }

    // Coverage of the remaining codes (review E1, I-2)

    public function test_multiple_and_empty_meta_tags(): void
    {
        $this->serve('/about', 'about', $this->html(
            '<title>About MacFood here</title><title>Second title</title>'
            .'<meta name="description" content="Short.">'
            .'<meta name="description" content="Another description of this page that is long enough.">'
            .'<meta name="robots" content="index,follow"><meta name="robots" content="index">'
            .'<link rel="canonical" href="'.route('home').'">',
            '<h1>One</h1><h1>Two</h1>'
        ));
        $this->serve('/terms', 'terms', $this->html('<title>Terms of use here</title><meta name="robots" content="index,follow">', '<h1> </h1>'));

        $run = $this->audit();
        $codes = fn (string $url) => $run->issues()->where('subject_key', $url)->pluck('severity', 'check_code')->all();
        $about = $codes(route('about'));
        $terms = $codes(route('terms'));

        $this->assertSame(I::WARNING, $about['title_multiple']);
        $this->assertSame(I::WARNING, $about['description_multiple']);
        $this->assertSame(I::INFO, $about['description_length'], '"Short." is the first description');
        $this->assertSame(I::WARNING, $about['robots_meta_multiple']);
        $this->assertSame(I::WARNING, $about['h1_multiple']);
        $this->assertSame(I::INFO, $about['canonical_elsewhere']);
        $this->assertSame(I::CRITICAL, $terms['canonical_missing']);
        $this->assertSame(I::WARNING, $terms['h1_empty']);
        $this->assertSame(I::WARNING, $terms['description_missing']);
    }

    public function test_unavailable_robots_and_sitemap_wrong_type_root_and_namespace(): void
    {
        Route::get('/robots.txt', fn () => response('gone', 404))->name('robots');
        $this->serve('/sitemap.xml', 'sitemap', '<?xml version="1.0"?><sitemapindex><sitemap><loc>'.route('sitemap.pages').'</loc></sitemap>'
            .'<sitemap><loc>'.route('sitemap.recipes', ['page' => 1]).'</loc></sitemap><sitemap><loc>http://localhost/other.xml</loc></sitemap></sitemapindex>', 'application/xml');
        $this->serve('/other.xml', 'other', '<?xml version="1.0"?><rss xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"/>', 'application/xml');

        $run = $this->audit();

        $this->assertSame(I::CRITICAL, $this->issues($run, 'robots_unavailable')->sole()->severity);
        $this->assertSame(route('sitemap'), $this->issues($run, 'sitemap_namespace')->sole()->subject_key);
        $this->assertSame(route('sitemap.recipes', ['page' => 1]), $this->issues($run, 'sitemap_unavailable')->sole()->subject_key, 'no recipe file without recipes');
        $this->assertSame('http://localhost/other.xml', $this->issues($run, 'sitemap_unexpected_root')->sole()->subject_key);
    }

    public function test_robots_txt_with_the_wrong_content_type(): void
    {
        $this->serve('/robots.txt', 'robots', "User-agent: *\nDisallow: /search\n\nSitemap: ".route('sitemap')."\n", 'text/html; charset=UTF-8');

        $run = $this->audit();

        $this->assertSame(I::WARNING, $this->issues($run, 'robots_content_type')->sole()->severity);
        $this->assertSame([], $this->issues($run, 'robots_sitemap_missing')->all());
    }

    public function test_listing_pages_in_the_sitemap_are_checked_against_the_gate(): void
    {
        $soups = Category::create(['name' => 'Soups', 'slug' => 'soups']);
        $empty = Category::create(['name' => 'Empty', 'slug' => 'empty']);
        $pies = Category::create(['name' => 'Pies', 'slug' => 'pies']);
        DB::table('recipes')->where('id', $this->recipe('barley-soup')->id)->update(['category_id' => $soups->id]);
        DB::table('recipes')->where('id', $this->recipe('listed-pie', true, [self::WEB, self::LISTING])->id)->update(['category_id' => $pies->id]);
        $this->archive('mutton-pie', true, [self::WEB, self::LISTING], ['collection' => 'ottoman-turkish']);
        $this->archive('beef-pie', true, null, ['collection' => 'victorian-britain']);

        $locs = [
            route('categories.show', $soups), route('categories.show', $empty), route('categories.show', $pies),
            route('archive-recipes.collection', ['collection' => 'victorian-britain']),
            route('archive-recipes.collection', ['collection' => 'ottoman-turkish']),
            route('archive-recipes.collection', ['collection' => 'louisiana-creole']),
            route('archive-recipes.index'),
        ];
        $xml = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .implode('', array_map(fn ($u) => "<url><loc>{$u}</loc></url>", $locs)).'</urlset>';
        $this->serve('/sitemap.xml', 'sitemap', $xml, 'application/xml');

        $found = $this->issues($this->audit(), 'sitemap_empty_listing')->pluck('severity', 'subject_key')->all();

        $this->assertSame([
            route('categories.show', $empty) => I::CRITICAL,
            route('categories.show', $pies) => I::WARNING,
            route('archive-recipes.collection', ['collection' => 'ottoman-turkish']) => I::WARNING,
            route('archive-recipes.collection', ['collection' => 'louisiana-creole']) => I::CRITICAL,
        ], $found, 'soups, victorian-britain and the index hold a record allowed in sitemap and listings');
    }

    public function test_the_archive_index_without_any_allowed_record_is_critical_in_the_sitemap(): void
    {
        $this->archive('draft-pie', false);
        $xml = '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>'.route('archive-recipes.index').'</loc></url></urlset>';
        $this->serve('/sitemap.xml', 'sitemap', $xml, 'application/xml');

        $issue = $this->issues($this->audit(), 'sitemap_empty_listing')->sole();

        $this->assertSame([route('archive-recipes.index'), I::CRITICAL], [$issue->subject_key, $issue->severity]);
    }

    public function test_a_refused_record_with_an_unexpected_status(): void
    {
        $context = $this->context([
            new RenderedPage(new PageTarget('http://localhost/recipes/x', PageTarget::KIND_HIDDEN, 'recipe:7', false), 500, '', HtmlPage::parse('')),
        ]);

        (new IndexingCheck)->run($context);

        $this->assertSame([['gate_refused_page_unexpected_status', I::WARNING, 'recipe:7']],
            array_map(fn ($i) => [$i['check_code'], $i['severity'], $i['subject_key']], $context->issues()));
    }

    public function test_records_without_a_usable_slug_are_not_verified_and_do_not_stop_the_run(): void
    {
        $badArchive = $this->archive('Bad_Slug', true);
        $emptyArchive = $this->archive('', true, null, ['record_sha256' => hash('sha256', 'empty-slug')]);
        $badRecipe = $this->recipe('temporary-slug');
        DB::table('recipes')->where('id', $badRecipe->id)->update(['slug' => '']);
        $this->recipe('barley-soup');

        $run = $this->audit();

        $this->assertSame(SeoAuditRun::STATUS_COMPLETED, $run->status);
        $keys = $this->issues($run, 'page_url_not_built')->pluck('severity', 'subject_key')->all();
        $this->assertSame([
            'recipe:'.$badRecipe->id => I::NOT_VERIFIED,
            'archive_recipe:'.$badArchive => I::NOT_VERIFIED,
            'archive_recipe:'.$emptyArchive => I::NOT_VERIFIED,
        ], $keys);
    }

    public function test_exact_ingredient_duplicates_and_empty_texts(): void
    {
        $a = $this->recipe('soup-a', false, null, 'First text.', ['2 eggs', '1 cup flour']);
        $b = $this->recipe('soup-b', false, null, 'Second text.', ['2 eggs', '1 cup flour']);
        $this->recipe('soup-c', false, null, '', []);
        $this->archive('pie-empty', false, null, ['body_markdown' => '', 'ingredients' => '[]']);

        $run = $this->audit();

        $exact = $this->issues($run, 'duplicate_ingredients_exact')->sole();
        $this->assertSame(["recipe:{$a->id}", "recipe:{$b->id}"], $exact->details['members']);
        $this->assertSame(I::INFO, $exact->severity);
        $this->assertSame([], $this->issues($run, 'duplicate_ingredients_normalized')->all(), 'the same group is not reported again at L1');
        $this->assertSame(['records' => 2], $this->issues($run, 'duplicate_check_empty_text')->sole()->details);
    }

    public function test_unknown_taxonomies_in_the_sitemap_with_recipes_without_taxonomy(): void
    {
        $this->recipe('soup-without-taxonomy');
        $stew = $this->recipe('stew-with-category-only');
        DB::table('recipes')->where('id', $stew->id)->update(['category_id' => Category::create(['name' => 'Stews', 'slug' => 'stews'])->id]);
        $xml = '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .'<url><loc>http://localhost/categories/nonexistent</loc></url><url><loc>http://localhost/cuisines/nowhere</loc></url></urlset>';
        $this->serve('/sitemap.xml', 'sitemap', $xml, 'application/xml');

        $run = $this->audit();

        $this->assertSame(['http://localhost/categories/nonexistent' => I::CRITICAL, 'http://localhost/cuisines/nowhere' => I::CRITICAL],
            $this->issues($run, 'sitemap_url_unknown')->pluck('severity', 'subject_key')->all(), 'recipes without a taxonomy do not vouch for a missing one');
        $this->assertSame(['The sitemap lists a category that does not exist.', 'The sitemap lists a cuisine that does not exist.'],
            $this->issues($run, 'sitemap_url_unknown')->pluck('description')->sort()->values()->all(), 'the taxonomy branch, not an unmatched route');
        $this->assertSame([], $this->issues($run, 'sitemap_empty_listing')->all());
    }

    public function test_a_cuisine_in_the_sitemap_is_checked_like_a_category(): void
    {
        $italian = Cuisine::create(['name' => 'Italian', 'slug' => 'italian']);
        $greek = Cuisine::create(['name' => 'Greek', 'slug' => 'greek']);
        $french = Cuisine::create(['name' => 'French', 'slug' => 'french']);
        DB::table('recipes')->where('id', $this->recipe('risotto')->id)->update(['cuisine_id' => $italian->id]);
        DB::table('recipes')->where('id', $this->recipe('listed-stew', true, [self::WEB, self::LISTING])->id)->update(['cuisine_id' => $french->id]);
        $xml = '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .implode('', array_map(fn ($c) => '<url><loc>'.route('cuisines.show', $c).'</loc></url>', [$italian, $greek, $french])).'</urlset>';
        $this->serve('/sitemap.xml', 'sitemap', $xml, 'application/xml');

        $this->assertSame([route('cuisines.show', $greek) => I::CRITICAL, route('cuisines.show', $french) => I::WARNING],
            $this->issues($this->audit(), 'sitemap_empty_listing')->pluck('severity', 'subject_key')->all());
    }

    public function test_a_record_without_a_usable_url_is_not_reported_as_missing_from_the_sitemap(): void
    {
        $bad = $this->archive('Bad_Slug');
        $good = $this->archive('good-pie');
        $missing = $this->archive('missing-pie');
        $xml = '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>'
            .route('archive-recipes.show', ['collection' => 'victorian-britain', 'slug' => 'good-pie']).'</loc></url></urlset>';
        $this->serve('/sitemap.xml', 'sitemap', $xml, 'application/xml');

        $run = $this->audit();

        $this->assertSame([], $this->issues($run, 'sitemap_url_unknown')->all(), 'good-pie is a listed record');
        $this->assertSame(['archive_recipe:'.$bad => I::NOT_VERIFIED], $this->issues($run, 'page_url_not_built')->pluck('severity', 'subject_key')->all());
        $this->assertSame(['archive_recipe:'.$missing], $this->issues($run, 'sitemap_missing_record')->pluck('subject_key')->all(),
            'a normal record missing from the sitemap is still reported; the unaddressable one is not');
        $this->assertSame([], $run->issues()->where('check_group', I::GROUP_ROBOTS_SITEMAP)->where('subject_key', 'archive_recipe:'.$good)->pluck('check_code')->all(),
            'good-pie is listed and allowed by the gate: no sitemap finding for it');
    }

    public function test_taxonomies_without_a_usable_slug_are_not_verified(): void
    {
        $category = Category::create(['name' => 'Blank', 'slug' => 'blank']);
        DB::table('categories')->where('id', $category->id)->update(['slug' => '']);
        $cuisine = Cuisine::create(['name' => 'Blank', 'slug' => 'blank']);
        DB::table('cuisines')->where('id', $cuisine->id)->update(['slug' => ' ']);

        $run = $this->audit();

        $this->assertSame(SeoAuditRun::STATUS_COMPLETED, $run->status);
        $found = $this->issues($run, 'page_url_not_built')->pluck('severity', 'subject_key')->all();
        ksort($found);
        $expected = ['category:'.$category->id => I::NOT_VERIFIED, 'cuisine:'.$cuisine->id => I::NOT_VERIFIED];
        ksort($expected);
        $this->assertSame($expected, $found);
    }

    public function test_collections_with_an_invalid_name(): void
    {
        $odd = $this->archive('odd-pie', true, null, ['collection' => 'Odd_Collection']);
        $xml = '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>'.route('archive-recipes.index').'</loc></url></urlset>';
        $this->serve('/sitemap.xml', 'sitemap', $xml, 'application/xml');

        $run = $this->audit();

        $this->assertSame(['archive_recipe:'.$odd => I::NOT_VERIFIED, 'collection:Odd_Collection' => I::NOT_VERIFIED],
            $this->issues($run, 'page_url_not_built')->sortBy('subject_key')->pluck('severity', 'subject_key')->all(),
            'both the record and its collection have no usable address');
        $this->assertSame([route('archive-recipes.index') => I::CRITICAL], $this->issues($run, 'sitemap_empty_listing')->pluck('severity', 'subject_key')->all(),
            'a collection SeoController cannot list does not justify the archive index');
    }

    /**
     * A recipe without a category or cuisine must not count for a taxonomy.
     * A taxonomy with id 0 makes a regression to "(int) null" visible: the
     * recipe would then appear to belong to it.
     */
    public function test_recipes_without_taxonomy_do_not_stand_for_a_taxonomy_with_id_zero(): void
    {
        $mariadb = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
        $mode = $mariadb ? DB::selectOne('select @@SESSION.sql_mode as m')->m : null;
        try {
            if ($mariadb) {
                DB::statement("SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',NO_AUTO_VALUE_ON_ZERO')");
            }
            DB::table('categories')->insert(['id' => 0, 'name' => 'Zero', 'slug' => 'zero-category']);
            DB::table('cuisines')->insert(['id' => 0, 'name' => 'Zero', 'slug' => 'zero-cuisine']);
        } finally {
            if ($mariadb) {
                DB::statement('SET SESSION sql_mode = ?', [$mode]);
            }
        }
        $this->assertSame(['zero-category'], DB::table('categories')->where('id', 0)->pluck('slug')->all(), 'the fixture really has id 0');
        $this->assertSame(['zero-cuisine'], DB::table('cuisines')->where('id', 0)->pluck('slug')->all());

        $recipe = $this->recipe('soup-without-taxonomy');
        $this->assertNull($recipe->category_id);
        $this->assertNull($recipe->cuisine_id);
        $category = url('/categories/zero-category');
        $cuisine = url('/cuisines/zero-cuisine');
        $xml = '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            ."<url><loc>{$category}</loc></url><url><loc>{$cuisine}</loc></url></urlset>";
        $this->serve('/sitemap.xml', 'sitemap', $xml, 'application/xml');

        $run = $this->audit();

        // RobotsSitemapCheck: both taxonomies exist and hold no listed recipe.
        $this->assertSame([$category => I::CRITICAL, $cuisine => I::CRITICAL],
            $this->issues($run, 'sitemap_empty_listing')->sortBy('subject_key')->pluck('severity', 'subject_key')->all());
        $this->assertSame([], $this->issues($run, 'sitemap_url_unknown')->all());
        // PageInventory: both pages are expected noindex (they are), so no indexing finding.
        $this->assertSame([], $run->issues()->where('check_group', I::GROUP_INDEXING)->whereIn('subject_key', [$category, $cuisine])->pluck('check_code')->all());
    }

    public function test_a_valid_slug_in_an_invalid_collection_and_sitemap_missing_record(): void
    {
        $odd = $this->archive('valid-slug-pie', true, null, ['collection' => 'Bad_Collection']);
        $normal = $this->archive('normal-pie');

        // The real sitemap: SeoController leaves the record out, the auditor does not call it missing.
        $run = $this->audit();
        $archiveFile = $this->get(route('sitemap.archive', ['page' => 1]))->assertOk()->getContent();
        $this->assertStringContainsString('normal-pie', $archiveFile);
        $this->assertStringNotContainsString('valid-slug-pie', $archiveFile);
        $this->assertSame(I::NOT_VERIFIED, $this->issues($run, 'page_url_not_built')->where('subject_key', 'archive_recipe:'.$odd)->sole()->severity);
        $this->assertSame([], $this->issues($run, 'sitemap_missing_record')->all());

        // A sitemap without any record: only the addressable record is missing.
        $this->serve('/sitemap.xml', 'sitemap', '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>'.route('home').'</loc></url></urlset>', 'application/xml');
        $run = $this->audit();
        $missing = $this->issues($run, 'sitemap_missing_record');
        $this->assertSame(['archive_recipe:'.$normal => I::WARNING], $missing->pluck('severity', 'subject_key')->all());
        $this->assertSame('entity', $missing->sole()->subject_type);
    }
}
