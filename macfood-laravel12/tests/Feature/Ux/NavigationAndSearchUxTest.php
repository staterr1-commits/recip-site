<?php

namespace Tests\Feature\Ux;

use App\Models\PublicationPermission;
use App\Models\User;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * One navigation everywhere, search suggestions that follow the publication
 * gate, and a back link that only ever returns to a same-site listing.
 */
class NavigationAndSearchUxTest extends TestCase
{
    use GrantsPublication;
    use MakesArchiveRecords;
    use ResetsDatabase;

    public function test_header_menu_and_footer_share_one_navigation(): void
    {
        $html = $this->get('/about')->assertOk()->getContent();

        foreach (config('navigation.primary') as $item) {
            // header + phone menu
            $this->assertGreaterThanOrEqual(2, substr_count($html, 'href="'.route($item['route']).'"'), $item['label']);
        }
        foreach (array_merge(config('navigation.explore'), config('navigation.legal')) as $item) {
            $url = route($item['route']).(isset($item['fragment']) ? '#'.$item['fragment'] : '');
            // phone menu + footer
            $this->assertGreaterThanOrEqual(2, substr_count($html, 'href="'.$url.'"'), $item['label']);
        }
        // the current section is marked in every navigation that links to it
        $this->assertGreaterThanOrEqual(3, preg_match_all('#href="'.preg_quote(route('about'), '#').'"\s+aria-current="page"#', $html));
    }

    public function test_phone_menu_is_a_modal_dialog_with_one_landmark(): void
    {
        $html = $this->get('/')->getContent();
        $this->assertMatchesRegularExpression('#id="mf-menu"[^>]*role="dialog" aria-modal="true" aria-label="Menu"#', $html);
        $this->assertSame(1, substr_count($html, '<nav aria-label="Menu">'));
    }

    public function test_suggestions_offer_cuisines_and_never_drafts(): void
    {
        $this->insertArchive(['source_slug' => 'italian-draft-tart', 'title' => 'Italian Draft Tart', 'title_original' => 'Italian Draft Tart', 'status' => 'draft']);
        $visible = $this->insertArchive(['source_slug' => 'italian-gate-tart', 'title' => 'Italian Gate Tart', 'title_original' => 'Italian Gate Tart', 'status' => 'published']);
        $this->makeVisible(PublicationPermission::TYPE_ARCHIVE_RECIPE, $visible);
        // published but without a search permission: not suggested either
        $listingOnly = $this->insertArchive(['source_slug' => 'italian-listing-tart', 'title' => 'Italian Listing Tart', 'title_original' => 'Italian Listing Tart', 'status' => 'published']);
        $this->grantPublication(PublicationPermission::TYPE_ARCHIVE_RECIPE, $listingOnly, $this->defaultSource(), [PublicationPermission::SCOPE_WEB_PAGE, PublicationPermission::SCOPE_LISTING]);

        $response = $this->getJson('/search/suggest?q=italian')->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
        $labels = array_column($response->json('items'), 'label');

        $this->assertContains('Italian cuisine', $labels);
        $this->assertContains('Italian Gate Tart', $labels);
        $this->assertNotContains('Italian Draft Tart', $labels);
        $this->assertNotContains('Italian Listing Tart', $labels);
        foreach ($response->json('items') as $item) {
            $this->assertStringStartsWith(url('/'), $item['url']);
        }
    }

    public function test_suggestions_need_two_characters_and_are_throttled(): void
    {
        $this->getJson('/search/suggest?q=i')->assertOk()->assertExactJson(['items' => []]);
        $this->getJson('/search/suggest?q[]=x')->assertOk()->assertExactJson(['items' => []]);
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/search/suggest?q=ab');
        }
        $this->getJson('/search/suggest?q=ab')->assertStatus(429);
    }

    public function test_back_link_returns_to_the_listing_with_its_filters(): void
    {
        $id = $this->insertArchive(['source_slug' => 'back-pudding', 'title' => 'Back Pudding', 'title_original' => 'Back Pudding', 'status' => 'published']);
        $this->makeVisible(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id);
        $from = url('/historical-recipes/browse').'?culture=victorian&sort=-title&page=2';

        $html = $this->get('/historical-recipes/victorian-britain/back-pudding', ['Referer' => $from.'#top'])->assertOk()->getContent();

        $this->assertStringContainsString('href="'.e($from).'" data-back', $html);
        $this->assertStringContainsString('Back to results', $html);
    }

    public function test_back_link_ignores_other_sites_and_non_listing_pages(): void
    {
        $id = $this->insertArchive(['source_slug' => 'safe-pudding', 'title' => 'Safe Pudding', 'title_original' => 'Safe Pudding', 'status' => 'published']);
        $this->makeVisible(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id);
        $page = '/historical-recipes/victorian-britain/safe-pudding';

        foreach (['https://evil.example/historical-recipes/browse', url('/about'), url('/admin/catalog'), 'javascript:alert(1)', url('/no-such-page')] as $referrer) {
            $html = $this->get($page, ['Referer' => $referrer])->assertOk()->getContent();
            $this->assertStringNotContainsString('data-back', $html, $referrer);
        }
    }

    public function test_admin_uses_the_shared_design_and_marks_the_current_section(): void
    {
        $admin = User::query()->create(['name' => 'A', 'email' => 'a@example.test', 'password' => 'secret-password-1']);
        $admin->forceFill(['is_admin' => true])->save();

        $html = $this->actingAs($admin)->get('/admin/catalog')->assertOk()->getContent();
        $this->assertStringContainsString('<meta name="color-scheme" content="dark">', $html);
        $this->assertStringContainsString('class="mf-skip" href="#main"', $html);
        $this->assertMatchesRegularExpression('#href="'.preg_quote(route('admin.catalog.index'), '#').'"\s+aria-current="page"#', $html);
    }
}
