<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Cuisine;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use App\Models\RecipeIngredient;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\ReadsSitemaps;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * Recipes with status "draft" must be invisible to visitors on every page,
 * while published recipes keep working exactly as before.
 */
class DraftVisibilityTest extends TestCase
{
    use GrantsPublication;
    use ReadsSitemaps;
    use ResetsDatabase;

    private const DRAFT_TITLE = 'Secret Draft Stew';

    private const DRAFT_SLUG = 'secret-draft-stew';

    private const DRAFT_INGREDIENT = 'Juniper';

    private Recipe $published;

    private Recipe $draft;

    protected function setUp(): void
    {
        parent::setUp();

        $soups = Category::create(['name' => 'Soups', 'slug' => 'soups']);
        $polish = Cuisine::create(['name' => 'Polish', 'slug' => 'polish']);
        // A category and a cuisine that hold only a draft.
        $desserts = Category::create(['name' => 'Desserts', 'slug' => 'desserts']);
        $hidden = Cuisine::create(['name' => 'Hidden', 'slug' => 'hidden']);

        $this->published = $this->makeRecipe('Barley Soup', 'barley-soup', Recipe::STATUS_PUBLISHED, $soups, $polish, 'Barley');
        $this->draft = $this->makeRecipe(self::DRAFT_TITLE, self::DRAFT_SLUG, Recipe::STATUS_DRAFT, $soups, $polish, self::DRAFT_INGREDIENT);
        $this->makeRecipe('Draft Only Pudding', 'draft-only-pudding', Recipe::STATUS_DRAFT, $desserts, $hidden, 'Sago');
    }

    private function makeRecipe(string $title, string $slug, string $status, Category $category, Cuisine $cuisine, string $ingredient): Recipe
    {
        $recipe = Recipe::create([
            'title' => $title,
            'slug' => $slug,
            'category_id' => $category->id,
            'cuisine_id' => $cuisine->id,
            'ingredients_raw' => "1 cup — {$ingredient}",
            'instructions' => "Cook the {$ingredient} slowly.",
            'source_name' => 'TheMealDB',
            'status' => $status,
        ]);
        $recipe->ingredients()->create(['position' => 1, 'raw' => "1 cup — {$ingredient}", 'quantity' => '1 cup', 'name' => $ingredient]);
        // "Published" here means visible: rights cleared and publication granted by a person.
        if ($status === Recipe::STATUS_PUBLISHED) {
            $this->setPublishedStatus(PublicationPermission::TYPE_RECIPE, $recipe->id);
            $this->makeVisible(PublicationPermission::TYPE_RECIPE, $recipe->id);
            $recipe->refresh();
        }

        return $recipe;
    }

    private function assertNoDraft($response): void
    {
        $response->assertDontSee(self::DRAFT_TITLE)
            ->assertDontSee(self::DRAFT_SLUG, false)
            ->assertDontSee('Draft Only Pudding')
            ->assertDontSee('draft-only-pudding', false);
    }

    public function test_direct_link_to_a_draft_returns_404(): void
    {
        $this->assertNoDraft($this->get('/recipes/'.self::DRAFT_SLUG)->assertNotFound());
        $this->get('/recipes/draft-only-pudding')->assertNotFound();
        $this->head('/recipes/'.self::DRAFT_SLUG)->assertNotFound();
    }

    public function test_direct_link_to_a_published_recipe_still_works(): void
    {
        $this->get('/recipes/barley-soup')
            ->assertOk()
            ->assertSee('Barley Soup')
            ->assertSee('Cook the Barley slowly.')
            ->assertSee('<meta name="robots" content="index,follow">', false);
    }

    public function test_home_page_lists_only_published_recipes(): void
    {
        $response = $this->get('/')->assertOk()->assertSee('Barley Soup')->assertSee('1 recipe');
        $this->assertNoDraft($response);
    }

    public function test_home_page_filters_do_not_reveal_drafts(): void
    {
        foreach (['/?q=Secret', '/?q='.self::DRAFT_INGREDIENT, '/?category=soups', '/?cuisine=polish',
            '/?category=desserts', '/?cuisine=hidden', '/?q=Stew&category=soups&cuisine=polish'] as $uri) {
            $this->assertNoDraft($this->get($uri)->assertOk());
        }

        $this->get('/?category=desserts')->assertOk()->assertSee('0 recipes');
    }

    public function test_search_past_the_last_page_and_without_results_says_so_plainly(): void
    {
        $this->get('/search?q=Barley&page=50')->assertOk()->assertSee('1 result', false)
            ->assertSee('This page is past the last page of results.')->assertDontSee('No recipes found.');
        $this->get('/search?q=Zzzqxy')->assertOk()->assertSee('No recipes found.')->assertDontSee('No exact matches');
    }

    public function test_search_finds_published_recipes_but_never_drafts(): void
    {
        $this->get('/search?q=Barley')->assertOk()->assertSee('Barley Soup')->assertSee('1 result', false);

        foreach (['Secret', 'Draft', 'Stew', self::DRAFT_INGREDIENT, 'Pudding', 'Sago'] as $term) {
            $response = $this->get('/search?q='.$term)->assertOk()->assertSee('0 results', false);
            $this->assertNoDraft($response);
        }
    }

    public function test_category_and_cuisine_pages_list_only_published_recipes(): void
    {
        foreach (['/categories/soups', '/cuisines/polish'] as $uri) {
            $response = $this->get($uri)->assertOk()->assertSee('Barley Soup')->assertSee('1 recipe');
            $this->assertNoDraft($response);
        }

        foreach (['/categories/desserts', '/cuisines/hidden'] as $uri) {
            $response = $this->get($uri)->assertOk()->assertSee('0 recipes');
            $this->assertNoDraft($response);
        }
    }

    public function test_category_and_cuisine_counts_ignore_drafts(): void
    {
        $this->get('/categories')->assertOk()
            ->assertSeeInOrder(['Desserts', '0 recipes', 'Soups', '1 recipe']);

        $this->get('/cuisines')->assertOk()
            ->assertSeeInOrder(['Hidden', '0 recipes', 'Polish', '1 recipe']);
    }

    public function test_related_recipes_never_include_drafts(): void
    {
        $this->assertNoDraft($this->get('/recipes/barley-soup')->assertOk());
    }

    public function test_sitemap_lists_published_recipes_and_never_drafts(): void
    {
        $response = $this->sitemapResponse()
            ->assertSee(route('recipes.show', 'barley-soup'), false);
        $this->assertNoDraft($response);
    }

    public function test_old_index_drafts_setting_cannot_reveal_drafts(): void
    {
        config(['macfood.index_drafts' => true]);

        $this->get('/recipes/'.self::DRAFT_SLUG)->assertNotFound();
        $this->assertNoDraft($this->sitemapResponse());
        $this->assertNoDraft($this->get('/search?q=Secret')->assertOk());
    }

    public function test_no_public_page_mentions_a_draft(): void
    {
        foreach (['/', '/search', '/categories', '/cuisines', '/categories/soups', '/cuisines/polish',
            '/recipes/barley-soup', '/about', '/contact', '/privacy-policy', '/terms', '/sitemap.xml', '/robots.txt'] as $uri) {
            $this->assertNoDraft($this->getPageOrSitemap($uri)->assertOk());
        }
    }

    public function test_hiding_drafts_changes_no_data(): void
    {
        $before = [
            Recipe::orderBy('id')->get()->map->getAttributes()->all(),
            RecipeIngredient::orderBy('id')->get()->map->getAttributes()->all(),
        ];

        foreach (['/', '/search?q=Secret', '/categories', '/cuisines', '/categories/soups', '/cuisines/polish',
            '/recipes/barley-soup', '/recipes/'.self::DRAFT_SLUG, '/sitemap.xml'] as $uri) {
            $this->getPageOrSitemap($uri);
        }

        $after = [
            Recipe::orderBy('id')->get()->map->getAttributes()->all(),
            RecipeIngredient::orderBy('id')->get()->map->getAttributes()->all(),
        ];

        $this->assertSame($before, $after);
        $this->assertSame(3, Recipe::count());
        $this->assertSame(Recipe::STATUS_DRAFT, $this->draft->fresh()->status);
        $this->assertSame(Recipe::STATUS_PUBLISHED, $this->published->fresh()->status);
    }

    public function test_model_scopes(): void
    {
        $this->assertSame(['barley-soup'], Recipe::published()->pluck('slug')->all());
        $this->assertSame(['barley-soup'], Recipe::indexable()->pluck('slug')->all());
        $this->assertTrue($this->published->isPublished());
        $this->assertFalse($this->draft->isPublished());
        $this->assertFalse($this->draft->isIndexable());
    }
}
