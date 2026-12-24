<?php

namespace App\Support\Text;

use Normalizer;

/**
 * Safe repair of source text for display (page, meta description, JSON-LD).
 *
 * Only the form of the text is repaired, never its wording: no word, number,
 * unit, temperature or time is changed, added or removed. What it does:
 * - Unicode NFC, so "é" is one character;
 * - removes invisible characters (zero-width spaces and joiners, BOM, soft hyphen);
 * - repairs double-encoded UTF-8 ("cafÃ©" → "café", "donâ€™t" → "don’t");
 * - a Cyrillic or Greek letter that looks like a Latin one inside a Latin
 *   word becomes that Latin letter ("Baklawа" with a Cyrillic "а");
 *   a word written wholly in Cyrillic or Greek is left alone;
 * - collapses runs of spaces, and drops a space before , ; : ! ? and a
 *   closing bracket ("jam ; put" → "jam; put").
 *
 * The stored record is never changed (its integrity hash stays valid).
 */
final class PublicText
{
    /** Cyrillic and Greek letters that look exactly like Latin ones. */
    private const CONFUSABLE = [
        'а' => 'a', 'е' => 'e', 'о' => 'o', 'р' => 'p', 'с' => 'c', 'у' => 'y', 'х' => 'x',
        'і' => 'i', 'ј' => 'j', 'ѕ' => 's', 'ԁ' => 'd', 'ӏ' => 'l', 'һ' => 'h', 'ԛ' => 'q', 'ԝ' => 'w',
        'А' => 'A', 'В' => 'B', 'Е' => 'E', 'К' => 'K', 'М' => 'M', 'Н' => 'H', 'О' => 'O',
        'Р' => 'P', 'С' => 'C', 'Т' => 'T', 'Х' => 'X', 'У' => 'Y', 'І' => 'I', 'Ј' => 'J', 'Ѕ' => 'S',
        'ο' => 'o', 'ν' => 'v', 'ρ' => 'p', 'ι' => 'i',
        'Α' => 'A', 'Β' => 'B', 'Ε' => 'E', 'Ζ' => 'Z', 'Η' => 'H', 'Ι' => 'I', 'Κ' => 'K',
        'Μ' => 'M', 'Ν' => 'N', 'Ο' => 'O', 'Ρ' => 'P', 'Τ' => 'T', 'Υ' => 'Y', 'Χ' => 'X',
    ];

    public static function clean(?string $text): string
    {
        $t = (string) $text;
        if ($t === '') {
            return '';
        }
        $t = self::repairMojibake($t);
        $t = Normalizer::normalize($t, Normalizer::FORM_C) ?: $t;
        $t = (string) preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}\x{00AD}]/u', '', $t);
        $t = self::repairMixedScript($t);
        $t = (string) preg_replace('/[ \t\x{00A0}]{2,}/u', ' ', $t);
        $t = (string) preg_replace('/(?<=[\p{L}\p{N}.)”’"\'])[ \t]+(?=[,;:!?)](?:\s|$))/u', '', $t);

        return trim($t);
    }

    /**
     * A title for display: cleaned as above, without a stray leading dash,
     * underscore or footnote marker left over from the transcription
     * ("-Soups", "[2]Tomato Jelly"), and in normal case when the source sets
     * it in capitals ("TO MAKE ARROWROOT" → "To Make Arrowroot").
     */
    public static function title(?string $title): string
    {
        $t = self::clean($title);
        $t = (string) preg_replace('/^(?:\[\d{1,3}\]|[-–—_=+*\s])+(?=\S)/u', '', $t);
        $t = (string) preg_replace('/(?<=\p{L})\[\d{1,3}\]/u', '', $t);
        $letters = (string) preg_replace('/[^\p{L}]/u', '', (string) preg_replace(['/&c\b/u', '/\([^)]*\)/u'], '', $t));
        if (mb_strlen($letters) >= 4 && mb_strtoupper($letters) === $letters && preg_match('/\p{Lu}{2}/u', $letters)) {
            $t = self::titleCase($t);
        }

        return trim($t);
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    public static function lines(array $lines, bool $transcription = false): array
    {
        return array_values(array_filter(array_map(
            fn ($l) => self::clean($transcription ? self::withoutMarkup((string) $l) : (string) $l),
            $lines
        ), fn ($l) => $l !== ''));
    }

    /**
     * Plain-text transcriptions (Project Gutenberg) mark italics as _word_
     * and headings as =Title.= or +Title.+; the marks are not part of the
     * text and are removed (the words stay).
     */
    public static function withoutMarkup(string $t): string
    {
        foreach (['_', '=', '+'] as $m) {
            $q = preg_quote($m, '/');
            $t = (string) preg_replace('/(?<![\p{L}\p{N}'.$q.'])'.$q.'(\S(?:[^'.$q.'\n]{0,200}?\S)?)'.$q.'(?![\p{L}\p{N}'.$q.'])/u', '$1', $t);
        }

        // A mark left open by a line or span break ("(_M. Ude's", "=642.",
        // "Clams.--=Select", "FOR NAUSEA. +").
        $t = (string) preg_replace('/(?<![\p{L}\p{N}])_+|_+(?![\p{L}\p{N}])/u', '', $t);
        $t = (string) preg_replace(['/^\s*[=+](?=[\p{Lu}\p{N}])/u', '/(?<=--|—)[=+]/u', '/\s[=+]\s*$/u'], '', $t);

        return $t;
    }

    private static function titleCase(string $t): string
    {
        $small = ['a', 'an', 'and', 'as', 'at', 'au', 'aux', 'by', 'de', 'des', 'di', 'du', 'en', 'for', 'from', 'in', 'into', 'la', 'le', 'les', 'of', 'on', 'or', 'the', 'to', 'with', 'à'];
        $words = explode(' ', mb_strtolower($t));
        foreach ($words as $i => $w) {
            $words[$i] = $i > 0 && in_array($w, $small, true)
                ? $w
                : (string) preg_replace_callback('/(^|[-(“"]|(?<=^\p{L})[\'’])(\p{Ll})/u', fn ($m) => $m[1].mb_strtoupper($m[2]), $w);
        }
        $t = implode(' ', $words);

        // Roman numerals of numbered variants stay in capitals ("Soup II").
        return (string) preg_replace_callback('/(?<![\p{L}])([ivx]{1,5})(?![\p{L}\'’])/iu',
            fn ($m) => preg_match('/^(?=[ivx])(x{0,3})(ix|iv|v?i{0,3})$/i', $m[1]) && ! in_array(mb_strtolower($m[1]), ['i', 'vi', 'xi'], true)
                ? mb_strtoupper($m[1]) : $m[1], $t);
    }

    private static function repairMixedScript(string $t): string
    {
        if (! preg_match('/[\p{Cyrillic}\p{Greek}]/u', $t)) {
            return $t;
        }

        return (string) preg_replace_callback('/[\p{L}\p{M}]+/u', function ($m) {
            $w = $m[0];
            if (! preg_match('/\p{Latin}/u', $w) || ! preg_match('/[\p{Cyrillic}\p{Greek}]/u', $w)) {
                return $w;
            }
            $fixed = strtr($w, self::CONFUSABLE);

            // Only when every foreign letter had a Latin twin.
            return preg_match('/[\p{Cyrillic}\p{Greek}]/u', $fixed) ? $w : $fixed;
        }, $t);
    }

    private static function repairMojibake(string $t): string
    {
        if (! preg_match('/(?:Ã[\x{0080}-\x{00BF}]|Ã[ ]|â€[\x{0080}-\x{00BF}™œ”“˜]|Â[\x{00A0}-\x{00BF}])/u', $t)) {
            return $t;
        }

        return (string) preg_replace_callback('/(?:[ÂÃÄÅâ][\x{0080}-\x{00BF}€‚ƒ„…†‡ˆ‰Š‹ŒŽ‘’“”•–—˜™š›œžŸ ]{1,2})+/u', function ($m) {
            $bytes = @mb_convert_encoding($m[0], 'Windows-1252', 'UTF-8');
            if (! is_string($bytes) || ! mb_check_encoding($bytes, 'UTF-8') || $bytes === $m[0]) {
                return $m[0];
            }

            return $bytes;
        }, $t);
    }
}
