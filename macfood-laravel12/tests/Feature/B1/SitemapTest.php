<?php

namespace Tests\Feature\B1;

use App\Models\ArchiveRecipe;
use App\Models\Category;
use App\Models\Cuisine;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use DOMDocument;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ReadsSitemaps;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * Package B1 — split sitemap with archive records. Only what the publication
 * gate allows in the sitemap scope is listed; lastmod follows the recipes.
 */
class SitemapTest extends TestCase
{
    use GrantsPublication;
    use MakesArchiveRecords;
    use ReadsSitemaps;
    use ResetsDatabase;

    private function recipe(string $slug, bool $visible, ?Category $category = null, ?Cuisine $cuisine = null): Recipe
    {
        $recipe = Recipe::create(['title' => ucwords(str_replace('-', ' ', $slug)), 'slug' => $slug, 'category_id' => $category?->id, 'cuisine_id' => $cuisine?->id, 'locale' => 'en']);
        if ($visible) {
            $this->setPublishedStatus(PublicationPermission::TYPE_RECIPE, $recipe->id);
            $this->makeVisible(PublicationPermission::TYPE_RECIPE, $recipe->id);
        }

        return $recipe->fresh();
    }

    private function archive(string $slug, bool $visible = true, array $overrides = []): int
    {
        $id = $this->insertArchive(array_merge(['source_slug' => $slug], $overrides));
        if ($visible) {
            $this->makeVisible(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id);
        }

        return $id;
    }

    private function assertValidXml(string $xml, string $root): void
    {
        $dom = new DOMDocument;
        $this->assertTrue($dom->loadXML($xml, LIBXML_NONET), 'well-formed XML');
        $this->assertSame($root, $dom->documentElement->localName);
        $this->assertSame('http://www.sitemaps.org/schemas/sitemap/0.9', $dom->documentElement->namespaceURI);
    }

    public function test_index_lists_only_files_with_content_and_every_file_is_valid_xml(): void
    {
        $this->assertSame([route('sitemap.pages')], $this->sitemapFiles());
        $this->get('/sitemap-recipes-1.xml')->assertNotFound();
        $this->get('/sitemap-archive-1.xml')->assertNotFound();

        $this->recipe('barley-soup', true);
        $this->archive('mutton-pie');
        $this->assertSame([route('sitemap.pages'), route('sitemap.recipes', ['page' => 1]), route('sitemap.archive', ['page' => 1])], $this->sitemapFiles());

        $this->assertValidXml($this->get('/sitemap.xml')->assertHeader('Content-Type', 'application/xml; charset=UTF-8')->getContent(), 'sitemapindex');
        foreach ($this->sitemapFiles() as $file) {
            $this->assertValidXml($this->get(parse_url($file, PHP_URL_PATH))->assertOk()->getContent(), 'urlset');
        }
        $this->get('/robots.txt')->assertSee('Sitemap: '.route('sitemap'), false);
    }

    public function test_only_records_the_gate_allows_in_the_sitemap_are_listed(): void
    {
        $this->archive('allowed-pie');
        $this->archive('draft-pie', true, ['status' => 'draft']);
        $this->archive('failed-pie');
        DB::table('archive_recipes')->where('source_slug', 'failed-pie')->update(['integrity_status' => 'failed']);
        $this->archive('no-permission-pie', false);
        $this->archive('review-pie');
        DB::table('archive_recipes')->where('source_slug', 'review-pie')->update(['needs_review' => true]);
        // rights_group is a legacy import value: it never makes anything visible.
        $this->archive('rights-group-only-pie', false, ['rights_group' => 1]);
        DB::table('archive_recipes')->where('source_slug', 'rights-group-only-pie')->update(['integrity_status' => 'ok',
            'bibliographic_source_id' => $this->makeSource(['cleared' => false])->id]);
        // Granted everything except the sitemap scope.
        $noSitemap = $this->insertArchive(['source_slug' => 'not-in-sitemap-pie']);
        $this->grantPublication(PublicationPermission::TYPE_ARCHIVE_RECIPE, $noSitemap, $this->defaultSource(), ['web_page', 'listing', 'search']);
        // Demo record with a permission written directly.
        $demo = $this->insertArchive(['collection' => 'victorian-britain', 'source_slug' => 'demo-record-b', 'record_sha256' => hash('sha256', 'macfood-demo-fixture-b')]);
        DB::table('archive_recipes')->where('id', $demo)->update(['bibliographic_source_id' => $this->defaultSource()->id, 'integrity_status' => 'ok']);
        DB::table('publication_permissions')->insert(['publishable_type' => 'archive_recipe', 'publishable_id' => $demo, 'status' => 'granted',
            'scope_web_page' => true, 'scope_listing' => true, 'scope_search' => true, 'scope_sitemap' => true, 'scope_structured_data' => true,
            'rights_assessment_ids' => '[]', 'decided_by_type' => 'person', 'decided_by' => 'Direct Insert', 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $sitemap = $this->sitemapResponse()->assertSee('/historical-recipes/victorian-britain/allowed-pie', false);
        foreach (['draft-pie', 'failed-pie', 'no-permission-pie', 'review-pie', 'rights-group-only-pie', 'not-in-sitemap-pie', 'demo-record-b'] as $hidden) {
            $sitemap->assertDontSee($hidden);
        }
        $sitemap->assertSee(route('archive-recipes.index'), false)->assertSee(route('archive-recipes.collection', ['collection' => 'victorian-britain']), false);
        $this->get('/historical-recipes/victorian-britain/not-in-sitemap-pie')->assertOk(); // visible, only not in the sitemap
    }

    public function test_the_sitemap_scope_alone_never_lists_a_page_that_is_not_shown(): void
    {
        // Sitemap granted, but not the record's own page: the URL would be a 404.
        $noPage = $this->insertArchive(['source_slug' => 'no-page-pie']);
        $this->grantPublication(PublicationPermission::TYPE_ARCHIVE_RECIPE, $noPage, $this->defaultSource(), ['sitemap']);
        $this->get('/historical-recipes/victorian-britain/no-page-pie')->assertNotFound();

        // Sitemap and page granted, but not listings: the taxonomy and the
        // collection pages would render empty, so they are not listed either.
        $soups = Category::create(['name' => 'Soups', 'slug' => 'soups']);
        $recipe = Recipe::create(['title' => 'Barley Soup', 'slug' => 'barley-soup', 'category_id' => $soups->id, 'locale' => 'en']);
        $this->setPublishedStatus(PublicationPermission::TYPE_RECIPE, $recipe->id);
        $this->grantPublication(PublicationPermission::TYPE_RECIPE, $recipe->id, $this->defaultSource(), ['sitemap', 'web_page']);
        $notListed = $this->insertArchive(['collection' => 'medieval-europe', 'source_slug' => 'unlisted-pie']);
        $this->grantPublication(PublicationPermission::TYPE_ARCHIVE_RECIPE, $notListed, $this->defaultSource(), ['sitemap', 'web_page']);

        $sitemap = $this->sitemapResponse();
        $sitemap->assertDontSee('no-page-pie');
        $sitemap->assertSee(route('recipes.show', 'barley-soup'), false)->assertSee('/historical-recipes/medieval-europe/unlisted-pie', false);
        $sitemap->assertDontSee(route('categories.show', 'soups').'</loc>', false)
            ->assertDontSee(route('archive-recipes.collection', ['collection' => 'medieval-europe']).'</loc>', false)
            ->assertDontSee(route('archive-recipes.index').'</loc>', false);
    }

    public function test_files_are_split_and_a_page_past_the_end_is_404(): void
    {
        config()->set('macfood.sitemap_urls_per_file', 2);
        foreach (range(1, 5) as $i) {
            $this->recipe("soup-{$i}", true);
        }
        $this->recipe('hidden-soup', false);

        $recipeFiles = array_values(array_filter($this->sitemapFiles(), fn ($f) => str_contains($f, 'sitemap-recipes-')));
        $this->assertCount(3, $recipeFiles);
        $all = '';
        foreach ([1, 2, 3] as $n) {
            $all .= $this->get("/sitemap-recipes-{$n}.xml")->assertOk()->getContent();
        }
        $this->assertSame(5, substr_count($all, '<loc>'));
        foreach (range(1, 5) as $i) {
            $this->assertStringContainsString(route('recipes.show', "soup-{$i}"), $all);
        }
        $this->assertStringNotContainsString('hidden-soup', $all);
        $this->get('/sitemap-recipes-4.xml')->assertNotFound();
        $this->get('/sitemap-recipes-0.xml')->assertNotFound();
        $this->get('/sitemap-recipes-x.xml')->assertNotFound();
    }

    public function test_empty_taxonomies_are_left_out_and_lastmod_follows_the_recipes(): void
    {
        $soups = Category::create(['name' => 'Soups', 'slug' => 'soups']);
        $empty = Category::create(['name' => 'Empty', 'slug' => 'empty']);
        $polish = Cuisine::create(['name' => 'Polish', 'slug' => 'polish']);
        $this->recipe('barley-soup', true, $soups, $polish);
        $this->recipe('draft-stew', false, $empty);
        DB::table('recipes')->where('slug', 'barley-soup')->update(['updated_at' => '2026-12-18 09:30:00']);
        DB::table('categories')->where('id', $soups->id)->update(['updated_at' => '2020-01-01 00:00:00']);

        $pages = $this->get('/sitemap-pages.xml')->assertOk()->getContent();
        $this->assertStringContainsString(route('categories.show', 'soups'), $pages);
        $this->assertStringContainsString(route('cuisines.show', 'polish'), $pages);
        $this->assertStringNotContainsString(route('categories.show', 'empty'), $pages);
        $this->assertMatchesRegularExpression('#'.preg_quote(route('categories.show', 'soups'), '#').'</loc>\s*<lastmod>2026-12-18T09:30:00#', $pages);
        $this->assertStringNotContainsString('historical-recipes', $pages, 'no archive pages without a visible archive record');
    }

    public function test_date_published_comes_from_the_editorial_publication_only(): void
    {
        $recipe = $this->recipe('barley-soup', true);
        $this->assertArrayNotHasKey('datePublished', $recipe->toSchemaOrg(), 'no publication date: none is invented from the import');

        DB::table('recipes')->where('id', $recipe->id)->update(['published_at' => '2026-12-19 10:00:00']);
        $this->assertSame('2026-12-19', $recipe->fresh()->toSchemaOrg()['datePublished']);

        $archive = ArchiveRecipe::findOrFail($this->archive('mutton-pie'));
        $this->assertArrayNotHasKey('datePublished', $archive->toSchemaOrg());
        DB::table('archive_recipes')->where('id', $archive->id)->update(['published_at' => '2026-12-19 10:00:00']);
        $this->assertSame('2026-12-19', ArchiveRecipe::findOrFail($archive->id)->toSchemaOrg()['datePublished']);
    }
}
