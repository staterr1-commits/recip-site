<?php

namespace Tests\Feature;

use App\Models\ArchiveRecipe;
use App\Models\BibliographicSource;
use App\Models\PublicationPermission;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\ResetsDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The historical (open-recipe-archive) recipe page: only records the
 * publication gate allows have a page, the source is credited from its
 * bibliographic record (never from the legacy columns), and nothing is written.
 */
class ArchiveRecipePageTest extends TestCase
{
    use GrantsPublication;
    use ResetsDatabase;

    private const URL = '/historical-recipes/ye-old-american/a-baked-apple-pudding';

    private int $batchId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->batchId = DB::table('archive_import_batches')->insertGetId([
            'archive_sha256' => str_repeat('a', 64), 'source_repository' => 'test', 'source_commit' => 'test',
            'selection_version' => 'test', 'status' => 'completed', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Inserted with the query builder on purpose: the model itself can only
     * ever save drafts, and publishing is not part of this feature.
     */
    private function insertRecipe(array $overrides = [], ?BibliographicSource $source = null): int
    {
        $slug = $overrides['source_slug'] ?? 'a-baked-apple-pudding';

        $id = DB::table('archive_recipes')->insertGetId(array_merge([
            'batch_id' => $this->batchId,
            'collection' => 'ye-old-american',
            'source_slug' => $slug,
            'md_path' => "collections/ye-old-american/recipes/{$slug}.md",
            'jsonl_line' => 1,
            'record_sha256' => hash('sha256', $slug),
            'quality_flags' => '[]',
            'needs_review' => false,
            'title' => 'A Baked Apple Pudding',
            'title_original' => 'A Baked Apple Pudding',
            'body_markdown' => "## Ingredients\n\n- nine large pippin apples\n",
            'ingredients' => json_encode(['nine large pippin apples', 'a quart of milk', 'seven eggs']),
            'directions' => json_encode(['Pare and core them whole', 'Put them into an oven, and let them bake about half an hour', 'Send it to table warm']),
            'source_author' => 'Eliza Leslie',
            'source_title' => "Miss Leslie's Complete Cookery",
            'source_year' => '1851',
            'source_url' => 'https://www.gutenberg.org/ebooks/60025',
            'license_claimed' => 'public-domain',
            'rights_group' => 1,
            'rights_basis_us' => 'US: published before 1931',
            'rights_basis_eu' => 'EU: E1',
            'text_layer' => 'English original; restructured by open-recipe-archive',
            'editor_credit' => 'open-recipe-archive (Unlicense)',
            'status' => ArchiveRecipe::STATUS_PUBLISHED,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));

        if (($overrides['status'] ?? ArchiveRecipe::STATUS_PUBLISHED) === ArchiveRecipe::STATUS_PUBLISHED) {
            $this->makeVisible(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id, $source ?? $this->leslieSource());
        }

        return $id;
    }

    /**
     * The edition checked in V3: year 1853 and author verified by a person.
     * The legacy source_year of the rows (1851) must never appear.
     */
    private function leslieSource(): BibliographicSource
    {
        return $this->leslie ??= $this->makeSource([
            'title' => "Miss Leslie's Complete Cookery",
            'year' => 1853,
            'authors' => [['Eliza Leslie', 'catalogue']],
            'link' => 'https://www.gutenberg.org/ebooks/60025',
            'layer' => 'arranged into an ingredient list and numbered steps by open-recipe-archive',
        ]);
    }

    private ?BibliographicSource $leslie = null;

    public function test_published_record_shows_full_recipe_page(): void
    {
        $this->insertRecipe();

        $this->get(self::URL)
            ->assertOk()
            ->assertSee('<h1', false)
            ->assertSee('A Baked Apple Pudding')
            ->assertSee('Historical recipe · 1853')
            ->assertDontSee('1851')
            ->assertSee('Early American')
            ->assertSee('3 ingredients')
            ->assertSee('3 steps')
            ->assertSeeInOrder(['Ingredients', 'nine large pippin apples', 'a quart of milk', 'seven eggs'])
            ->assertSeeInOrder(['Method', 'Pare and core them whole', 'Put them into an oven, and let them bake about half an hour', 'Send it to table warm'])
            ->assertSee('<meta name="robots" content="index,follow">', false)
            ->assertSee('<link rel="canonical" href="'.url(self::URL).'">', false);
    }

    public function test_source_block_credits_book_author_year_and_link(): void
    {
        $this->insertRecipe();

        $this->get(self::URL)
            ->assertOk()
            ->assertSeeInOrder(['Source', 'Book', "Miss Leslie's Complete Cookery", 'Author', 'Eliza Leslie', 'Edition year', '1853', 'Source copy'])
            ->assertSee('href="https://www.gutenberg.org/ebooks/60025"', false)
            ->assertSee('Read the source copy on Project Gutenberg')
            ->assertDontSee('public domain')
            ->assertDontSee('1851')
            ->assertSee('open-recipe-archive')
            ->assertSeeInOrder(['Rights review', 'Original text', 'US', 'cleared'])
            ->assertSee('A note on historical recipes');
    }

    public function test_internet_archive_link_and_anonymous_book(): void
    {
        $source = $this->makeSource(['title' => 'The Indian Cookery Book', 'link' => 'https://archive.org/details/indiancookeryboo00unse']);
        $source->forceFill(['digital_copy_provider' => 'Internet Archive'])->save();
        $this->insertRecipe([
            'collection' => 'indian-kitchen', 'source_slug' => 'kedgeree', 'title' => 'Kedgeree', 'title_original' => 'Kedgeree',
            'source_author' => 'Legacy Author', 'source_title' => 'The Indian Cookery Book', 'source_year' => '1880',
            'source_url' => 'https://archive.org/details/indiancookeryboo00unse',
        ], $source);

        $this->get('/historical-recipes/indian-kitchen/kedgeree')
            ->assertOk()
            ->assertSee('Anglo-Indian')
            ->assertSee('The Indian Cookery Book')
            ->assertSee('Read the source copy on Internet Archive')
            ->assertSee('The year of this edition has not been confirmed.')
            ->assertDontSee('Legacy Author')
            ->assertDontSee('1880')
            ->assertDontSee(' by ,', false);
    }

    public function test_structured_data_names_the_book(): void
    {
        $this->insertRecipe();

        $html = $this->get(self::URL)->assertOk()->getContent();
        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
        $data = json_decode($m[1] ?? 'null', true);

        $this->assertSame('Recipe', $data['@type']);
        $this->assertSame('A Baked Apple Pudding', $data['name']);
        $this->assertSame(['nine large pippin apples', 'a quart of milk', 'seven eggs'], $data['recipeIngredient']);
        $this->assertCount(3, $data['recipeInstructions']);
        $this->assertSame('Book', $data['isBasedOn']['@type']);
        $this->assertSame("Miss Leslie's Complete Cookery", $data['isBasedOn']['name']);
        $this->assertSame('1853', $data['isBasedOn']['datePublished']);
        $this->assertSame('Eliza Leslie', $data['author']['name']);
        $this->assertArrayNotHasKey('license', $data);
        $this->assertStringNotContainsString('1851', json_encode($data));
    }

    public function test_draft_record_has_no_page(): void
    {
        $this->insertRecipe(['status' => ArchiveRecipe::STATUS_DRAFT]);

        $this->get(self::URL)->assertNotFound()->assertDontSee('A Baked Apple Pudding');
    }

    public function test_unknown_or_mismatched_address_returns_404(): void
    {
        $this->insertRecipe();

        $this->get('/historical-recipes/ye-old-american/does-not-exist')->assertNotFound();
        $this->get('/historical-recipes/victorian-britain/a-baked-apple-pudding')->assertNotFound();
        $this->get('/historical-recipes/ye-old-american/A-Baked-Apple-Pudding')->assertNotFound();
        // The bare collection address is now the collection page (see ArchiveListingTest).
        $this->get('/historical-recipes/ye-old-american')->assertOk()->assertSee('Ye Old American Recipe Book — historical recipes');
    }

    public function test_title_is_shown_exactly_as_in_the_book(): void
    {
        $this->insertRecipe(['title' => 'Corrected Title', 'title_original' => 'Sallad of Cowcumbers']);

        $this->get(self::URL)->assertOk()->assertSee('Sallad of Cowcumbers')->assertDontSee('Corrected Title');
    }

    public function test_text_is_escaped(): void
    {
        $this->insertRecipe([
            'title_original' => 'Pie <script>alert(1)</script>',
            'directions' => json_encode(['Bake <b>well</b>']),
        ]);

        $this->get(self::URL)->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<b>well</b>', false)
            ->assertSee('Bake &lt;b&gt;well&lt;/b&gt;', false);
    }

    public function test_unsafe_source_url_is_not_linked(): void
    {
        $source = $this->makeSource(['link' => 'javascript:alert(1)']);
        $this->insertRecipe(['source_url' => 'javascript:alert(1)'], $source);

        $this->get(self::URL)->assertOk()
            ->assertDontSee('javascript:alert(1)', false)
            ->assertDontSee('Read the source copy');
    }

    public function test_viewing_the_page_writes_nothing(): void
    {
        $id = $this->insertRecipe();
        $draftId = $this->insertRecipe(['source_slug' => 'a-draft', 'status' => ArchiveRecipe::STATUS_DRAFT]);
        $before = DB::table('archive_recipes')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->get(self::URL)->assertOk();
        $this->get('/historical-recipes/ye-old-american/a-draft')->assertNotFound();

        $this->assertSame($before, DB::table('archive_recipes')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertSame(ArchiveRecipe::STATUS_PUBLISHED, ArchiveRecipe::find($id)->status);
        $this->assertSame(ArchiveRecipe::STATUS_DRAFT, ArchiveRecipe::find($draftId)->status);
    }

    public function test_model_still_cannot_publish(): void
    {
        $id = $this->insertRecipe(['status' => ArchiveRecipe::STATUS_DRAFT]);
        $recipe = ArchiveRecipe::find($id);
        $recipe->status = ArchiveRecipe::STATUS_PUBLISHED;
        $recipe->save();

        $this->assertSame(ArchiveRecipe::STATUS_DRAFT, $recipe->fresh()->status);
        $this->get(self::URL)->assertNotFound();
    }
}
