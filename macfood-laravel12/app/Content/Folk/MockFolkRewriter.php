<?php

namespace App\Content\Folk;

/**
 * Offline and deterministic: neutral placeholder steps that only name the
 * given ingredients. It proves the pipeline (selection, facts, similarity
 * check, report); its text is never publishable (publishable = false).
 */
final class MockFolkRewriter implements FolkRewriter
{
    public function name(): string
    {
        return 'mock';
    }

    public function rewrite(string $dish, array $ingredients): array
    {
        $names = array_values(array_filter(array_map(fn ($i) => self::shortName($i), $ingredients)));
        if (count($names) < 2) {
            return ['steps' => [], 'insufficient' => true, 'model' => 'mock', 'input_tokens' => 0, 'output_tokens' => 0, 'publishable' => false];
        }
        $first = array_slice($names, 0, (int) ceil(count($names) / 2));
        $rest = array_slice($names, count($first));
        $steps = [
            'Set out and measure every ingredient before you start.',
            'Prepare the '.self::list($first).' as the dish requires.',
        ];
        if ($rest !== []) {
            $steps[] = 'Add the '.self::list($rest).' and combine everything evenly.';
        }
        $steps[] = 'Cook until done, taste, adjust the seasoning and serve the '.mb_strtolower($dish).'.';

        return ['steps' => $steps, 'insufficient' => false, 'model' => 'mock', 'input_tokens' => 0, 'output_tokens' => 0, 'publishable' => false];
    }

    private static function shortName(string $line): string
    {
        $t = mb_strtolower(trim((string) preg_replace('/\([^)]*\)/u', '', $line)));
        $t = trim(explode(',', $t)[0]);
        $t = (string) preg_replace('/^[\d\s\/½¼¾⅓⅔.,-]+/u', '', $t);
        $t = (string) preg_replace('/^(cups?|tablespoons?|teaspoons?|pounds?|lbs?|ounces?|oz|quarts?|pints?|grams?|g|kg|litres?|liters?|ml|pinch|handful|cloves?|slices?)\s+(of\s+)?/u', '', $t);

        return mb_substr(trim($t, ' ,.;:'), 0, 40);
    }

    /** @param list<string> $xs */
    private static function list(array $xs): string
    {
        return count($xs) === 1 ? $xs[0] : implode(', ', array_slice($xs, 0, -1)).' and '.end($xs);
    }
}
