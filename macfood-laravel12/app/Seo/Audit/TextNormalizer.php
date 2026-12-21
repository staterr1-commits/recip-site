<?php

namespace App\Seo\Audit;

use Normalizer;

/**
 * Normalisation for duplicate detection level L1: Unicode NFKC, lower case,
 * punctuation and markup symbols removed, white space collapsed. Level L0
 * compares the stored text byte for byte.
 */
final class TextNormalizer
{
    public static function text(?string $value): string
    {
        $value = (string) $value;
        if (class_exists(Normalizer::class)) {
            $value = Normalizer::normalize($value, Normalizer::FORM_KC) ?: $value;
        }
        $value = mb_strtolower($value, 'UTF-8');
        $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    /**
     * Ingredient lines normalised, empty lines dropped, order ignored.
     *
     * @param  iterable<string|null>  $lines
     */
    public static function ingredients(iterable $lines): string
    {
        $out = [];
        foreach ($lines as $line) {
            $line = self::text($line);
            if ($line !== '') {
                $out[] = $line;
            }
        }
        sort($out, SORT_STRING);

        return implode("\n", $out);
    }
}
