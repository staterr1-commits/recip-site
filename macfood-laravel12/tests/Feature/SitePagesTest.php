<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Cuisine;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\ReadsSitemaps;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

class SitePagesTest extends TestCase
{
    use GrantsPublication;
    use ReadsSitemaps;
    use ResetsDatabase;

    private function makeRecipe(array $overrides = []): Recipe
    {
        $category = Category::firstOrCreate(['name' => 'Seafood'], ['slug' => 'seafood']);
        $cuisine = Cuisine::firstOrCreate(['name' => 'Brazilian'], ['slug' => 'brazilian']);

        $recipe = Recipe::create(array_merge([
            'title' => 'Shrimp Fritters',
            'slug' => 'shrimp-fritters',
            'category_id' => $category->id,
            'cuisine_id' => $cuisine->id,
            'ingredients_raw' => "150g — Prawns\nSalt",
            'instructions' => "step 1\r\nHeat the oil.\r\n\r\nstep 2\r\nFry the prawns ▢ until golden.",
            'image_url' => 'https://www.themealdb.com/images/media/meals/example.jpg',
            'source_name' => 'TheMealDB',
            'status' => Recipe::STATUS_DRAFT,
        ], $overrides));
        $recipe->ingredients()->createMany([
            ['position' => 1, 'raw' => '150g — Prawns', 'quantity' => '150g', 'name' => 'Prawns'],
            ['position' => 2, 'raw' => 'Salt', 'quantity' => null, 'name' => 'Salt'],
        ]);
        // "Published" here means visible: rights cleared and publication granted by a person.
        if (($overrides['status'] ?? null) === Recipe::STATUS_PUBLISHED) {
            $this->setPublishedStatus(PublicationPermission::TYPE_RECIPE, $recipe->id);
            $this->makeVisible(PublicationPermission::TYPE_RECIPE, $recipe->id);
            $recipe->refresh();
        }

        return $recipe;
    }

    public function test_public_pages_respond(): void
    {
        $this->makeRecipe(['status' => Recipe::STATUS_PUBLISHED]);

        foreach (['/', '/search', '/search?q=prawn', '/categories', '/categories/seafood', '/cuisines', '/cuisines/brazilian',
            '/recipes/shrimp-fritters', '/privacy-policy', '/terms', '/about', '/contact'] as $uri) {
            $this->get($uri)->assertOk();
        }
    }

    public function test_recipe_page_shows_content_without_external_images(): void
    {
        $recipe = $this->makeRecipe(['status' => Recipe::STATUS_PUBLISHED]);

        $response = $this->get('/recipes/shrimp-fritters')
            ->assertOk()
            ->assertSee('Shrimp Fritters')
            ->assertSee('Prawns')
            ->assertSee('150g')
            ->assertSee('Heat the oil.')
            ->assertSee('Fry the prawns until golden.')
            ->assertDontSee('step 1')
            ->assertDontSee('themealdb.com/images', false)
            ->assertSee('"@type":"Recipe"', false)
            ->assertDontSee('<meta name="robots" content="noindex,follow">', false);

        // Display formatting must not change stored text.
        $this->assertSame("step 1\r\nHeat the oil.\r\n\r\nstep 2\r\nFry the prawns ▢ until golden.", $recipe->fresh()->instructions);
        $this->assertSame(['Heat the oil.', 'Fry the prawns until golden.'], $recipe->instructionSteps());
    }

    public function test_footer_has_legal_links_on_every_page(): void
    {
        foreach (['/', '/about', '/categories'] as $uri) {
            $this->get($uri)
                ->assertSee(route('privacy'), false)
                ->assertSee(route('terms'), false)
                ->assertSee(route('about'), false)
                ->assertSee(route('contact'), false);
        }
    }

    public function test_unknown_recipe_returns_404(): void
    {
        $this->get('/recipes/does-not-exist')->assertNotFound();
    }

    public function test_sitemap_excludes_drafts_and_robots_points_to_it(): void
    {
        $this->makeRecipe();
        $this->makeRecipe(['title' => 'Published Dish', 'slug' => 'published-dish', 'status' => Recipe::STATUS_PUBLISHED]);

        $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $this->sitemapResponse()
            ->assertSee(route('recipes.show', 'published-dish'), false)
            ->assertDontSee(route('recipes.show', 'shrimp-fritters'), false)
            ->assertSee(route('categories.show', 'seafood'), false);

        $this->get('/robots.txt')->assertOk()->assertSee('Sitemap: '.route('sitemap'), false);
    }

    public function test_contact_form_stores_message_and_validates(): void
    {
        $this->post('/contact', ['name' => '', 'email' => 'bad', 'message' => 'x'])
            ->assertSessionHasErrors(['name', 'email', 'message']);

        $this->post('/contact', ['name' => 'Ann', 'email' => 'ann@example.com', 'message' => 'Hello there, great site!'])
            ->assertRedirect('/contact');

        $this->assertDatabaseHas('contact_messages', ['email' => 'ann@example.com']);
    }

    public function test_search_escapes_like_wildcards(): void
    {
        $this->makeRecipe();

        $this->get('/search?q=%25')->assertOk()->assertSee('0 results', false);
    }
}
