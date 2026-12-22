<?php

namespace Tests\Feature\Foundation;

use App\Models\PublicationPermission;
use App\Models\User;
use App\Support\Seo\StructuredData;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * Site-level Schema.org: WebSite with site search on the home page and a
 * BreadcrumbList that always matches the visible breadcrumb. Recipe JSON-LD
 * and its gate are covered elsewhere; here: the gate also governs breadcrumbs
 * of recipe pages, and the owner preview carries no structured data.
 */
class StructuredDataTest extends TestCase
{
    use GrantsPublication;
    use MakesArchiveRecords;
    use ResetsDatabase;

    /** @return list<array<string, mixed>> */
    private function jsonLd(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);

        return array_map(fn (string $b) => json_decode($b, true, 512, JSON_THROW_ON_ERROR), $m[1]);
    }

    private function ofType(array $blocks, string $type): ?array
    {
        foreach ($blocks as $block) {
            foreach ($block['@graph'] ?? [$block] as $item) {
                if (($item['@type'] ?? null) === $type) {
                    return $item;
                }
            }
        }

        return null;
    }

    public function test_home_describes_the_website_and_its_search(): void
    {
        $blocks = $this->jsonLd($this->get('/')->assertOk()->getContent());
        $site = $this->ofType($blocks, 'WebSite');

        $this->assertNotNull($site);
        $this->assertSame(route('home'), $site['url']);
        $this->assertSame(route('search').'?q={search_term_string}', $site['potentialAction']['target']['urlTemplate']);
        $this->assertSame('required name=search_term_string', $site['potentialAction']['query-input']);
        $this->assertNotNull($this->ofType($blocks, 'Organization'));
    }

    public function test_filtered_home_has_no_website_block(): void
    {
        $this->assertNull($this->ofType($this->jsonLd($this->get('/?page=2')->getContent()), 'WebSite'));
    }

    public function test_breadcrumb_list_matches_the_visible_breadcrumb(): void
    {
        $html = $this->get('/historical-recipes/cuisines')->assertOk()->getContent();
        $list = $this->ofType($this->jsonLd($html), 'BreadcrumbList');

        $this->assertNotNull($list);
        $this->assertSame(['Home', 'Historical recipes', 'Cuisines'], array_column($list['itemListElement'], 'name'));
        $this->assertSame([1, 2, 3], array_column($list['itemListElement'], 'position'));
        $this->assertSame(route('archive-recipes.index'), $list['itemListElement'][1]['item']);
        $this->assertSame(url('/historical-recipes/cuisines'), $list['itemListElement'][2]['item']);
        $this->assertMatchesRegularExpression('#<nav class="mf-crumbs" aria-label="Breadcrumb">\s*<a href="[^"]+">Home</a> /\s*<a href="[^"]+">Historical recipes</a> /\s*<span aria-current="page">Cuisines</span>#', $html);
    }

    public function test_encoding_cannot_break_out_of_the_script_block(): void
    {
        $json = StructuredData::encode(StructuredData::breadcrumbs([['Home', 'https://x.test/'], ['</script><script>alert(1)</script>']], 'https://x.test/p'));

        $this->assertStringNotContainsString('</script>', $json);
        $this->assertStringNotContainsString('<', $json);
        $this->assertSame('</script><script>alert(1)</script>', json_decode($json, true)['itemListElement'][1]['name']);
    }

    public function test_recipe_breadcrumbs_follow_the_publication_gate(): void
    {
        $id = $this->insertArchive(['source_slug' => 'gate-pudding', 'title' => 'Gate Pudding', 'title_original' => 'Gate Pudding', 'status' => 'published']);
        $this->makeVisible(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id);
        $html = $this->get('/historical-recipes/victorian-britain/gate-pudding')->assertOk()->getContent();

        $list = $this->ofType($this->jsonLd($html), 'BreadcrumbList');
        $this->assertNotNull($list);
        $this->assertSame('Gate Pudding', end($list['itemListElement'])['name']);
    }

    public function test_owner_preview_has_no_structured_data(): void
    {
        $id = $this->insertArchive(['source_slug' => 'draft-pudding', 'title' => 'Draft Pudding', 'title_original' => 'Draft Pudding', 'status' => 'draft']);
        $admin = User::query()->create(['name' => 'A', 'email' => 'a@example.test', 'password' => 'secret-password-1']);
        $admin->forceFill(['is_admin' => true])->save();

        $html = $this->actingAs($admin)->get("/admin/catalog/{$id}/preview")->assertOk()->assertSee('Draft Pudding')->getContent();

        $this->assertSame([], $this->jsonLd($html));
        $this->assertStringContainsString('aria-label="Breadcrumb"', $html);
    }
}
