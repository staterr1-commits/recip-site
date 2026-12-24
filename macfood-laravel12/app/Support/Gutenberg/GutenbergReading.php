<?php

namespace App\Support\Gutenberg;

/**
 * The ingredient lines and method steps of a Project Gutenberg record, read
 * again from the book text it stores (body_markdown).
 *
 * The import split each span with fixed rules (R3). One rule took any short
 * line that begins with a quantity ("a cupful, strain through…") for an
 * ingredient line, also when that line is only the wrapped middle of a
 * paragraph. The line then left the method, so steps lost words and
 * quantities ("add the yolks of of butter" for "add the yolks of four eggs
 * beaten with the juice of a lemon, and two tablespoonfuls of butter").
 *
 * This reading applies the same rules with that one fix: a line that wraps
 * into the next line, or continues the line before it, stays in the method.
 * Nothing is written or rephrased: every line it returns is a verbatim piece
 * of the stored book text (checked; otherwise null and the stored lines are
 * shown). Stored columns are never changed, so record integrity is kept.
 */
final class GutenbergReading
{
    private const UNITS = '(?:cups?|cupfuls?|teacups?|teacupfuls?|coffee-?cups?|tumblers?|tumblerfuls?|glass(?:es|ful)?|wine-?glass(?:es|fuls?)?|(?:table|tea|dessert|salt|egg)-?spoons?(?:fuls?)?|tbsps?\.?|tsps?\.?|spoonfuls?|pounds?|lbs?\.?|ounces?|ozs?\.?|pints?|pts?\.?|quarts?|qts?\.?|gills?|gallons?|pecks?|bushels?|drams?|drachms?|pinch(?:es)?|dash(?:es)?|handfuls?|slices?|cans?|bunch(?:es)?|heads?|sprigs?|stalks?|cloves?|blades?|sticks?|squares?|dozen|doz\.?|grains?|saltspoonfuls?|inch(?:es)?)';

    private const NUM = '(?:\d+(?:[ -]?\d\/\d)?|\d*[½¼¾⅓⅔⅛]|\d\/\d|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|half|a|an|quarter|a few|several|some)';

    private const VERBS = '/\b(boil|bake|roast|fry|stew|broil|mix|beat|stir|add|put|pour|cut|chop|mince|season|serve|simmer|strain|melt|cook|steam|scald|whip|knead|roll|grate|slice|peel|wash|soak|cover|place|set|let|take|make|rub|sift|fold|spread|garnish|toast|heat|brown|baste|drain|pound|blanch|skim|thicken|sweeten|flavour|flavor|grease|fill|dip|dredge|lay|turn)\b/iu';

    private const SEP = '(?:\.\s*(?:--|—|–|-)|\s*(?:--|—))';

    private const CONTRIB = '/[-—–]{1,2}\s*_?(?P<who>(?:Mrs\.?|Miss|Mr\.?|Dr\.?|Madame|Mme\.?)\s?[^_]{0,40}?)_?\.?\s*$/u';

    /** A line at least this long is a filled line of running prose when it does not end a sentence. */
    private const PROSE_LINE = 50;

    /** Lines of a list are shorter than this. */
    private const SHORT_LINE = 60;

    /**
     * [ingredients, steps] read from the book text, or null when the text
     * cannot be read with certainty (the stored lines are then shown).
     *
     * @param  list<string>  $storedIngredients
     * @return array{0: list<string>, 1: list<string>}|null
     */
    public static function read(string $body, array $storedIngredients): ?array
    {
        $lines = explode("\n", str_replace("\r", '', $body));
        $first = self::firstLine($lines);
        if ($first === null) {
            return null;
        }
        // The heading: a line of its own (dropped), or a title run into the
        // first line of the text ("CORN OYSTERS.--Three dozen ears…").
        $rest = self::inlineRest($lines[$first]);
        if ($rest !== null) {
            $lines[$first] = $rest;
        } elseif (! isset($lines[$first + 1]) || trim($lines[$first + 1]) === '') {
            $lines[$first] = '';
        } else {
            return null;
        }

        $blocks = self::blocks($lines);
        [$ingredients, $paras] = self::split($blocks, true);
        // Fewer than two list lines: the book gives the recipe as running
        // text. Its quantities stay in the method, in full; no list is
        // pieced together from phrases, which could cut a quantity short.
        if (count($ingredients) < 2) {
            [$ingredients, $paras] = self::split($blocks, false);
        }
        if ($paras !== [] && preg_match(self::CONTRIB, end($paras), $m, PREG_OFFSET_CAPTURE)) {
            $paras[count($paras) - 1] = trim(substr(end($paras), 0, $m[0][1]));
        }
        $steps = [];
        foreach ($paras as $p) {
            foreach (preg_split('/(?<=[.!?])\s+(?=[A-Z])/u', $p) ?: [] as $s) {
                $s = trim($s);
                if (mb_strlen($s) > 2) {
                    $steps[] = $s;
                }
            }
        }
        $ingredients = array_values(array_filter(array_map('trim', $ingredients), fn ($x) => $x !== ''));

        if ($steps === [] || ! self::verbatim($body, [...$ingredients, ...$steps])) {
            return null;
        }

        return [$ingredients, $steps];
    }

    /** Same test as the import (R3) for an ingredient line. */
    private static function isIngredientLine(string $s): bool
    {
        $qtyLine = preg_match('/^\s*(?:[-*•]\s*)?(?:'.self::NUM.'\b|butter the size|a little|salt|pepper|yolks?|whites?|eggs?\b).{0,90}$/iu', $s) === 1;
        $qty = preg_match('/\b'.self::NUM.'\s+(?:\w+\s+)?'.self::UNITS.'\b/iu', $s) === 1;
        $len = mb_strlen($s);

        return ($len <= 90 && $qtyLine && ! preg_match('/[.;]$/u', $s))
            || ($len <= 70 && $qtyLine && $qty && ! preg_match(self::VERBS, $s));
    }

    /** A filled line that runs on into a next line starting in lower case. */
    private static function wrapsIntoNext(string $s, ?string $next): bool
    {
        return $next !== null && mb_strlen($s) >= self::PROSE_LINE
            && ! preg_match('/[.!?:]["”’)\]_]*$/u', $s)
            && preg_match('/^[_"“(]*\p{Ll}/u', $next) === 1;
    }

    /** The line before is a filled line of prose that does not end a clause. */
    private static function continuesPrevious(?string $prev): bool
    {
        return $prev !== null && mb_strlen($prev) >= self::PROSE_LINE
            && ! preg_match('/[.!?:;]["”’)\]_]*$/u', $prev);
    }

    /**
     * List lines and paragraphs of method text.
     *
     * A run of short lines (one block, or one-line blocks in a row) with at
     * least two lines that open with a quantity is a list: its lines that
     * open with a quantity or name no action are ingredient lines
     * ("10 eggs." / "1 pound sugar." / "Rind of 1 lemon, and juice of ½
     * lemon."). In running text the import's line test applies, but never
     * to a line that is part of a wrapped sentence.
     *
     * @param  list<list<string>>  $blocks
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function split(array $blocks, bool $lists): array
    {
        $short = fn (array $block) => max(array_map('mb_strlen', $block)) < self::SHORT_LINE;
        $inList = [];
        for ($i = 0, $n = count($blocks); $i < $n; $i++) {
            if (! $short($blocks[$i])) {
                continue;
            }
            $run = [$i];
            while ($i + 1 < $n && $short($blocks[$i + 1]) && (count($blocks[$i]) === 1 || count($blocks[$i + 1]) === 1 || count($run) === 1) && count($blocks[$i + 1]) <= 12) {
                if (count($blocks[$i]) > 1 && count($blocks[$i + 1]) > 1) {
                    break;
                }
                $run[] = ++$i;
            }
            $qty = 0;
            foreach ($run as $k) {
                foreach ($blocks[$k] as $line) {
                    $qty += self::opensWithQuantity($line) ? 1 : 0;
                }
            }
            if ($qty >= 2) {
                foreach ($run as $k) {
                    $inList[$k] = true;
                }
            }
        }

        $ingredients = [];
        $paras = [];
        foreach ($blocks as $b => $block) {
            $prose = [];
            foreach ($block as $j => $s) {
                if (preg_match('/^\[(Illustration|Footnote|Sidenote)/i', $s)) {
                    continue;
                }
                $listLine = $lists && (isset($inList[$b])
                    ? self::opensWithQuantity($s) || ! preg_match(self::VERBS, $s)
                    : self::isIngredientLine($s)
                        && ! self::wrapsIntoNext($s, $block[$j + 1] ?? null)
                        && ! self::continuesPrevious($block[$j - 1] ?? null));
                if ($listLine) {
                    $ingredients[] = rtrim($s, ',;.');
                } else {
                    $prose[] = $s;
                }
            }
            if ($prose !== []) {
                $paras[] = trim((string) preg_replace('/\s+/u', ' ', implode(' ', $prose)));
            }
        }

        return [$ingredients, $paras];
    }

    private static function opensWithQuantity(string $s): bool
    {
        return preg_match('/^\s*(?:[-*•]\s*)?(?:'.self::NUM.'\b|butter the size|a little|salt|pepper|yolks?|whites?|eggs?\b)/iu', $s) === 1;
    }

    /** @param  list<string>  $lines */
    private static function firstLine(array $lines): ?int
    {
        foreach ($lines as $i => $l) {
            if (trim($l) !== '') {
                return $i;
            }
        }

        return null;
    }

    private static function inlineRest(string $line): ?string
    {
        $inline = '/^\s*(?:No\.\s*)?(?P<num>\d{1,4})?\.?\s*(?P<mk>[+_=]?)(?P<title>[A-Z][^.\n]{2,80}?)(?:\.?(?P=mk))'.self::SEP.'\s*(?P<rest>\S.*)$/u';
        $caps = '/^\s*(?P<title>[A-Z][A-Z0-9 ,;&\'’()-]{3,70}?)'.self::SEP.'\s*(?P<rest>\S.*)$/u';
        foreach ([$inline, $caps] as $re) {
            if (preg_match($re, $line, $m)) {
                return $m['rest'];
            }
        }

        return null;
    }

    /**
     * Paragraph blocks of trimmed lines.
     *
     * @param  list<string>  $lines
     * @return list<list<string>>
     */
    private static function blocks(array $lines): array
    {
        $out = [];
        $cur = [];
        foreach ($lines as $l) {
            if (trim($l) === '') {
                if ($cur !== []) {
                    $out[] = $cur;
                    $cur = [];
                }
            } else {
                $cur[] = trim($l);
            }
        }
        if ($cur !== []) {
            $out[] = $cur;
        }

        return $out;
    }

    private static function key(string $s): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', rtrim(trim($s), ',;.'))));
    }

    private static function flat(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /** @param  list<string>  $pieces */
    private static function verbatim(string $body, array $pieces): bool
    {
        $flat = self::flat($body);
        foreach ($pieces as $p) {
            if (! str_contains($flat, self::flat($p))) {
                return false;
            }
        }

        return true;
    }
}
