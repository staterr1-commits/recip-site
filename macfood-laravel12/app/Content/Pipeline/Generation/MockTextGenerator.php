<?php

namespace App\Content\Pipeline\Generation;

use App\Content\Pipeline\ContentBrief;

/**
 * Offline, deterministic stand-in for the AI roles. It edits only what the
 * writer prompt allows (capitalisation, punctuation, whitespace) and builds
 * the introduction and meta description from facts in the brief. Token
 * counts are estimates from the real prompts and answers.
 *
 * $faults lets tests inject the mistakes a real model can make, to prove the
 * checks catch them: "add_ingredient", "add_year", "drop_step", "add_time".
 */
final class MockTextGenerator implements TextGenerator
{
    /** @param  list<string>  $faults */
    public function __construct(private readonly array $faults = []) {}

    public function name(): string
    {
        return 'mock';
    }

    public function write(ContentBrief $brief): GeneratedDraft
    {
        $ingredients = array_map(fn ($l) => self::tidy($l, false), $brief->ingredients);
        $steps = array_map(fn ($l) => self::tidy($l, true), $brief->steps);
        $title = self::titleCase($brief->title);
        if (mb_strlen($title) < 10) {
            $title .= ' (historical recipe)';
        }

        $named = array_slice(array_map(fn ($l) => self::tidy($l, false), $brief->ingredients), 0, 2);
        $kind = $brief->cuisine ? (preg_match('/^[AEIOU]/i', $brief->cuisine) ? 'An ' : 'A ').$brief->cuisine.' recipe' : 'A recipe';
        $intro = "{$kind} from a historical cookbook, prepared for reading from the original transcription. "
            .'It uses '.count($ingredients).' ingredients, among them '.mb_strtolower(implode(' and ', $named)).'.';
        $meta = self::fit("{$title}: a historical ".($brief->cuisine ? $brief->cuisine.' ' : '').'recipe with '
            .count($ingredients).' ingredients and '.count($steps).' steps, from an old cookbook.', 160);

        if (in_array('add_ingredient', $this->faults, true)) {
            $ingredients[] = 'A pinch of saffron';
        }
        if (in_array('drop_step', $this->faults, true)) {
            array_pop($steps);
        }
        if (in_array('add_year', $this->faults, true)) {
            $intro .= ' It was first printed in 1864.';
        }
        if (in_array('add_time', $this->faults, true)) {
            $steps[] = 'Bake for 45 minutes at 180 °C.';
        }

        $answer = json_encode(compact('title', 'intro', 'ingredients', 'steps') + ['meta_description' => $meta]);

        return new GeneratedDraft(
            $title, $intro, array_values($ingredients), array_values($steps), $meta, 'mock',
            Prompts::estimateTokens(Prompts::WRITER_SYSTEM.Prompts::writerUser($brief)),
            Prompts::estimateTokens((string) $answer), true,
        );
    }

    public function review(ContentBrief $brief, GeneratedDraft $draft): array
    {
        // The mock reviewer finds nothing on its own: the rule-based fact
        // check is what decides. A real reviewer is a second, independent opinion.
        return [
            'unsupported' => [],
            'model' => 'mock',
            'input_tokens' => Prompts::estimateTokens(Prompts::REVIEWER_SYSTEM.Prompts::reviewerUser($brief, $draft)),
            'output_tokens' => 10,
        ];
    }

    private static function tidy(string $line, bool $sentence): string
    {
        $line = trim(preg_replace('/\s+/u', ' ', $line) ?? $line);
        $line = mb_strtoupper(mb_substr($line, 0, 1)).mb_substr($line, 1);
        if ($sentence && ! preg_match('/[.!?]$/u', $line)) {
            $line .= '.';
        }

        return $line;
    }

    private static function titleCase(string $title): string
    {
        $small = ['a', 'an', 'and', 'or', 'of', 'the', 'to', 'in', 'with', 'without', 'for', 'on', 'à', 'la', 'de'];
        $words = preg_split('/\s+/u', trim($title)) ?: [];

        return implode(' ', array_map(fn ($w, $i) => $i > 0 && in_array(mb_strtolower($w), $small, true)
            ? mb_strtolower($w) : mb_strtoupper(mb_substr($w, 0, 1)).mb_substr($w, 1), $words, array_keys($words)));
    }

    private static function fit(string $text, int $max): string
    {
        return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, $max - 1)).'…';
    }
}
