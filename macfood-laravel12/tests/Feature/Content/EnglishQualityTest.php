<?php

namespace Tests\Feature\Content;

use App\Models\ArchiveRecipe;
use App\Models\Cuisine;
use App\Models\PublicationPermission;
use App\Models\RecipeEdition;
use App\Support\Gutenberg\GutenbergReading;
use App\Support\Text\PublicText;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * English quality of what visitors read: the form of the text is repaired,
 * the words, quantities and order never change, and the stored record (its
 * integrity hash) is never touched.
 */
class EnglishQualityTest extends TestCase
{
    use GrantsPublication;
    use MakesArchiveRecords;
    use ResetsDatabase;

    private const PIKE = "PIKE A LA NORMANDY\n\nClean and draw a large fish and tie in a circle. Put into a fish-kettle\nwith sliced onion, a bay-leaf, a pinch of thyme, a sprig of parsley,\nand salt and pepper to season. Add two cupfuls each of white wine\nand white stock and enough water to cover. Add a tablespoonful\nof butter, cover and simmer for forty minutes. Take up the fish,\nstrain the sauce and thicken with two tablespoonfuls each of butter\nand flour cooked together. Take from the fire, add the yolks of\nfour eggs beaten with the juice of a lemon, and two tablespoonfuls\nof butter. Strain over the fish and serve.";

    private const LEE_CAKE = "\"GEN. ROBERT LEE\" CAKE.\n\n     10 eggs.\n     1 pound sugar.\n     ½ pound flour.\n     Rind of 1 lemon, and juice of ½ lemon.\n\nMake exactly like sponge cake, and bake in jelly-cake tins. Then take\nthe whites of two eggs beat to a froth, and add one pound sugar.";

    public function test_public_text_repairs_form_only(): void
    {
        $this->assertSame('Aadi Baklawa', PublicText::clean("Aadi Baklaw\u{0430}"), 'a Cyrillic а inside a Latin word');
        $this->assertSame('Борщ', PublicText::clean('Борщ'), 'a word wholly in Cyrillic is left alone');
        $this->assertSame('café au lait', PublicText::clean('cafÃ© au lait'));
        $this->assertSame('don’t', PublicText::clean('donâ€™t'));
        $this->assertSame('xy', PublicText::clean("x\u{200B}y"));
        $this->assertSame('jam; put it in 2 lb. jars', PublicText::clean('jam ;  put it in 2 lb. jars'));
        $this->assertSame('1 lb. = 16 oz.', PublicText::clean(PublicText::withoutMarkup('1 lb. = 16 oz.')), 'an equals sign in the text stays');
        $this->assertSame('do not boil', PublicText::withoutMarkup('do _not_ boil'));
        $this->assertSame("Sheep's Haslet.--Peel", PublicText::withoutMarkup("=Sheep's Haslet.=--Peel"));
    }

    public function test_titles_lose_transcription_marks_and_capitals_but_keep_their_words(): void
    {
        $this->assertSame('Soups', PublicText::title('-Soups'));
        $this->assertSame('Tomato Jelly', PublicText::title('[2]Tomato Jelly'));
        $this->assertSame('To Make Arrowroot', PublicText::title('TO MAKE ARROWROOT'));
        $this->assertSame('Jam, Marmalade, &c', PublicText::title('-JAM, MARMALADE, &c'));
        $this->assertSame('Mrs. Spence’s Pudding. (Original.)', PublicText::title('MRS. SPENCE’S PUDDING. (Original.)'));
        $this->assertSame('O’Brien Potatoes', PublicText::title('O’BRIEN POTATOES'));
        $this->assertSame('A Charlotte à la Parisienne', PublicText::title('A CHARLOTTE À LA PARISIENNE'));
        $this->assertSame('Omelette au Thon', PublicText::title('Omelette au Thon'), 'mixed case is kept');
    }

    public function test_gutenberg_reading_keeps_wrapped_lines_in_the_method(): void
    {
        // As the import stored it: wrapped lines taken for ingredients, so the
        // method read "add the yolks of of butter".
        $stored = ['the yolks of', 'of butter'];
        [$ingredients, $steps] = GutenbergReading::read(self::PIKE, $stored);

        $this->assertSame([], $ingredients, 'running text: no list is pieced together');
        $this->assertContains('Take from the fire, add the yolks of four eggs beaten with the juice of a lemon, and two tablespoonfuls of butter.', $steps);
        $this->assertSame('Clean and draw a large fish and tie in a circle.', $steps[0], 'the heading is not a step');
        $flat = preg_replace('/\s+/', ' ', self::PIKE);
        foreach ($steps as $step) {
            $this->assertStringContainsString($step, $flat, 'every step is verbatim book text');
        }
    }

    public function test_gutenberg_reading_keeps_a_printed_list(): void
    {
        [$ingredients, $steps] = GutenbergReading::read(self::LEE_CAKE, ['1 pound sugar', '½ pound flour']);

        $this->assertSame(['10 eggs', '1 pound sugar', '½ pound flour', 'Rind of 1 lemon, and juice of ½ lemon'], $ingredients);
        $this->assertSame('Make exactly like sponge cake, and bake in jelly-cake tins.', $steps[0]);
    }

    public function test_gutenberg_reading_gives_up_rather_than_guess(): void
    {
        $this->assertNull(GutenbergReading::read('', []));
        $this->assertNull(GutenbergReading::read("A HEADING\nfollowed at once by text with no blank line", []));
    }

    public function test_recipe_page_reads_the_book_text_and_counts_correctly(): void
    {
        $id = $this->insertArchive([
            'origin_type' => ArchiveRecipe::ORIGIN_GUTENBERG, 'collection' => 'historic-cookbooks', 'source_slug' => 'pike-a-la-normandy',
            'title' => 'Pike a la Normandy', 'title_original' => 'PIKE A LA NORMANDY', 'body_markdown' => self::PIKE,
            'ingredients' => json_encode(['the yolks of', 'of butter']),
            'directions' => json_encode(['Take from the fire, add the yolks of of butter.']),
        ]);
        $this->makeVisible(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id);
        $before = DB::table('archive_recipes')->where('id', $id)->first(['ingredients', 'directions', 'body_markdown', 'record_sha256']);

        $html = $this->get('/historical-recipes/historic-cookbooks/pike-a-la-normandy')->assertOk()->getContent();

        $this->assertStringContainsString('add the yolks of four eggs beaten with the juice of a lemon', $html);
        $this->assertStringNotContainsString('yolks of of butter', $html);
        $this->assertStringContainsString('The original recipe does not list ingredients separately.', $html);
        $this->assertStringContainsString('with the full method in 7 steps.', $html);
        $this->assertStringContainsString('"@type":"Recipe"', $html, 'still a recipe in structured data');
        $this->assertStringNotContainsString('"recipeIngredient"', $html, 'no list pieced together from sentences');
        $this->assertEquals($before, DB::table('archive_recipes')->where('id', $id)->first(['ingredients', 'directions', 'body_markdown', 'record_sha256']), 'the stored record is unchanged');
    }

    public function test_meta_description_uses_singular_and_plural(): void
    {
        $id = $this->insertArchive(['ingredients' => json_encode(['suet']), 'directions' => json_encode(['Boil it.'])]);
        $recipe = ArchiveRecipe::findOrFail($id);

        $this->assertStringEndsWith('with 1 ingredient and 1 step.', $recipe->metaDescription());
    }

    public function test_head_text_is_escaped_once(): void
    {
        $id = $this->insertArchive(['source_slug' => 'miss-leslies-cake', 'title' => "Miss Leslie's Cake", 'title_original' => "Miss Leslie's Cake"]);
        $this->makeVisible(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id);

        $html = $this->get('/historical-recipes/victorian-britain/miss-leslies-cake')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<title>Miss Leslie&\#039;s Cake#', $html);
        $this->assertStringNotContainsString('&amp;#039;', $html);
    }

    public function test_cuisine_names_are_adjectives_and_slugs_stay(): void
    {
        Cuisine::create(['name' => 'France', 'slug' => 'france']);
        Cuisine::create(['name' => 'United States', 'slug' => 'united-states']);
        $migration = require database_path('migrations/2026_12_23_000300_normalise_cuisine_names.php');
        $migration->up();

        $this->assertSame('france', Cuisine::where('name', 'French')->value('slug'), 'the URL stays');
        $this->assertSame('united-states', Cuisine::where('name', 'American')->value('slug'));
        $this->assertSame('Indian', Cuisine::normalName('India'));
    }

    public function test_english_corrections_become_an_edition_and_keep_the_original(): void
    {
        $id = $this->insertArchive([
            'source_slug' => 'scotch-broth', 'ingredients' => json_encode(['pearl barley', 'water']),
            'directions' => json_encode(['Wash it, and threw it into boiling water.']),
        ]);
        $file = 'storage/framework/testing-corrections.php';
        file_put_contents(base_path($file), "<?php return [[{$id}, 'steps', 'and threw it into', 'and throw it into', 'OCR: “threw” for “throw”']];");
        try {
            $this->assertSame(0, Artisan::call('content:english-corrections', ['file' => $file]));
            $this->assertSame(0, RecipeEdition::count(), 'dry run writes nothing');

            $this->assertSame(0, Artisan::call('content:english-corrections', ['file' => $file, '--apply' => true, '--approve' => true]));
            $recipe = ArchiveRecipe::with('editions')->findOrFail($id);
            $this->assertSame(['Wash it, and throw it into boiling water.'], $recipe->shownLines()[1]);
            $this->assertSame(['Wash it, and threw it into boiling water.'], $recipe->readingLines()[1], 'the original stays');
            $this->assertSame('published', DB::table('archive_recipes')->where('id', $id)->value('status'), 'the record stays published');

            $this->assertSame(0, Artisan::call('content:english-corrections', ['file' => $file, '--apply' => true, '--approve' => true]));
            $this->assertSame(1, RecipeEdition::count(), 'a second run changes nothing');
        } finally {
            @unlink(base_path($file));
        }
    }
}
