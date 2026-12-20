<?php

namespace Tests\Feature\Stage2;

use App\Models\Category;
use App\Models\Cuisine;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use App\Models\RightsAssessment;
use App\Models\RightsComponent;
use App\Support\Attribution\RightsAssessor;
use App\Support\Publication\PublicationGate;
use App\Support\Publication\PublicationPermissions;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ReadsSitemaps;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * Plan 2.7: revoking a cleared decision blocks the permission, and the recipe
 * disappears from its page (404), listings, search and the sitemap. Only a
 * new grant by a person brings it back.
 */
class RevocationTest extends TestCase
{
    use GrantsPublication;
    use MakesArchiveRecords;
    use ReadsSitemaps;
    use ResetsDatabase;

    private int $archiveId;

    private Recipe $recipe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->archiveId = $this->insertArchive(['source_slug' => 'quince-marmalade', 'title' => 'Quince Marmalade', 'title_original' => 'Quince Marmalade']);
        $this->makeVisible(PublicationPermission::TYPE_ARCHIVE_RECIPE, $this->archiveId);

        $category = Category::create(['name' => 'Preserves', 'slug' => 'preserves']);
        $cuisine = Cuisine::create(['name' => 'British', 'slug' => 'british']);
        $this->recipe = Recipe::create(['title' => 'Quince Cheese', 'slug' => 'quince-cheese', 'category_id' => $category->id, 'cuisine_id' => $cuisine->id,
            'ingredients_raw' => 'Quinces', 'instructions' => 'Boil.', 'status' => 'published', 'locale' => 'en']);
        $this->setPublishedStatus(PublicationPermission::TYPE_RECIPE, $this->recipe->id);
        $this->makeVisible(PublicationPermission::TYPE_RECIPE, $this->recipe->id);
    }

    private function assertVisible(bool $visible): void
    {
        $page = $this->get('/historical-recipes/victorian-britain/quince-marmalade');
        $visible ? $page->assertOk() : $page->assertNotFound();
        $modern = $this->get('/recipes/quince-cheese');
        $visible ? $modern->assertOk() : $modern->assertNotFound();

        foreach (['/search?q=quince', '/historical-recipes', '/', '/categories/preserves', '/cuisines/british', '/sitemap.xml'] as $uri) {
            $html = $this->getPageOrSitemap($uri)->getContent();
            foreach (['Quince Cheese' => ['/search?q=quince', '/', '/categories/preserves', '/cuisines/british'], 'quince-cheese' => ['/sitemap.xml'], 'Quince Marmalade' => ['/search?q=quince']] as $needle => $where) {
                if (in_array($uri, $where, true)) {
                    $visible ? $this->assertStringContainsString($needle, $html, $uri) : $this->assertStringNotContainsString($needle, $html, $uri);
                }
            }
        }
        $visible ? $this->get('/historical-recipes/victorian-britain')->assertOk()->assertSee('Quince Marmalade')
            : $this->get('/historical-recipes/victorian-britain')->assertNotFound();
    }

    private function originalTextUs(): RightsAssessment
    {
        $component = RightsComponent::query()->where('source_id', $this->defaultSource()->id)->where('component', 'original_text')->firstOrFail();

        return PublicationGate::currentAssessment($component->id, 'US');
    }

    public function test_revoking_a_cleared_decision_hides_everywhere_until_a_new_grant(): void
    {
        $this->assertVisible(true);

        app(RightsAssessor::class)->revoke($this->originalTextUs(), 'Jane Doe', 'New evidence about the editor');

        $permissions = app(PublicationPermissions::class);
        $this->assertSame('blocked', $permissions->current('archive_recipe', $this->archiveId)->status);
        $this->assertSame('blocked', $permissions->current('recipe', $this->recipe->id)->status);
        $this->assertVisible(false);

        // Clearing again does not unblock by itself...
        $component = RightsComponent::findOrFail($this->originalTextUs()->component_id);
        $this->clear($component, ['US']);
        $this->assertVisible(false);

        // ...only a new grant by a person does.
        $permissions->grant('archive_recipe', $this->archiveId, 'Jane Doe', 'Re-checked');
        $permissions->grant('recipe', $this->recipe->id, 'Jane Doe', 'Re-checked');
        $this->assertVisible(true);
    }

    public function test_a_changed_status_blocks_and_history_is_kept(): void
    {
        $old = $this->originalTextUs();
        $component = RightsComponent::findOrFail($old->component_id);

        app(RightsAssessor::class)->assess($component, 'US', RightsAssessment::RESTRICTED, 'none', 'Rights holder found', 'person', 'Jane Doe');

        $this->assertVisible(false);
        $this->assertSame('cleared', $old->fresh()->status, 'the old decision is kept unchanged');
        $this->assertSame($old->id, $this->originalTextUs()->supersedes_id);
        $this->assertSame(2, PublicationPermission::query()->where('publishable_type', 'archive_recipe')->where('publishable_id', $this->archiveId)->count());
    }

    public function test_publication_revoke_command_hides_the_recipe(): void
    {
        $this->assertSame(0, Artisan::call('publication:revoke', ['type' => 'archive_recipe', 'id' => $this->archiveId, '--by' => 'Jane Doe', '--reason' => 'Editorial', '--yes' => true]));
        $this->get('/historical-recipes/victorian-britain/quince-marmalade')->assertNotFound();
        $this->assertStringNotContainsString('Quince Marmalade', $this->get('/search?q=quince')->getContent());
    }
}
