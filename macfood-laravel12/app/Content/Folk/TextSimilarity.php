<?php

namespace App\Content\Folk;

/**
 * Overlap of a new text with a source text, on normalised words:
 *  - containment: share of the new text's word 5-grams that occur in the source;
 *  - longest common run: the longest sequence of consecutive words both share.
 * The free facts (the ingredient lines) may be reused: their word sequences
 * are masked in both texts before comparing, so only the wording of the
 * method counts.
 */
final class TextSimilarity
{
    /** @return list<string> */
    public static function words(string $text): array
    {
        $t = mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text));

        return array_values(array_filter(explode(' ', $t), fn ($w) => $w !== ''));
    }

    /**
     * @param  list<string>  $facts  phrases that may be reused (masked)
     * @return array{containment: float, longest_common_run: int, shingles: int}
     */
    public static function compare(string $new, string $source, array $facts = [], int $n = 5): array
    {
        // Each fact is masked as written and in its usual short forms: the
        // part before the first comma, without a leading quantity.
        $variants = [];
        foreach ($facts as $f) {
            $f = (string) $f;
            foreach ([$f, explode(',', $f)[0], (string) preg_replace('/\([^)]*\)/u', ' ', explode(',', $f)[0])] as $v) {
                $w = self::words($v);
                $variants[implode(' ', $w)] = $w;
                while ($w !== [] && preg_match('/^(\d+|a|an|one|two|three|four|half|quarter|some|little|of|cups?|tablespoons?|teaspoons?|pounds?|lbs?|ounces?|oz|quarts?|pints?|grams?|g|kg|liters?|litres?|ml|pinch|handful|large|small|glass)$/u', $w[0])) {
                    array_shift($w);
                    $variants[implode(' ', $w)] = $w;
                }
            }
        }
        $masks = array_values(array_filter($variants));
        usort($masks, fn ($x, $y) => count($y) <=> count($x));
        $a = self::mask(self::words($new), $masks);
        $b = self::mask(self::words($source), $masks);
        $grams = function (array $w) use ($n) {
            $out = [];
            for ($i = 0; $i + $n <= count($w); $i++) {
                $g = array_slice($w, $i, $n);
                if (! in_array('|', $g, true)) {
                    $out[] = implode(' ', $g);
                }
            }

            return array_values(array_unique($out));
        };
        $ga = $grams($a);
        $gb = array_flip($grams($b));
        $hit = count(array_filter($ga, fn ($g) => isset($gb[$g])));

        return [
            'containment' => $ga === [] ? 0.0 : round($hit / count($ga), 4),
            'longest_common_run' => self::longestRun($a, $b),
            'shingles' => count($ga),
        ];
    }

    /** Replace every occurrence of a fact phrase by one boundary token "|". */
    private static function mask(array $w, array $masks): array
    {
        foreach ($masks as $m) {
            $k = count($m);
            $out = [];
            for ($i = 0; $i < count($w);) {
                if (array_slice($w, $i, $k) === $m) {
                    $out[] = '|';
                    $i += $k;
                } else {
                    $out[] = $w[$i++];
                }
            }
            $w = $out;
        }

        return $w;
    }

    /** Longest common substring on words (dynamic programming, one row). */
    private static function longestRun(array $a, array $b): int
    {
        $best = 0;
        $prev = array_fill(0, count($b) + 1, 0);
        foreach ($a as $x) {
            $cur = [0];
            foreach ($b as $j => $y) {
                $cur[$j + 1] = $x === $y && $x !== '|' ? $prev[$j] + 1 : 0;
                $best = max($best, $cur[$j + 1]);
            }
            $prev = $cur;
        }

        return $best;
    }
}
