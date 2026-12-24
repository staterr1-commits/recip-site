<?php

namespace Tests\Feature;

use App\Models\ArchiveRecipe;
use App\Models\Category;
use App\Models\Cuisine;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use App\Support\Search\RecipeSearch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * The one search over regular and historical recipes. Runs on SQLite (LIKE
 * fallback) and on MariaDB (full-text); the few checks that only make sense
 * with the full-text index are skipped on SQLite.
 */
class UnifiedSearchTest extends TestCase
{
    use GrantsPublication;
    use ResetsDatabase;

    private const DRAFTS = ['Secret Apple Tart', 'Hidden Apple Pudding', 'Draft Shepherds Pie'];

    private int $batchId;

    private array $categories = [];

    private array $cuisines = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Dessert', 'Soup', 'Pork'] as $name) {
            $this->categories[$name] = Category::create(['name' => $name, 'slug' => strtolower($name)]);
        }
        foreach (['British' => 'british', 'United States' => 'united-states', 'Turkish' => 'turkish', 'Polish' => 'polish', 'Indian' => 'india'] as $name => $slug) {
            $this->cuisines[$slug] = Cuisine::create(['name' => $name, 'slug' => $slug]);
        }

        $this->recipe('Apple Pie', 'Dessert', 'british', "6 Apples\n200g Flour\n1 tsp Cinnamon");
        $this->recipe('Tomato Soup', 'Soup', 'united-states', "4 Tomatoes\n1 Onion");
        $this->recipe("Shepherd's Pie", 'Pork', 'british', "500g Lamb\n4 Potatoes");
        $this->recipe('Berry Crumble', 'Dessert', 'polish', "300g Berries\n100g Oats");
        $this->recipe('Nutmeg Custard', 'Dessert', 'british', "500ml Milk\n1 tsp Nutmeg");
        $this->recipe('Nut Roast', 'Pork', 'polish', "200g Mixed Nuts\n1 Onion");
        $this->recipe('Pork Chops', 'Pork', 'united-states', "4 Pork Chops\n2 Apples");
        $this->recipe('Secret Apple Tart', 'Dessert', 'british', "6 Apples\n1 tsp Cinnamon", Recipe::STATUS_DRAFT);
        $this->recipe('Draft Shepherds Pie', 'Pork', 'british', "Lamb\nPotatoes", Recipe::STATUS_DRAFT);
        $this->recipe('Apfelkuchen', 'Dessert', 'polish', "500 g Äpfel\n200 g Mehl", Recipe::STATUS_PUBLISHED, 'de');

        $this->batchId = DB::table('archive_import_batches')->insertGetId([
            'archive_sha256' => str_repeat('d', 64), 'source_repository' => 'test', 'source_commit' => 'test',
            'selection_version' => 'test', 'status' => 'completed', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->archive('ye-old-american', 'an-apple-pie', 'An Apple Pie', '1796', "- 3 apples\n- cinnamon");
        $this->archive('ottoman-turkish', 'apple-sherbet', 'Apple Sherbet', '1864', "- 2 apples\n- sugar");
        $this->archive('jewish-kitchen', 'apple-fritters', 'Apple Fritters', '1846', "- 4 apples\n- flour");
        $this->archive('indian-kitchen', 'mango-chutney', 'Mango Chutney', '1885', "- 6 mangoes\n- vinegar");
        $this->archive('louisiana-creole', 'okra-gumbo', 'Okra Gumbo', '1885', "- 1 lb okra\n- shrimp");
        $this->archive('victorian-britain', 'mutton-pie', 'Mutton Pie', '1861', "- 1 lb mutton\n- pastry");
        $this->archive('victorian-britain', 'hidden-apple-pudding', 'Hidden Apple Pudding', '1861', '- apples', ArchiveRecipe::STATUS_DRAFT);
    }

    private function recipe(string $title, string $category, string $cuisine, string $ingredients, string $status = Recipe::STATUS_PUBLISHED, string $locale = 'en'): void
    {
        $recipe = Recipe::create([
            'title' => $title, 'slug' => Str::slug($title.'-'.$locale),
            'category_id' => $this->categories[$category]->id, 'cuisine_id' => $this->cuisines[$cuisine]->id,
            'ingredients_raw' => $ingredients, 'instructions' => 'Mix and cook.', 'status' => $status, 'locale' => $locale,
        ]);
        if ($status === Recipe::STATUS_PUBLISHED) {
            $this->setPublishedStatus(PublicationPermission::TYPE_RECIPE, $recipe->id);
            $this->makeVisible(PublicationPermission::TYPE_RECIPE, $recipe->id);
        }
    }

    /** Query builder on purpose: the model itself can only save drafts. */
    private function archive(string $collection, string $slug, string $title, string $year, string $ingredients, string $status = ArchiveRecipe::STATUS_PUBLISHED): void
    {
        $id = DB::table('archive_recipes')->insertGetId([
            'batch_id' => $this->batchId, 'collection' => $collection, 'source_slug' => $slug,
            'md_path' => "collections/{$collection}/recipes/{$slug}.md", 'jsonl_line' => 1, 'record_sha256' => hash('sha256', $collection.$slug),
            'quality_flags' => '[]', 'needs_review' => false, 'title' => $title, 'title_original' => $title,
            'body_markdown' => "## Ingredients\n\n{$ingredients}\n\n## Directions\n\n1. Mix and bake.",
            'ingredients' => json_encode(explode("\n", $ingredients)), 'directions' => json_encode(['Mix and bake.']),
            'source_author' => 'An Author', 'source_title' => 'An Old Cookery Book', 'source_year' => $year,
            'source_url' => 'https://www.gutenberg.org/ebooks/1', 'license_claimed' => 'public-domain', 'rights_group' => 1,
            'rights_basis_us' => 'x', 'rights_basis_eu' => 'x', 'text_layer' => 'x', 'editor_credit' => 'x',
            'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($status === ArchiveRecipe::STATUS_PUBLISHED) {
            $this->makeVisible(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id);
        }
    }

    /** @return list<string> titles of the results, in order */
    private function titles(string $q, array $filters = [], string $locale = 'en'): array
    {
        $items = app(RecipeSearch::class)->search($q, $filters, $locale, 100, 1)->results->items();

        return array_map(fn ($m) => $m instanceof ArchiveRecipe ? 'H:'.$m->displayTitle() : $m->title, $items);
    }

    private function assertNoDraft(array|string $haystack): void
    {
        foreach (self::DRAFTS as $draft) {
            if (is_array($haystack)) {
                $this->assertNotContains($draft, $haystack);
                $this->assertNotContains('H:'.$draft, $haystack);
            } else {
                $this->assertStringNotContainsString($draft, $haystack);
            }
        }
    }

    public function test_search_page_finds_modern_and_historical_recipes_with_counts(): void
    {
        $response = $this->get('/search?q=apple')->assertOk()
            ->assertSee('<meta name="robots" content="noindex,follow">', false)
            ->assertSee('5 results', false)
            ->assertSee('Modern: 2 · Historical: 3')
            ->assertSee('Apple Pie')->assertSee('Pork Chops')
            ->assertSee('An Apple Pie')->assertSee('Apple Sherbet')->assertSee('Apple Fritters')
            // Stage 2: the legacy source_year is never shown (the year is unverified).
            ->assertSee('Historical')
            ->assertDontSee('1796')
            ->assertSee('href="'.route('archive-recipes.show', ['ye-old-american', 'an-apple-pie']).'"', false)
            ->assertDontSee('Apfelkuchen');
        $this->assertNoDraft($response->getContent());
    }

    public function test_title_matches_rank_before_ingredient_matches(): void
    {
        $titles = $this->titles('apples', ['type' => 'recipes']);
        $this->assertSame(['Apple Pie', 'Pork Chops'], $titles);
    }

    public function test_singular_and_plural_find_the_same_recipes(): void
    {
        $this->assertEqualsCanonicalizing($this->titles('apple'), $this->titles('apples'));
        $this->assertEqualsCanonicalizing($this->titles('potato'), $this->titles('potatoes'));
        $this->assertContains('Berry Crumble', $this->titles('berry'));
        $this->assertContains('Berry Crumble', $this->titles('berries'));
        $this->assertContains('Tomato Soup', $this->titles('tomato'));
    }

    public function test_ingredients_are_searched_in_both_tables(): void
    {
        $this->assertEqualsCanonicalizing(['Apple Pie', 'H:An Apple Pie'], $this->titles('cinnamon'));
        $this->assertEqualsCanonicalizing(["Shepherd's Pie"], $this->titles('lamb'));
        $this->assertEqualsCanonicalizing(['H:Mutton Pie'], $this->titles('mutton'));
    }

    public function test_apostrophes_in_any_form(): void
    {
        foreach (["shepherd's pie", 'shepherd’s pie', 'shepherds pie', 'Shepherd`s PIE'] as $q) {
            $this->assertSame(["Shepherd's Pie"], $this->titles($q), $q);
        }
        $this->get('/search?q='.urlencode("shepherd's pie"))->assertOk()->assertSee('Shepherd&#039;s Pie', false);
    }

    public function test_type_filter(): void
    {
        $this->assertEqualsCanonicalizing(['Apple Pie', 'Pork Chops'], $this->titles('apple', ['type' => 'recipes']));
        $this->assertEqualsCanonicalizing(['H:An Apple Pie', 'H:Apple Sherbet', 'H:Apple Fritters'], $this->titles('apple', ['type' => 'historical']));
        $this->get('/search?q=apple&type=historical')->assertOk()->assertSee('3 results', false)->assertDontSee('Pork Chops');
        $this->get('/search?q=apple&type=bogus')->assertOk()->assertSee('5 results', false);
    }

    public function test_category_filter_applies_to_modern_recipes_only(): void
    {
        $this->assertSame(['Apple Pie'], $this->titles('apple', ['category' => $this->categories['Dessert']]));
        $this->get('/search?q=apple&category=dessert')->assertOk()->assertSee('1 result', false)->assertDontSee('An Apple Pie');
    }

    public function test_cuisine_filter_includes_mapped_collections_but_never_jewish_kitchen(): void
    {
        $this->assertEqualsCanonicalizing(['Apple Pie', "Shepherd's Pie", 'H:Mutton Pie'], $this->titles('pie', ['cuisine' => $this->cuisines['british']]));
        $this->assertEqualsCanonicalizing(['Pork Chops', 'H:An Apple Pie'], $this->titles('apple', ['cuisine' => $this->cuisines['united-states']]));
        $this->assertSame(['H:Apple Sherbet'], $this->titles('apple', ['cuisine' => $this->cuisines['turkish']]));
        $this->assertSame([], $this->titles('apple', ['cuisine' => $this->cuisines['polish']]));

        foreach ($this->cuisines as $cuisine) {
            $this->assertNotContains('H:Apple Fritters', $this->titles('apple', ['cuisine' => $cuisine]), $cuisine->slug);
        }
        $this->get('/search?q=apple&cuisine=turkish')->assertOk()->assertSee('Apple Sherbet')->assertDontSee('Apple Fritters');
    }

    public function test_collections_of_unconfirmed_origin_have_no_cuisine(): void
    {
        foreach (['indian-kitchen', 'louisiana-creole', 'jewish-kitchen'] as $collection) {
            $this->assertArrayNotHasKey($collection, config('macfood.archive_collection_cuisines'));
        }
        $this->assertSame(['H:Mango Chutney'], $this->titles('mango'));
        $this->assertSame(['H:Okra Gumbo'], $this->titles('gumbo'));
        $this->assertSame(['H:Mango Chutney'], $this->titles('mango', ['collection' => 'indian-kitchen']));
        foreach ($this->cuisines as $cuisine) {
            $this->assertSame([], $this->titles('mango', ['cuisine' => $cuisine]), $cuisine->slug);
            $this->assertSame([], $this->titles('gumbo', ['cuisine' => $cuisine]), $cuisine->slug);
        }
        $this->get('/search?q=gumbo&cuisine=united-states')->assertOk()->assertSee('0 results', false)->assertDontSee('Okra Gumbo');
        $this->get('/search?q=mango&cuisine=india')->assertOk()->assertSee('0 results', false)->assertDontSee('Mango Chutney');
    }

    public function test_collection_filter_shows_that_collection_only(): void
    {
        $this->assertSame(['H:Apple Fritters'], $this->titles('apple', ['collection' => 'jewish-kitchen']));
        $this->assertSame([], $this->titles('apple', ['collection' => 'jewish-kitchen', 'cuisine' => $this->cuisines['british']]));
        $this->get('/search?q=apple&collection=jewish-kitchen')->assertOk()->assertSee('1 result', false)->assertSee('Apple Fritters');
        $this->get('/search?q=apple&collection=no-such')->assertOk()->assertSee('5 results', false);
    }

    public function test_drafts_never_appear_with_any_query_or_filter(): void
    {
        $queries = ['apple', 'apples', 'secret', 'hidden', 'draft', 'tart', 'pudding', 'shepherds', 'lamb', 'cinnamon', 'tart*', 'secre', 'hidde'];
        $filters = [[], ['type' => 'recipes'], ['type' => 'historical'], ['category' => $this->categories['Dessert']],
            ['cuisine' => $this->cuisines['british']], ['collection' => 'victorian-britain']];
        foreach ($queries as $q) {
            foreach ($filters as $f) {
                $this->assertNoDraft($this->titles($q, $f));
            }
            $this->assertNoDraft($this->get('/search?q='.urlencode($q))->assertOk()->getContent());
            $this->assertNoDraft($this->get('/?q='.urlencode($q))->assertOk()->getContent());
        }
        $this->get('/search?q=secret')->assertOk()->assertSee('0 results', false);
    }

    public function test_languages_are_never_mixed(): void
    {
        $this->assertSame(['Apfelkuchen'], $this->titles('Mehl', [], 'de'));
        $this->assertSame([], $this->titles('apple', [], 'de'), 'English and historical recipes stay out of German search');
        $this->assertSame([], $this->titles('apfelkuchen', [], 'en'));
        $this->assertSame([], $this->titles('pie', ['type' => 'historical'], 'de'));

        if (RecipeSearch::usesFullText()) {
            // The MariaDB collation compares umlauts and case like a reader would.
            $this->assertSame(['Apfelkuchen'], $this->titles('Äpfel', [], 'de'));
            $this->assertSame(['Apfelkuchen'], $this->titles('apfel', [], 'de'));
        }
    }

    public function test_special_characters_are_harmless(): void
    {
        $inputs = ['%', '_', '\\', '"', "'", '*', '+-apple*', '@apple', '(apple', 'apple)', '~apple', '<apple>', "' OR 1=1 --",
            '"; DROP TABLE recipes; --', '<script>alert(1)</script>', '🍰 apple', "apple\u{0}", str_repeat('apple ', 50)];
        foreach ($inputs as $q) {
            $response = $this->get('/search?q='.urlencode($q))->assertOk();
            $response->assertDontSee('<script>alert(1)</script>', false);
            $this->assertNoDraft($response->getContent());
        }
        $this->assertSame(['Apple Pie', 'Pork Chops', 'H:An Apple Pie', 'H:Apple Fritters', 'H:Apple Sherbet'], $this->sortedByType($this->titles('+-apple*')));
        $this->get('/search?q[]=apple&type[]=x&category[]=y')->assertOk();
        $this->assertSame(8, Recipe::published()->count(), 'nothing was written');
        $this->assertSame(2, Recipe::where('status', Recipe::STATUS_DRAFT)->count());
    }

    public function test_numbers_are_ignored(): void
    {
        $this->assertEqualsCanonicalizing($this->titles('apple'), $this->titles('100% apple 2'));
        $this->get('/search?q=500')->assertOk()->assertSee('0 results', false)->assertSee('at least 3 letters');
    }

    public function test_only_short_or_common_words_show_a_hint_instead_of_searching(): void
    {
        foreach (['ox', 'the', 'a an of', 'and', 'it 42'] as $q) {
            $this->get('/search?q='.urlencode($q))->assertOk()->assertSee('0 results', false)->assertSee('at least 3 letters');
        }
        $this->assertSame(["Shepherd's Pie"], $this->titles('the shepherds pie of ox'));
    }

    public function test_prefix_is_a_fallback_only(): void
    {
        $this->assertSame(['Tomato Soup'], $this->titles('tomat'));
        $result = app(RecipeSearch::class)->search('tomat', [], 'en', 24, 1);
        $this->assertSame(1, $result->results->total());
        if (RecipeSearch::usesFullText()) {
            $this->assertTrue($result->usedPrefix);
            $this->get('/search?q=tomat')->assertSee('No exact matches');
            $this->assertFalse(app(RecipeSearch::class)->search('tomato', [], 'en', 24, 1)->usedPrefix);
        }
    }

    public function test_short_words_do_not_match_longer_words_with_full_text(): void
    {
        if (! RecipeSearch::usesFullText()) {
            $this->markTestSkipped('Exact word forms need the MariaDB full-text index; the SQLite LIKE fallback matches parts of words.');
        }
        $this->assertSame(['Nut Roast'], $this->titles('nut'));
        $this->assertSame(['Nut Roast'], $this->titles('nuts'));
        $this->assertSame(['Nutmeg Custard'], $this->titles('nutmeg'));
    }

    public function test_pagination_has_no_result_cap(): void
    {
        $rows = [];
        for ($i = 1; $i <= 1030; $i++) {
            $rows[] = ['title' => "Bulk Quince Jelly {$i}", 'slug' => "bulk-quince-jelly-{$i}", 'category_id' => $this->categories['Dessert']->id,
                'ingredients_raw' => 'Quinces', 'status' => Recipe::STATUS_PUBLISHED, 'locale' => 'en', 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('recipes')->insert($chunk);
        }
        foreach (DB::table('recipes')->where('slug', 'like', 'bulk-quince-jelly-%')->pluck('id') as $id) {
            $this->makeVisible(PublicationPermission::TYPE_RECIPE, (int) $id);
        }
        $this->recipe('Draft Quince Jelly', 'Dessert', 'british', 'Quinces', Recipe::STATUS_DRAFT);

        $this->get('/search?q=quince')->assertOk()->assertSee('1,030 results', false)->assertSee('page=43', false);
        $last = $this->get('/search?q=quince&page=43')->assertOk();
        $this->assertSame(1030 - 42 * 24, substr_count($last->getContent(), '<article'));
        $this->get('/search?q=quince&page=44')->assertOk()->assertSee('This page is past the last page of results.');
        $this->assertSame(1030, app(RecipeSearch::class)->search('quince', [], 'en', 24, 43)->results->total());
    }

    public function test_home_page_search_uses_the_engine_for_modern_recipes_only(): void
    {
        $this->get('/?q=apples')->assertOk()->assertSee('2 recipes')->assertSee('Apple Pie')->assertSee('Pork Chops')
            ->assertDontSee('An Apple Pie')->assertDontSee('Apple Sherbet');
        $this->get('/?q=apple&category=dessert')->assertOk()->assertSee('1 recipe')->assertSee('Apple Pie')->assertDontSee('Pork Chops');
        $this->get('/?q=apple&cuisine=united-states')->assertOk()->assertSee('Pork Chops')->assertDontSee('>Apple Pie<', false);
    }

    public function test_home_page_explains_which_words_are_ignored_when_searching(): void
    {
        $hint = 'Words shorter than 3 letters, numbers and common words such as “the”, “and” or “with” are ignored.';
        $this->get('/?q=apples')->assertOk()->assertSee($hint);
        $this->get('/?q=ox')->assertOk()->assertSee($hint)->assertSee('0 recipes');
        $this->get('/')->assertOk()->assertDontSee($hint);
        $this->get('/?category=dessert')->assertOk()->assertDontSee($hint);
    }

    public function test_full_text_is_used_exactly_when_the_indexes_exist(): void
    {
        $driver = DB::connection()->getDriverName();
        $this->assertSame(in_array($driver, ['mysql', 'mariadb'], true), RecipeSearch::usesFullText(), $driver);
    }

    /** @param list<string> $titles */
    private function sortedByType(array $titles): array
    {
        usort($titles, fn ($a, $b) => [str_starts_with($a, 'H:'), $a] <=> [str_starts_with($b, 'H:'), $b]);

        return $titles;
    }
}
