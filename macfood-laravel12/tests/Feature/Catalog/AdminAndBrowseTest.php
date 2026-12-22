<?php

namespace Tests\Feature\Catalog;

use App\Models\ArchiveRecipe;
use App\Models\PublicationPermission;
use App\Models\RecipeEdition;
use App\Models\User;
use App\Support\Catalog\CatalogFilters;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

class AdminAndBrowseTest extends TestCase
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

    public function test_admin_area_needs_an_administrator(): void
    {
        $this->get('/admin')->assertRedirect(route('admin.login'));
        $this->get('/admin/catalog')->assertRedirect(route('admin.login'));

        $user = User::query()->create(['name' => 'U', 'email' => 'u@example.test', 'password' => 'secret-password-1']);
        $this->actingAs($user)->get('/admin')->assertForbidden();
        $this->actingAs($user)->post('/admin/catalog/1/editions', [])->assertForbidden();
        $this->actingAs($user)->get('/admin/catalog/999999')->assertForbidden();
        $this->assertFalse($user->fresh()->is_admin, 'is_admin is not mass-assignable');
        $user->fill(['is_admin' => true]);
        $this->assertFalse((bool) $user->is_admin);
    }

    public function test_login_accepts_only_administrators(): void
    {
        User::query()->create(['name' => 'U', 'email' => 'u@example.test', 'password' => 'secret-password-1']);
        $this->post('/admin/login', ['email' => 'u@example.test', 'password' => 'secret-password-1'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->admin();
        $this->post('/admin/login', ['email' => 'a@example.test', 'password' => 'secret-password-1'])->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticated();
    }

    public function test_admin_pages_are_noindex_and_show_drafts(): void
    {
        $id = $this->insertArchive(['status' => 'draft', 'culture' => 'united-kingdom']);
        $admin = $this->admin();
        $this->actingAs($admin)->get('/admin')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->actingAs($admin)->get('/admin/catalog?culture=united-kingdom&sort=-year')->assertOk()->assertSee('A Test Pudding');
        $this->actingAs($admin)->get('/admin/catalog?culture=sweden')->assertOk()->assertDontSee('A Test Pudding');
        $this->actingAs($admin)->get("/admin/catalog/{$id}")->assertOk()->assertSee('Original text');
        $this->actingAs($admin)->get("/admin/catalog/{$id}/preview")->assertOk()->assertSee('Not public');
    }

    public function test_an_edition_never_changes_the_original_or_publishes(): void
    {
        $id = $this->insertArchive(['status' => 'draft']);
        $before = (array) DB::table('archive_recipes')->where('id', $id)->first();
        $admin = $this->admin();

        $this->actingAs($admin)->post("/admin/catalog/{$id}/editions", [
            'title' => 'Edited', 'ingredients' => "suet\nflour", 'directions' => "Mix.\nBoil.",
        ])->assertRedirect();
        $edition = RecipeEdition::query()->sole();
        $this->assertSame(1, $edition->version);
        $this->assertSame(['suet', 'flour'], $edition->ingredients);
        $this->assertSame($before['record_sha256'], $edition->based_on_sha256);

        $this->actingAs($admin)->post("/admin/editions/{$edition->id}/decision", ['decision' => 'approved'])->assertRedirect();
        $this->assertSame('approved', $edition->fresh()->status);
        $this->actingAs($admin)->post("/admin/editions/{$edition->id}/decision", ['decision' => 'rejected'])->assertStatus(409);

        $after = (array) DB::table('archive_recipes')->where('id', $id)->first();
        $this->assertEquals($before, $after);
        $this->assertSame('draft', $after['status']);
    }

    public function test_metadata_only_record_gets_no_edition(): void
    {
        $id = $this->insertArchive(['status' => 'draft', 'content_policy' => 'metadata_only', 'body_markdown' => null, 'ingredients' => null, 'directions' => null]);
        $this->actingAs($this->admin())->post("/admin/catalog/{$id}/editions", ['title' => 'x', 'ingredients' => 'a', 'directions' => 'b'])
            ->assertSessionHasErrors('edition');
        $this->assertSame(0, RecipeEdition::query()->count());
    }

    public function test_public_browse_shows_only_gate_approved_records(): void
    {
        $hidden = $this->insertArchive(['status' => 'draft', 'culture' => 'united-kingdom', 'source_slug' => 'hidden-one', 'title' => 'Hidden One', 'title_original' => 'Hidden One']);
        $shown = $this->insertArchive(['culture' => 'united-kingdom', 'source_slug' => 'shown-one', 'title' => 'Shown One', 'title_original' => 'Shown One']);
        $this->makeVisible(PublicationPermission::TYPE_ARCHIVE_RECIPE, $shown);

        $this->get('/historical-recipes/browse')->assertOk()->assertSee('Shown One')->assertDontSee('Hidden One')
            ->assertSee('<meta name="robots" content="index,follow">', false);
        $this->get('/historical-recipes/browse?culture=united-kingdom&sort=-title')->assertOk()->assertSee('Shown One')
            ->assertSee('<meta name="robots" content="noindex,follow">', false)
            ->assertSee('<link rel="canonical" href="'.route('archive-recipes.browse').'">', false);
        $this->get('/historical-recipes/browse?culture=sweden')->assertOk()->assertDontSee('Shown One');
        // Admin-only filters are ignored on the public site.
        $this->get('/historical-recipes/browse?status=draft&group=1')->assertOk()->assertDontSee('Hidden One');
        $this->assertSame(1, ArchiveRecipe::query()->visibleOnSite(PublicationPermission::SCOPE_LISTING)->count());
        $this->assertNotNull($hidden);
    }

    public function test_public_browse_ignores_filters_built_on_unverified_claims(): void
    {
        $request = Request::create('/historical-recipes/browse', 'GET', ['source' => 'x', 'decade' => '1880', 'sort' => '-year', 'group' => '1', 'q' => 'pie']);
        $public = CatalogFilters::fromRequest($request, admin: false);
        $this->assertSame(['q' => 'pie'], $public->values);
        $admin = CatalogFilters::fromRequest($request, admin: true);
        $this->assertSame(['q', 'sort', 'source', 'decade', 'group'], array_keys($admin->values));
    }

    public function test_archive_claims_are_read_only_in_admin_code(): void
    {
        $allowed = ['Support/Catalog/ArchiveClaims.php', 'Support/Catalog/CatalogFilters.php', 'Http/Controllers/Admin/CatalogController.php'];
        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            if (str_contains($file->getContents(), 'ArchiveClaims')) {
                $this->assertContains($file->getRelativePathname(), $allowed);
            }
        }
        foreach (Finder::create()->files()->in(resource_path('views'))->name('*.php') as $file) {
            if (str_contains($file->getContents(), 'ArchiveClaims')) {
                $this->assertStringStartsWith('admin'.DIRECTORY_SEPARATOR, $file->getRelativePathname());
            }
        }
    }

    public function test_robots_disallows_admin(): void
    {
        $this->get('/robots.txt')->assertOk()->assertSee('Disallow: /admin');
    }
}
