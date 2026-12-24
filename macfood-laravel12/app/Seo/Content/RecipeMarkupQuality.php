<?php

namespace App\Seo\Content;

/**
 * Whether a historical record is fit to be marked up as schema.org/Recipe.
 *
 * Some transcriptions split prose across the ingredient list (household
 * hints, essays, a paragraph broken at line ends). Marking those up as a
 * Recipe would tell search engines something the page is not, so the page
 * keeps its text and breadcrumbs but gets no Recipe markup until an editor
 * fixes the record (the SEO audit lists them: recipe_ingredients_fragmented).
 */
final class RecipeMarkupQuality
{
    /** A line this long that starts in lower case is a piece of a sentence. */
    public const FRAGMENT_MIN_LENGTH = 55;

    /** Share of such lines from which the list counts as broken prose. */
    public const FRAGMENT_SHARE = 0.5;

    /**
     * @param  list<string>  $lines
     */
    public static function ingredientsLookFragmented(array $lines): bool
    {
        if ($lines === []) {
            return true;
        }

        return self::fragmentCount($lines) / count($lines) >= self::FRAGMENT_SHARE;
    }

    /**
     * @param  list<string>  $lines
     */
    public static function fragmentCount(array $lines): int
    {
        return count(array_filter($lines, fn (string $line) => mb_strlen($line) > self::FRAGMENT_MIN_LENGTH
            && preg_match('/^\p{Ll}/u', $line) === 1));
    }

    /**
     * @param  list<string>  $ingredients
     * @param  list<string>  $steps
     */
    public static function fitForRecipeMarkup(array $ingredients, array $steps): bool
    {
        // A recipe the book gives as running text has no list: it is still a
        // recipe, marked up without recipeIngredient (an optional property)
        // rather than with a list pieced together from its sentences.
        return $steps !== [] && ($ingredients === [] || ! self::ingredientsLookFragmented($ingredients));
    }
}
