<?php

namespace Tests\Feature;

use App\Models\ArchiveRecipe;
use App\Models\PublicationPermission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * The "Historical recipes" section: the list of collections and the
 * paginated collection pages. Only published records are ever listed.
 */
class ArchiveListingTest extends TestCase
{
    use GrantsPublication;
    use ResetsDatabase;

    private int $batchId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->batchId = DB::table('archive_import_batches')->insertGetId([
            'archive_sha256' => str_repeat('b', 64), 'source_repository' => 'test', 'source_commit' => 'test',
            'selection_version' => 'test', 'status' => 'completed', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Query builder on purpose: the model can only save drafts.
     */
    private function insertRecipe(string $collection, string $slug, string $title, string $status = ArchiveRecipe::STATUS_PUBLISHED, array $overrides = []): int
    {
        $id = DB::table('archive_recipes')->insertGetId(array_merge([
            'batch_id' => $this->batchId,
            'collection' => $collection,
            'source_slug' => $slug,
            'md_path' => "collections/{$collection}/recipes/{$slug}.md",
            'jsonl_line' => 1,
            'record_sha256' => hash('sha256', $collection.$slug),
            'quality_flags' => '[]',
            'needs_review' => false,
            'title' => $title,
            'title_original' => $title,
            'body_markdown' => '',
            'ingredients' => json_encode(['an egg']),
            'directions' => json_encode(['Boil it']),
            'source_author' => 'Eliza Leslie',
            'source_title' => "Miss Leslie's Complete Cookery",
            'source_year' => '1851',
            'source_url' => 'https://www.gutenberg.org/ebooks/60025',
            'license_claimed' => 'public-domain',
            'rights_group' => 1,
            'rights_basis_us' => 'US: published before 1931',
            'rights_basis_eu' => 'EU: E1',
            'text_layer' => 'English original',
            'editor_credit' => 'open-recipe-archive (Unlicense)',
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));

        // "Published" in these tests means visible: a person cleared the rights
        // and granted publication (stage 2 gate).
        if (($overrides['status'] ?? $status) === ArchiveRecipe::STATUS_PUBLISHED) {
            $this->makeVisible(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id);
        }

        return $id;
    }

    public function test_index_with_only_drafts_shows_no_collection_and_is_noindex(): void
    {
        $this->insertRecipe('ye-old-american', 'secret-draft', 'Secret Draft Pudding', ArchiveRecipe::STATUS_DRAFT);

        $this->get('/historical-recipes')
            ->assertOk()
            ->assertSee('<h1 class="mf-h1">Historical recipes</h1>', false)
            ->assertSee('will appear here soon')
            ->assertSee('<meta name="robots" content="noindex,follow">', false)
            ->assertDontSee('Early American')
            ->assertDontSee('/historical-recipes/ye-old-american', false)
            ->assertDontSee('Secret Draft Pudding');
    }

    public function test_index_lists_only_collections_with_published_recipes_and_counts_only_published(): void
    {
        $this->insertRecipe('ye-old-american', 'a', 'Apple Pie');
        $this->insertRecipe('ye-old-american', 'b', 'Bread Pudding');
        $this->insertRecipe('ye-old-american', 'c', 'Draft Cake', ArchiveRecipe::STATUS_DRAFT);
        $this->insertRecipe('louisiana-creole', 'd', 'Gumbo');
        $this->insertRecipe('jewish-kitchen', 'e', 'Only Draft', ArchiveRecipe::STATUS_DRAFT);

        $this->get('/historical-recipes')
            ->assertOk()
            ->assertSee('<meta name="robots" content="index,follow">', false)
            ->assertSeeInOrder(['Early American', '2 recipes', 'Louisiana Creole', '1 recipe'])
            ->assertSee('3 recipes in 2 collections')
            ->assertSee('href="'.route('archive-recipes.collection', 'ye-old-american').'"', false)
            ->assertSee('href="'.route('archive-recipes.collection', 'louisiana-creole').'"', false)
            ->assertDontSee('Jewish')
            ->assertDontSee('/historical-recipes/jewish-kitchen', false);
    }

    public function test_collection_page_lists_published_recipes_in_title_order_and_hides_drafts(): void
    {
        $this->insertRecipe('ye-old-american', 'to-make-wafers', 'To Make Wafers');
        $this->insertRecipe('ye-old-american', 'apple-pie', 'Apple Pie');
        $this->insertRecipe('ye-old-american', 'draft-cake', 'Draft Cake', ArchiveRecipe::STATUS_DRAFT);
        $this->insertRecipe('louisiana-creole', 'gumbo', 'Gumbo');

        $this->get('/historical-recipes/ye-old-american')
            ->assertOk()
            ->assertSee('Early American historical recipes')
            ->assertSee('2 recipes from old cookbooks')
            ->assertSeeInOrder(['Apple Pie', 'To Make Wafers'])
            ->assertSee('href="'.route('archive-recipes.show', ['ye-old-american', 'apple-pie']).'"', false)
            // Stage 2: the book comes from the bibliographic source; the legacy
            // source_year / source_author columns are never shown.
            ->assertSee('A Test Cookery Book')
            ->assertDontSee('1851')
            ->assertDontSee('Eliza Leslie')
            ->assertDontSee('Draft Cake')
            ->assertDontSee('draft-cake')
            ->assertDontSee('Gumbo');
    }

    public function test_collection_page_breadcrumb_links_home_and_section(): void
    {
        $this->insertRecipe('ye-old-american', 'apple-pie', 'Apple Pie');

        $this->get('/historical-recipes/ye-old-american')
            ->assertOk()
            ->assertSeeInOrder([
                'aria-label="Breadcrumb"',
                'href="'.route('home').'"', 'Home',
                'href="'.route('archive-recipes.index').'"', 'Historical recipes',
                'Early American',
            ], false);
    }

    public function test_collection_with_only_drafts_unknown_or_invalid_answers_404(): void
    {
        $this->insertRecipe('jewish-kitchen', 'draft', 'Only Draft', ArchiveRecipe::STATUS_DRAFT);

        $this->get('/historical-recipes/jewish-kitchen')->assertNotFound()->assertDontSee('Only Draft');
        $this->get('/historical-recipes/no-such-collection')->assertNotFound();
        $this->get('/historical-recipes/Ye_Old')->assertNotFound();
        $this->get('/historical-recipes/ye-old-american%27%20or%201=1')->assertNotFound();
    }

    public function test_collection_pagination_pages_canonical_and_past_last_page(): void
    {
        config(['macfood.per_page' => 2]);
        foreach (['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo'] as $title) {
            $this->insertRecipe('ye-old-american', strtolower($title), $title);
        }

        $this->get('/historical-recipes/ye-old-american')
            ->assertOk()
            ->assertSee('5 recipes from old cookbooks')
            ->assertSee('Alpha')->assertSee('Bravo')->assertDontSee('Charlie')
            ->assertSee('<link rel="canonical" href="'.route('archive-recipes.collection', 'ye-old-american').'">', false)
            ->assertSee('?page=2', false);

        $this->get('/historical-recipes/ye-old-american?page=2')
            ->assertOk()
            ->assertSee('Charlie')->assertSee('Delta')->assertDontSee('Alpha')->assertDontSee('>Echo<', false)
            ->assertSee('<title>Ye Old American Recipe Book — historical recipes, page 2', false)
            ->assertSee('<link rel="canonical" href="'.route('archive-recipes.collection', 'ye-old-american').'?page=2">', false);

        $this->get('/historical-recipes/ye-old-american?page=3')->assertOk()->assertSee('Echo');
        $this->get('/historical-recipes/ye-old-american?page=4')->assertNotFound();
    }

    public function test_listing_escapes_titles_and_book_names(): void
    {
        $this->insertRecipe('ye-old-american', 'evil', '<script>alert(1)</script> Pie', ArchiveRecipe::STATUS_PUBLISHED, [
            'source_title' => '<img src=x onerror=alert(2)>',
        ]);

        $this->get('/historical-recipes/ye-old-american')
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<img src=x', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; Pie', false);
    }

    public function test_main_menu_links_to_section_and_marks_it_active(): void
    {
        $this->insertRecipe('ye-old-american', 'apple-pie', 'Apple Pie');
        $link = 'href="'.route('archive-recipes.index').'"';

        $this->get('/')->assertOk()->assertSee($link, false);

        // D-1 menu: "Collections" is the section of the historical catalog; on a
        // recipe page "Recipes" (the catalog) is the current item.
        foreach (['/historical-recipes', '/historical-recipes/ye-old-american'] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertSeeInOrder(['<nav class="mf-nav"', $link, 'aria-current="page"', 'Collections</a>', '</nav>'], false);
        }
        $this->get('/historical-recipes/ye-old-american/apple-pie')
            ->assertOk()
            ->assertSeeInOrder(['<nav class="mf-nav"', 'href="'.route('archive-recipes.browse').'"', 'aria-current="page"', 'Recipes</a>', $link, '</nav>'], false);
    }

    public function test_recipe_page_breadcrumb_links_to_section_and_collection(): void
    {
        $this->insertRecipe('ye-old-american', 'apple-pie', 'Apple Pie');

        $this->get('/historical-recipes/ye-old-american/apple-pie')
            ->assertOk()
            ->assertSeeInOrder([
                'aria-label="Breadcrumb"',
                'href="'.route('archive-recipes.index').'"', 'Historical recipes',
                'href="'.route('archive-recipes.collection', 'ye-old-american').'"', 'Early American',
                'Apple Pie',
            ], false);
    }

    public function test_viewing_listings_writes_nothing_and_publishes_nothing(): void
    {
        $this->insertRecipe('ye-old-american', 'apple-pie', 'Apple Pie');
        $this->insertRecipe('ye-old-american', 'draft-cake', 'Draft Cake', ArchiveRecipe::STATUS_DRAFT);
        $before = DB::table('archive_recipes')->orderBy('id')->get()->toJson();

        $this->get('/historical-recipes')->assertOk();
        $this->get('/historical-recipes/ye-old-american')->assertOk();
        $this->get('/historical-recipes/ye-old-american/draft-cake')->assertNotFound();

        $this->assertSame($before, DB::table('archive_recipes')->orderBy('id')->get()->toJson());
        $this->assertSame(1, DB::table('archive_recipes')->where('status', ArchiveRecipe::STATUS_DRAFT)->count());
    }

    public function test_listing_index_exists_once_and_is_not_a_duplicate(): void
    {
        $indexes = collect(Schema::getIndexes('archive_recipes'));
        $listing = $indexes->firstWhere('name', 'archive_recipes_listing_index');

        $this->assertNotNull($listing);
        $this->assertSame(['collection', 'status', 'title'], $listing['columns']);
        $this->assertCount(1, $indexes->filter(fn ($i) => $i['columns'] === ['collection', 'status', 'title']));
        // No other index starts with the same leading columns.
        $this->assertCount(1, $indexes->filter(fn ($i) => array_slice($i['columns'], 0, 2) === ['collection', 'status']));
    }
}
