<?php

namespace Tests\Unit;

use App\Support\Search\SearchTerms;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SearchTermsTest extends TestCase
{
    public static function pairs(): array
    {
        return [
            ['egg', 'eggs'], ['apple', 'apples'], ['onion', 'onions'], ['pea', 'peas'], ['nut', 'nuts'],
            ['potato', 'potatoes'], ['tomato', 'tomatoes'], ['mango', 'mangoes'],
            ['berry', 'berries'], ['cherry', 'cherries'], ['strawberry', 'strawberries'], ['anchovy', 'anchovies'],
            ['pastry', 'pastries'], ['cookie', 'cookies'], ['pie', 'pies'], ['curry', 'curries'], ['jelly', 'jellies'],
            ['peach', 'peaches'], ['radish', 'radishes'], ['dish', 'dishes'], ['sandwich', 'sandwiches'], ['box', 'boxes'],
            ['glass', 'glasses'], ['cheese', 'cheeses'], ['sauce', 'sauces'], ['chilli', 'chillies'],
            ['leaf', 'leaves'], ['loaf', 'loaves'], ['half', 'halves'], ['knife', 'knives'], ['calf', 'calves'], ['goose', 'geese'],
        ];
    }

    #[DataProvider('pairs')]
    public function test_singular_and_plural_find_each_other(string $singular, string $plural): void
    {
        foreach ([$singular, $plural] as $typed) {
            $forms = SearchTerms::englishForms($typed);
            $this->assertContains($singular, $forms, "$typed -> ".implode(' ', $forms));
            $this->assertContains($plural, $forms, "$typed -> ".implode(' ', $forms));
        }
    }

    public function test_words_ending_in_s_that_are_not_plurals_are_kept(): void
    {
        foreach (['asparagus', 'couscous', 'hummus', 'swiss', 'citrus'] as $word) {
            $this->assertSame($word, SearchTerms::englishForms($word)[0]);
            $this->assertNotContains(substr($word, 0, -1), SearchTerms::englishForms($word));
        }
        $this->assertContains('molasses', SearchTerms::englishForms('molasses'));
    }

    public function test_short_words_get_no_prefix_so_nut_never_means_nutmeg(): void
    {
        $terms = SearchTerms::parse('nut pie');
        $this->assertSame('+(nut nuts) +(pie pies)', $terms->booleanQuery());
        $this->assertFalse($terms->hasPrefixFallback());
        $this->assertSame('+(nut nuts) +(pie pies)', $terms->booleanQuery(prefix: true));

        $this->assertSame('+tomat*', SearchTerms::parse('tomat')->booleanQuery(prefix: true));
    }

    public function test_operators_quotes_and_symbols_never_reach_the_query(): void
    {
        $inputs = ['+-chicken*', '"chicken"', '@chicken', '(chicken)', '~chicken<>', 'chicken%_', 'chick\\en', "' OR 1=1 --",
            '<script>alert(1)</script>', '🍰 cake', "chicken\0", 'chicken;DROP TABLE recipes'];
        foreach ($inputs as $input) {
            $query = SearchTerms::parse($input)->booleanQuery().SearchTerms::parse($input)->booleanQuery(true);
            $this->assertMatchesRegularExpression('/^[\p{L}\p{M}\p{N} +()*]*$/u', $query, $input);
            foreach (SearchTerms::parse($input)->words as $w) {
                $this->assertMatchesRegularExpression('/^[\p{L}\p{M}\p{N}]+$/u', $w['word'], $input);
            }
        }
        $this->assertTrue(SearchTerms::parse('%_*+-@()"')->isEmpty());
    }

    public function test_apostrophes_and_hyphens_split_words(): void
    {
        $this->assertSame(['shepherd', 'pie'], array_column(SearchTerms::parse("Shepherd's pie")->words, 'word'));
        $this->assertSame(['shepherd', 'pie'], array_column(SearchTerms::parse('Shepherd’s pie')->words, 'word'));
        $this->assertSame(['oignon'], array_column(SearchTerms::parse("l'oignon", 'fr')->words, 'word'));
        $this->assertSame(['stir', 'fry'], array_column(SearchTerms::parse('stir-fry')->words, 'word'));
    }

    public function test_numbers_stopwords_and_short_words_are_ignored(): void
    {
        $terms = SearchTerms::parse('The 100 best ox and egg pie in 5 min');
        $this->assertSame(['best', 'egg', 'pie', 'min'], array_column($terms->words, 'word'));
        $this->assertSame(['the', '100', 'ox', 'and', 'in', '5'], $terms->ignored);
        $this->assertSame(['kartoffeln', 'speck'], array_column(SearchTerms::parse('Kartoffeln mit Speck und', 'de')->words, 'word'));
        $this->assertSame(['soupe', 'oignon'], array_column(SearchTerms::parse("Soupe à l'oignon avec", 'fr')->words, 'word'));
        // "and" is an English filler only; other languages keep it.
        $this->assertSame(['and'], array_column(SearchTerms::parse('and', 'de')->words, 'word'));
        $this->assertTrue(SearchTerms::parse('the ox 42')->isEmpty());
    }

    public function test_case_and_accents_are_kept_for_the_index_to_compare(): void
    {
        $this->assertSame(['käse'], array_column(SearchTerms::parse('KÄSE', 'de')->words, 'word'));
        $this->assertSame('+(crème) +(brûlée)', SearchTerms::parse('Crème Brûlée', 'fr')->booleanQuery());
    }

    public function test_other_languages_are_not_stemmed_as_english(): void
    {
        $this->assertSame([['word' => 'kartoffeln', 'forms' => ['kartoffeln']]], SearchTerms::parse('Kartoffeln', 'de')->words);
        $this->assertSame([['word' => 'pommes', 'forms' => ['pommes']]], SearchTerms::parse('pommes', 'fr')->words);
    }

    public function test_input_is_limited(): void
    {
        $many = SearchTerms::parse('alpha bravo charlie delta echo foxtrot golf hotel india juliet');
        $this->assertCount(SearchTerms::MAX_WORDS, $many->words);
        $long = SearchTerms::parse(str_repeat('abc', 200).' tail');
        $this->assertCount(1, $long->words);
        $this->assertLessThanOrEqual(SearchTerms::MAX_INPUT_LENGTH, mb_strlen($long->words[0]['word']));
    }
}
