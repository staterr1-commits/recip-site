<?php

namespace Tests\Feature;

use App\Models\ArchiveRecipe;
use App\Models\Category;
use App\Models\Cuisine;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use App\Support\Publication\PublicationGate;
use DOMDocument;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * A record whose stored slug gives no URL (an empty recipe slug, an archive
 * slug or collection outside [a-z0-9-]+) must not break any page: it is shown
 * without a link and left out of the sitemap. The slug is never generated or
 * changed, and the publication gate decides exactly as before.
 */
class EmptySlugSafetyTest extends TestCase
{
    use GrantsPublication;
    use MakesArchiveRecords;
    use ResetsDatabase;

    private Category $soups;

    private Cuisine $polish;

    private function recipe(string $title, string $slug, bool $visible = true): Recipe
    {
        $recipe = Recipe::create(['title' => $title, 'slug' => 'tmp-'.md5($title), 'instructions' => "Cook the {$title}.", 'locale' => 'en']);
        DB::table('recipes')->where('id', $recipe->id)->update(['slug' => $slug, 'category_id' => $this->soups->id, 'cuisine_id' => $this->polish->id]);
        if ($visible) {
            $this->setPublishedStatus(PublicationPermission::TYPE_RECIPE, $recipe->id);
            $this->makeVisible(PublicationPermission::TYPE_RECIPE, $recipe->id);
        }

        return $recipe->fresh();
    }

    /**
     * @return array{broken: Recipe, good: Recipe, draft: Recipe}
     */
    private function site(): array
    {
        $this->soups = Category::create(['name' => 'Soups', 'slug' => 'soups']);
        $this->polish = Cuisine::create(['name' => 'Polish', 'slug' => 'polish']);

        return [
            'broken' => $this->recipe('Nameless Barley Broth', ''),
            'good' => $this->recipe('Beetroot Barley Soup', 'beetroot-barley-soup'),
            'draft' => $this->recipe('Draft Sorrel Soup', 'draft-sorrel-soup', false),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function rows(): array
    {
        $out = [];
        foreach (['recipes', 'archive_recipes', 'publication_permissions', 'editorial_decisions', 'categories', 'cuisines'] as $table) {
            $out[$table] = hash('sha256', (string) json_encode(DB::table($table)->orderBy('id')->get()));
        }

        return $out;
    }

    public function test_page_url_is_null_only_when_no_url_can_be_built(): void
    {
        ['broken' => $broken, 'good' => $good] = $this->site();

        $this->assertNull($broken->pageUrl());
        $this->assertSame(route('recipes.show', $good), $good->pageUrl());
        $this->assertSame('', Recipe::find($broken->id)->slug, 'the slug is not generated or changed');
    }

    public function test_pages_listing_a_recipe_with_an_empty_slug_answer_200(): void
    {
        ['good' => $good] = $this->site();
        $emptyLink = 'href="'.url('/recipes').'/"';

        foreach (['/', '/categories/soups', '/cuisines/polish', '/search?q=Barley'] as $uri) {
            $this->get($uri)->assertOk()
                ->assertSee('Nameless Barley Broth')
                ->assertSee(route('recipes.show', $good), false)
                ->assertDontSee($emptyLink, false);
        }
    }

    public function test_other_recipe_pages_stay_available(): void
    {
        ['good' => $good] = $this->site();

        // The related block of a recipe in the same category lists the broken one.
        $this->get(route('recipes.show', $good))->assertOk()->assertSee('Beetroot Barley Soup')->assertSee('Nameless Barley Broth');
        $this->get('/recipes/')->assertNotFound();
    }

    public function test_the_sitemap_is_built_and_leaves_the_recipe_without_url_out(): void
    {
        ['good' => $good] = $this->site();

        $this->get('/sitemap.xml')->assertOk()->assertSee(route('sitemap.recipes', ['page' => 1]), false);
        $xml = $this->get('/sitemap-recipes-1.xml')->assertOk()->getContent();

        $dom = new DOMDocument;
        $this->assertTrue($dom->loadXML($xml, LIBXML_NONET), 'well-formed XML');
        preg_match_all('#<loc>([^<]*)</loc>#', $xml, $m);
        $this->assertSame([route('recipes.show', $good)], $m[1], 'only the recipe with a URL; no empty <loc>');
    }

    public function test_the_publication_gate_and_the_data_are_unchanged(): void
    {
        ['broken' => $broken, 'good' => $good, 'draft' => $draft] = $this->site();
        $gate = app(PublicationGate::class);
        $decisions = fn () => collect(PublicationPermission::SCOPES)->flatMap(fn ($scope) => [
            "broken:{$scope}" => $gate->evaluate($broken->fresh(), $scope)->allowed,
            "good:{$scope}" => $gate->evaluate($good->fresh(), $scope)->allowed,
            "draft:{$scope}" => $gate->evaluate($draft->fresh(), $scope)->allowed,
        ])->all();
        $before = $decisions();
        $rows = $this->rows();
        $this->assertTrue($before['broken:sitemap'], 'the gate still allows it; only its URL is missing');
        $this->assertFalse($before['draft:web_page']);

        foreach (['/', '/categories/soups', '/search?q=Soup', route('recipes.show', $good), '/sitemap.xml', '/sitemap-recipes-1.xml'] as $uri) {
            $this->get($uri)->assertOk()->assertDontSee('Draft Sorrel Soup');
        }
        $this->get(route('recipes.show', $draft))->assertNotFound();

        $this->assertSame($before, $decisions());
        $this->assertSame($rows, $this->rows(), 'no record was rewritten, published or deleted');
        $this->assertSame(2, Recipe::query()->visibleOnSite(PublicationPermission::SCOPE_LISTING)->count());
    }

    public function test_archive_records_without_a_valid_url_do_not_break_pages(): void
    {
        $good = $this->insertArchive(['source_slug' => 'good-pudding', 'record_sha256' => hash('sha256', 'good')]);
        $badSlug = $this->insertArchive(['source_slug' => 'Bad_Slug', 'title_original' => 'Odd Slug Pudding', 'record_sha256' => hash('sha256', 'bad')]);
        $emptySlug = $this->insertArchive(['source_slug' => '', 'title_original' => 'Slugless Pudding', 'record_sha256' => hash('sha256', 'empty')]);
        foreach ([$good, $badSlug, $emptySlug] as $id) {
            $this->makeVisible(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id);
        }
        $rows = $this->rows();

        $this->assertNull(ArchiveRecipe::find($badSlug)->pageUrl());
        $this->assertNull(ArchiveRecipe::find($emptySlug)->pageUrl());
        $goodUrl = ArchiveRecipe::find($good)->pageUrl();
        $this->assertSame(route('archive-recipes.show', ['collection' => 'victorian-britain', 'slug' => 'good-pudding']), $goodUrl);

        foreach (['/historical-recipes/victorian-britain', '/search?q=Pudding'] as $uri) {
            $this->get($uri)->assertOk()->assertSee('Odd Slug Pudding')->assertSee('Slugless Pudding')->assertSee($goodUrl, false);
        }
        $this->get($goodUrl)->assertOk();
        preg_match_all('#<loc>([^<]*)</loc>#', $this->get('/sitemap-archive-1.xml')->assertOk()->getContent(), $m);
        $this->assertSame([$goodUrl], $m[1]);
        $this->assertSame($rows, $this->rows());
    }
}
