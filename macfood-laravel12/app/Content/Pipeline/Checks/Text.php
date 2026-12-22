<?php

namespace App\Content\Pipeline\Checks;

use App\Seo\Audit\TextNormalizer;

/** Word-level helpers shared by the checks (built on the audit's normaliser). */
final class Text
{
    private const STOP = ['a', 'an', 'and', 'or', 'of', 'the', 'to', 'in', 'on', 'with', 'it', 'is', 'be', 'as', 'at', 'by', 'for', 'if', 'into', 'them', 'then', 'this', 'that', 'some', 'well', 'when', 'till', 'until', 'let', 'put', 'add', 'all', 'your', 'you'];

    /** @return list<string> */
    public static function words(string $text): array
    {
        $out = [];
        foreach (explode(' ', TextNormalizer::text($text)) as $w) {
            if ($w !== '' && ! in_array($w, self::STOP, true)) {
                $out[] = self::stem($w);
            }
        }

        return $out;
    }

    public static function jaccard(array $a, array $b): float
    {
        $a = array_unique($a);
        $b = array_unique($b);
        if ($a === [] && $b === []) {
            return 1.0;
        }

        return count(array_intersect($a, $b)) / max(1, count(array_unique(array_merge($a, $b))));
    }

    /** Numbers written with digits (1, 1/2, 2.5, 1864). @return list<string> */
    public static function numbers(string $text): array
    {
        preg_match_all('/\d+(?:[.,\/]\d+)?/u', $text, $m);

        return array_values(array_unique($m[0]));
    }

    /** A light stemmer, so "eggs" matches "egg" and "beaten" matches "beat". */
    private static function stem(string $w): string
    {
        foreach (['ies' => 'y', 'es' => '', 's' => '', 'ed' => '', 'en' => '', 'ing' => ''] as $suffix => $repl) {
            if (mb_strlen($w) > 4 && str_ends_with($w, $suffix)) {
                return mb_substr($w, 0, -mb_strlen($suffix)).$repl;
            }
        }

        return $w;
    }
}
