<?php

namespace App\Seo\Alt;

/**
 * Rule-based quality checks for an ALT text (no AI involved).
 *
 * Issue codes:
 *  - alt_empty            nothing written;
 *  - alt_too_short        fewer than min_words words;
 *  - alt_too_long         longer than max_chars characters;
 *  - alt_generic          only generic words ("image", "photo", "food", ...);
 *  - alt_redundant_prefix starts with "image of", "picture of", ...;
 *  - alt_repeats_title    is just the recipe title (no description of the image);
 *  - alt_duplicate        the same text is used for another image.
 */
final class AltQualityChecker
{
    private const GENERIC = ['image', 'photo', 'picture', 'food', 'dish', 'recipe', 'meal', 'img', 'photograph', 'pic', 'untitled', 'placeholder', 'thumbnail'];

    private const PREFIXES = ['image of', 'photo of', 'picture of', 'a photo of', 'an image of', 'a picture of', 'photograph of'];

    public function __construct(private readonly int $minWords = 3, private readonly int $maxChars = 125) {}

    public static function fromConfig(): self
    {
        return new self((int) config('seo_ai.alt.min_words', 3), (int) config('seo_ai.alt.max_chars', 125));
    }

    /**
     * @param  list<string>  $otherAltTexts  ALT texts used for other images
     * @return list<string>
     */
    public function check(?string $alt, ?string $recipeTitle = null, array $otherAltTexts = []): array
    {
        $text = trim((string) $alt);
        if ($text === '') {
            return ['alt_empty'];
        }

        $issues = [];
        $norm = self::normalise($text);
        $words = $norm === '' ? [] : explode(' ', $norm);

        if (count($words) < $this->minWords) {
            $issues[] = 'alt_too_short';
        }
        if (mb_strlen($text) > $this->maxChars) {
            $issues[] = 'alt_too_long';
        }
        if ($words !== [] && array_diff($words, array_merge(self::GENERIC, ['a', 'an', 'the', 'of'])) === []) {
            $issues[] = 'alt_generic';
        }
        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($norm, $prefix.' ') || $norm === $prefix) {
                $issues[] = 'alt_redundant_prefix';
                break;
            }
        }
        if ($recipeTitle !== null && $norm === self::normalise($recipeTitle)) {
            $issues[] = 'alt_repeats_title';
        }
        foreach ($otherAltTexts as $other) {
            if (self::normalise((string) $other) === $norm) {
                $issues[] = 'alt_duplicate';
                break;
            }
        }

        return $issues;
    }

    public static function normalise(string $text): string
    {
        $text = mb_strtolower($text);

        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text)));
    }
}
