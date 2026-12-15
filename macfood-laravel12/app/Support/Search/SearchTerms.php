<?php

namespace App\Support\Search;

/**
 * Turns what a visitor typed into safe search words.
 *
 * - Only letters and digits survive; every operator, quote, wildcard,
 *   backslash or emoji becomes a separator, so nothing typed can change the
 *   meaning of the query.
 * - Apostrophes and hyphens split words ("shepherd's" -> "shepherd",
 *   "l'oignon" -> "oignon", "stir-fry" -> "stir", "fry"), as the MariaDB
 *   full-text index does.
 * - Words shorter than three letters, numbers, the full-text stopwords and
 *   a few common words of the page language ("and", "mit", "avec") are
 *   ignored: they are not in the index or mean nothing in a recipe search.
 * - English words are searched by their exact singular and plural forms
 *   ("berries" -> berry, berries), which avoids the false matches of a
 *   prefix ("nut" must not find "nutmeg"). A prefix is only a fallback for
 *   words of four letters or more when nothing matches exactly ("tomat").
 */
final class SearchTerms
{
    public const MAX_INPUT_LENGTH = 100;

    public const MAX_WORDS = 8;

    /** Same as innodb_ft_min_token_size. */
    public const MIN_WORD_LENGTH = 3;

    /** Shortest word that gets a prefix fallback. */
    public const MIN_PREFIX_LENGTH = 4;

    /** InnoDB default full-text stopwords: never in the index. */
    public const STOPWORDS = [
        'a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i',
        'in', 'is', 'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when',
        'where', 'who', 'will', 'with', 'und', 'www',
    ];

    /**
     * Common words per language that carry no meaning in a recipe search and
     * would otherwise be required ("egg and pie" must not need "and").
     */
    public const LANGUAGE_STOPWORDS = [
        'en' => ['and', 'but', 'not', 'into', 'onto', 'your', 'you', 'our', 'its', 'all', 'any', 'some', 'very', 'recipe', 'recipes'],
        'de' => ['und', 'mit', 'der', 'die', 'das', 'den', 'dem', 'des', 'ein', 'eine', 'einen', 'oder', 'rezept', 'rezepte'],
        'fr' => ['les', 'des', 'une', 'aux', 'avec', 'pour', 'sur', 'dans', 'recette', 'recettes'],
    ];

    /** English plurals that do not follow a rule (singular => plural). */
    private const IRREGULAR = [
        'leaf' => 'leaves', 'loaf' => 'loaves', 'half' => 'halves', 'knife' => 'knives',
        'calf' => 'calves', 'shelf' => 'shelves', 'goose' => 'geese', 'mouse' => 'mice',
    ];

    /**
     * @param  list<array{word: string, forms: list<string>}>  $words
     * @param  list<string>  $ignored
     */
    private function __construct(
        public readonly string $locale,
        public readonly array $words,
        public readonly array $ignored,
    ) {}

    public static function parse(?string $input, string $locale = 'en'): self
    {
        $text = mb_strtolower(mb_substr(trim((string) $input), 0, self::MAX_INPUT_LENGTH));
        $text = (string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $text);

        $words = [];
        $ignored = [];
        foreach (array_unique(preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY)) as $word) {
            if (mb_strlen($word) < self::MIN_WORD_LENGTH
                || in_array($word, self::STOPWORDS, true)
                || in_array($word, self::LANGUAGE_STOPWORDS[$locale] ?? [], true)
                || preg_match('/^\p{N}+$/u', $word)) {
                $ignored[] = $word;

                continue;
            }
            if (count($words) < self::MAX_WORDS) {
                $words[] = ['word' => $word, 'forms' => $locale === 'en' ? self::englishForms($word) : [$word]];
            }
        }

        return new self($locale, $words, $ignored);
    }

    public function isEmpty(): bool
    {
        return $this->words === [];
    }

    /**
     * Whether a prefix search could find something the exact forms did not.
     */
    public function hasPrefixFallback(): bool
    {
        foreach ($this->words as $w) {
            if (mb_strlen($w['word']) >= self::MIN_PREFIX_LENGTH) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every word is required; each word matches any of its forms.
     * Example: "+(berry berries) +(pie pies)", or "+tomat*" with $prefix.
     */
    public function booleanQuery(bool $prefix = false): string
    {
        return implode(' ', array_map(function (array $w) use ($prefix) {
            if ($prefix && mb_strlen($w['word']) >= self::MIN_PREFIX_LENGTH) {
                return '+'.$w['word'].'*';
            }

            return '+('.implode(' ', $w['forms']).')';
        }, $this->words));
    }

    /**
     * The strings each word may match, per word (for LIKE and title ranking).
     *
     * @return list<list<string>>
     */
    public function alternatives(bool $prefix = false): array
    {
        return array_map(
            fn (array $w) => $prefix && mb_strlen($w['word']) >= self::MIN_PREFIX_LENGTH ? [$w['word']] : $w['forms'],
            $this->words
        );
    }

    /**
     * Singular and plural forms of an English word, whichever was typed.
     *
     * @return list<string>
     */
    public static function englishForms(string $word): array
    {
        $plurals = array_flip(self::IRREGULAR);
        if (isset(self::IRREGULAR[$word])) {
            return [$word, self::IRREGULAR[$word]];
        }
        if (isset($plurals[$word])) {
            return [$plurals[$word], $word];
        }

        $singulars = [$word];
        $looksPlural = mb_strlen($word) >= 4 && str_ends_with($word, 's') && ! preg_match('/(ss|us|is)$/u', $word);
        if ($looksPlural) {
            if (str_ends_with($word, 'ies')) {
                $singulars[] = mb_substr($word, 0, -3).'y';   // berries -> berry
            }
            if (str_ends_with($word, 'es')) {
                $singulars[] = mb_substr($word, 0, -2);       // potatoes -> potato, chillies -> chilli
            }
            if (str_ends_with($word, 's')) {
                $singulars[] = mb_substr($word, 0, -1);       // apples -> apple, pies -> pie
            }
        }

        $forms = [];
        foreach ($singulars as $singular) {
            if (mb_strlen($singular) < self::MIN_WORD_LENGTH) {
                continue;
            }
            $forms[] = $singular;
            if ($looksPlural && $singular === $word) {
                continue;                                     // already a plural: no plural of the plural
            }
            if (preg_match('/(s|x|z|ch|sh)$/u', $singular)) {
                $forms[] = $singular.'es';                    // glass -> glasses, peach -> peaches
            } elseif (preg_match('/[^aeiou]y$/u', $singular)) {
                $forms[] = mb_substr($singular, 0, -1).'ies'; // berry -> berries
            } else {
                $forms[] = $singular.'s';                     // apple -> apples
                if (preg_match('/[oi]$/u', $singular)) {
                    $forms[] = $singular.'es';                // potato -> potatoes, chilli -> chillies
                }
            }
        }

        return array_values(array_unique($forms));
    }
}
