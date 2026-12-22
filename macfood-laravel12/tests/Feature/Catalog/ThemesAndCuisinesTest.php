<?php

namespace Tests\Feature\Catalog;

use App\Models\CatalogTheme;
use App\Models\PublicationPermission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * Cuisines, themed collections and the owner preview in the site design.
 * Every public list stays behind the PublicationGate; publishing a theme
 * publishes no recipe.
 */
class ThemesAndCuisinesTest extends TestCase
{
    use GrantsPublication;
    use MakesArchiveRecords;
    use ResetsDatabase;

    private function admin(): User
    {
        $user = User::query()->create(['name' => 'A', 'email' => 'a@example.test', 'password' => 'secret-password-1']);
        $user->forceFill(['is_admin' => true])->save();

        return $user;
    }

    private function record(string $slug, string $title, bool $visible, string $culture = 'united-kingdom'): int
    {
        $id = $this->insertArchive(['source_slug' => $slug, 'title' => $title, 'title_original' => $title, 'culture' => $culture,
            'status' => $visible ? 'published' : 'draft']);
        if ($visible) {
            $this->makeVisible(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id);
        }

        return $id;
    }

    private function theme(string $slug, string $status, array $ids): CatalogTheme
    {
        $theme = new CatalogTheme(['slug' => $slug, 'title' => 'Theme '.$slug, 'summary' => 'Summary of '.$slug]);
        $theme->status = $status;
        $theme->save();
        foreach (array_values($ids) as $i => $id) {
            DB::table('catalog_theme_items')->insert(['catalog_theme_id' => $theme->id, 'archive_recipe_id' => $id, 'position' => $i + 1]);
        }

        return $theme;
    }

    public function test_cuisines_page_counts_only_visible_recipes(): void
    {
        $this->record('hidden-a', 'Hidden Alpha', false, 'sweden');
        $this->get('/historical-recipes/cuisines')->assertOk()
            ->assertSee('Cuisines of the world')->assertSee('Swedish')
            ->assertSee('<meta name="robots" content="noindex,follow">', false)
            ->assertDontSee('Hidden Alpha');

        $this->record('shown-a', 'Shown Alpha', true);
        $this->get('/historical-recipes/cuisines')->assertOk()
            ->assertSee('<meta name="robots" content="index,follow">', false)
            ->assertSeeInOrder(['British', '<small>1</small>'], false);
    }

    public function test_cuisine_page_lists_visible_recipes_and_404s_for_unknown(): void
    {
        $this->record('hidden-b', 'Hidden Beta', false);
        $this->get('/historical-recipes/cuisine/united-kingdom')->assertOk()
            ->assertSee('No published British recipes yet')
            ->assertSee('<meta name="robots" content="noindex,follow">', false)
            ->assertDontSee('Hidden Beta');

        $this->record('shown-b', 'Shown Beta', true);
        $this->get('/historical-recipes/cuisine/united-kingdom')->assertOk()
            ->assertSee('Shown Beta')->assertDontSee('Hidden Beta')
            ->assertSee('<meta name="robots" content="index,follow">', false);
        $this->get('/historical-recipes/cuisine/atlantis')->assertNotFound();
        $this->get('/historical-recipes/cuisine/united-kingdom?page=9')->assertNotFound();
    }

    public function test_theme_page_needs_a_published_theme_with_a_visible_recipe(): void
    {
        $hidden = $this->record('hidden-c', 'Hidden Gamma', false);
        $shown = $this->record('shown-c', 'Shown Gamma', true);

        $draft = $this->theme('winter-draft', CatalogTheme::STATUS_DRAFT, [$shown]);
        $this->get('/historical-recipes/themes/winter-draft')->assertNotFound();

        $onlyHidden = $this->theme('only-hidden', CatalogTheme::STATUS_PUBLISHED, [$hidden]);
        $this->get('/historical-recipes/themes/only-hidden')->assertNotFound();

        $this->theme('winter', CatalogTheme::STATUS_PUBLISHED, [$hidden, $shown]);
        $this->get('/historical-recipes/themes/winter')->assertOk()
            ->assertSee('Theme winter')->assertSee('Shown Gamma')->assertDontSee('Hidden Gamma');

        // Home, collections index and catalog list only the visible theme.
        foreach (['/', '/historical-recipes', '/historical-recipes/browse'] as $url) {
            $this->get($url)->assertOk()->assertSee('Theme winter')
                ->assertDontSee('Theme winter-draft')->assertDontSee('Theme only-hidden');
        }
        $this->get('/historical-recipes/browse?theme=winter')->assertOk()->assertSee('Shown Gamma')->assertDontSee('Hidden Gamma');
        // A draft theme is not a usable filter.
        $this->get('/historical-recipes/browse?theme=winter-draft')->assertOk()->assertDontSee('Shown Gamma');
        $this->assertNotNull($draft->id + $onlyHidden->id);
    }

    public function test_admin_manages_themes_without_publishing_recipes(): void
    {
        $hidden = $this->record('hidden-d', 'Hidden Delta', false);
        $admin = $this->admin();

        $this->actingAs($admin)->post('/admin/themes', ['title' => 'Soups', 'slug' => 'soups', 'summary' => 'Warm soups'])
            ->assertRedirect();
        $theme = CatalogTheme::query()->where('slug', 'soups')->firstOrFail();
        $this->assertSame(CatalogTheme::STATUS_DRAFT, $theme->status);

        $this->actingAs($admin)->post("/admin/themes/{$theme->id}/recipes", ['ids' => "{$hidden}, 999999"])
            ->assertSessionHas('status', '1 recipe(s) added. 1 ID(s) not found.');
        $this->actingAs($admin)->post("/admin/themes/{$theme->id}/status", ['status' => 'published'])->assertRedirect();
        $this->assertTrue($theme->fresh()->isPublished());

        // The recipe stays a draft and the theme stays invisible.
        $this->assertSame('draft', DB::table('archive_recipes')->where('id', $hidden)->value('status'));
        $this->assertSame(0, DB::table('publication_permissions')->count());
        $this->get('/historical-recipes/themes/soups')->assertNotFound();

        $this->actingAs($admin)->get("/admin/themes/{$theme->id}")->assertOk()->assertSee('Hidden Delta')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->actingAs($admin)->post('/admin/themes', ['title' => 'Dup', 'slug' => 'soups'])->assertSessionHasErrors('slug');
        $this->actingAs($admin)->post('/admin/themes', ['title' => 'Bad', 'slug' => 'Bad Slug!'])->assertSessionHasErrors('slug');
        $this->actingAs($admin)->delete("/admin/themes/{$theme->id}/recipes/{$hidden}")->assertRedirect();
        $this->assertSame(0, DB::table('catalog_theme_items')->count());
        $this->actingAs($admin)->delete("/admin/themes/{$theme->id}")->assertRedirect(route('admin.themes.index'));
        $this->assertSame(1, DB::table('archive_recipes')->count());

        $user = User::query()->create(['name' => 'U', 'email' => 'u@example.test', 'password' => 'secret-password-1']);
        $this->actingAs($user)->get('/admin/themes')->assertForbidden();
        $this->actingAs($user)->post('/admin/themes', ['title' => 'X', 'slug' => 'x'])->assertForbidden();
    }

    public function test_owner_preview_uses_the_site_design_and_stays_private(): void
    {
        $id = $this->record('draft-e', 'Draft Epsilon', false);
        $this->get("/admin/catalog/{$id}/preview")->assertRedirect(route('admin.login'));

        $this->actingAs($this->admin())->get("/admin/catalog/{$id}/preview")->assertOk()
            ->assertSee('Draft Epsilon')->assertSee('Owner preview')->assertSee('Not public')
            ->assertSee('class="mf-tabs"', false)
            ->assertSee('<meta name="robots" content="noindex,nofollow">', false)
            ->assertDontSee('application/ld+json', false)
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/historical-recipes/victorian-britain/draft-e')->assertNotFound();
    }

    public function test_metadata_only_record_preview_shows_no_text(): void
    {
        $id = $this->insertArchive(['source_slug' => 'meta-f', 'title' => 'Meta Phi', 'status' => 'draft', 'content_policy' => 'metadata_only',
            'ingredients' => json_encode([]), 'directions' => json_encode([]), 'body_markdown' => '']);
        $this->actingAs($this->admin())->get("/admin/catalog/{$id}/preview")->assertOk()
            ->assertSee('Text not stored for this source.')->assertDontSee('class="mf-tabs"', false);
    }

    public function test_sitemap_lists_cuisines_and_themes_only_with_visible_recipes(): void
    {
        $hidden = $this->record('hidden-g', 'Hidden G', false, 'sweden');
        $this->theme('drafty', CatalogTheme::STATUS_PUBLISHED, [$hidden]);
        $xml = $this->get(route('sitemap.pages'))->assertOk()->getContent();
        $this->assertStringNotContainsString('/historical-recipes/cuisine', $xml);
        $this->assertStringNotContainsString('/themes/', $xml);

        $shown = $this->record('shown-g', 'Shown G', true);
        $this->theme('visible-theme', CatalogTheme::STATUS_PUBLISHED, [$shown]);
        $xml = $this->get(route('sitemap.pages'))->assertOk()->getContent();
        $this->assertStringContainsString('<loc>'.route('archive-recipes.cuisines').'</loc>', $xml);
        $this->assertStringContainsString('<loc>'.route('archive-recipes.cuisine', 'united-kingdom').'</loc>', $xml);
        $this->assertStringNotContainsString(route('archive-recipes.cuisine', 'sweden').'<', $xml);
        $this->assertStringContainsString('/historical-recipes/themes/visible-theme</loc>', $xml);
        $this->assertStringNotContainsString('/themes/drafty', $xml);
    }
}
