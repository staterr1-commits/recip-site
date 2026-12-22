<?php

namespace App\Content\Analysis;

/**
 * Structure and quality of the source material, 0–100 and a grade, from
 * counts only (no AI): ingredients, steps, quantities, step length, and
 * parser flags. Explains every point it takes away.
 */
final class QualityAnalyzer
{
    public function analyse(string $title, array $ingredients, array $steps, array $fields, array $flags = []): array
    {
        $score = 100;
        $minus = [];
        $take = function (int $points, string $why) use (&$score, &$minus) {
            $score -= $points;
            $minus[] = "-{$points}:{$why}";
        };
        $ni = count($ingredients);
        $ns = count($steps);
        if (trim($title) === '' || mb_strlen($title) < 3) {
            $take(15, 'no_title');
        }
        if ($ni < 2) {
            $take(35, 'ingredients_lt_2');
        } elseif ($ni < 3) {
            $take(10, 'ingredients_lt_3');
        }
        if ($ns === 0) {
            $take(35, 'no_steps');
        }
        $ratio = $fields['quantity']['ratio'] ?? 0;
        if ($ratio < 0.5) {
            $take(15, 'few_quantities');
        } elseif ($ratio < 0.8) {
            $take(5, 'some_quantities_missing');
        }
        $stepChars = $ns ? array_sum(array_map('mb_strlen', $steps)) / $ns : 0;
        if ($ns && $stepChars < 25) {
            $take(10, 'very_short_steps');
        }
        $long = array_filter($ingredients, fn ($l) => mb_strlen($l) > 120);
        if ($long) {
            $take(10, 'ingredient_lines_look_like_prose');
        }
        foreach ($flags as $f) {
            if (str_starts_with($f, 'flag:')) {
                $take(3, $f);
            }
        }
        $score = max(0, $score);
        $grade = $score >= 85 ? 'A' : ($score >= 70 ? 'B' : ($score >= 50 ? 'C' : 'D'));

        return ['score' => $score, 'grade' => $grade, 'deductions' => $minus, 'ingredients' => $ni, 'steps' => $ns, 'avg_step_chars' => (int) round($stepChars)];
    }
}
