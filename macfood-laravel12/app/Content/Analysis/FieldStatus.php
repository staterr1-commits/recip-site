<?php

namespace App\Content\Analysis;

/**
 * What the source itself says about quantities, weights, temperature, time,
 * servings and bibliography, labelled:
 *   STATED        the source gives it (the matched text is kept as evidence)
 *   UNRESOLVED    the source says it only vaguely ("a moderate oven")
 *   NOT_PROVIDED  the source does not say it
 *   NOT_VERIFIED  a value exists in the data but nobody checked it
 * Generated text is always AI_PROPOSAL. Nothing here fills a gap.
 */
final class FieldStatus
{
    public const STATED = 'STATED';

    public const UNRESOLVED = 'UNRESOLVED';

    public const NOT_PROVIDED = 'NOT_PROVIDED';

    public const AI_PROPOSAL = 'AI_PROPOSAL';

    public const NOT_VERIFIED = 'NOT_VERIFIED';

    private const NUMBER = '(?:\d+(?:[.,\/]\d+)?|½|¼|¾|⅓|one|two|three|four|five|six|seven|eight|nine|ten|twelve|half|dozen|a|an)';

    private const WEIGHT = '(?:ounces?|oz|pounds?|lbs?|grams?|gr|g|kg|kilos?|dkg|dag|gramos?|libras?|onzas?|pfund|lot|livres?|gramm|gramas?|quilos?|gram|kilo)';

    private const VOLUME = '(?:cups?|pints?|quarts?|gallons?|gills?|spoonfuls?|teaspoons?|tablespoons?|tsp|tbsp|ml|dl|cl|l|litres?|liters?|tazas?|cucharadas?|cucharaditas?|vasos?|copos?|chávenas?|colheres?|löffel|tasse|lžíce|hrnek|cups?)';

    public function analyse(array $ingredients, array $steps, array $provenance): array
    {
        $ingText = mb_strtolower(implode("\n", $ingredients));
        $all = mb_strtolower(implode("\n", array_merge($ingredients, $steps)));

        $withQty = 0;
        foreach ($ingredients as $line) {
            if (preg_match('/(^|\s)'.self::NUMBER.'\s/iu', mb_strtolower($line).' ') || preg_match('/\d/u', $line)) {
                $withQty++;
            }
        }
        $n = max(1, count($ingredients));

        return [
            'quantity' => [
                'status' => $withQty === 0 ? self::NOT_PROVIDED : ($withQty === count($ingredients) ? self::STATED : self::UNRESOLVED),
                'lines_with_quantity' => $withQty, 'lines' => count($ingredients), 'ratio' => round($withQty / $n, 2),
            ],
            'weight' => self::match($ingText, '/\b'.self::NUMBER.'\s*'.self::WEIGHT.'\b/iu'),
            'volume' => self::match($ingText, '/\b'.self::NUMBER.'\s*'.self::VOLUME.'\b/iu'),
            'temperature' => self::temperature($all),
            'time' => self::time($all),
            'servings' => self::match($all, '/\b(serves|for)\s+\d+\s*(persons?|people)?|\b\d+\s*(portions?|servings?|porciones|personas|porções|pessoas|personen|portionen|porcí|osob|personer|portioner|annos)\b/iu'),
            'bibliography' => $provenance,
        ];
    }

    private static function match(string $text, string $re): array
    {
        if (preg_match($re, $text, $m)) {
            return ['status' => self::STATED, 'evidence' => mb_substr(trim($m[0]), 0, 60)];
        }

        return ['status' => self::NOT_PROVIDED];
    }

    private static function temperature(string $t): array
    {
        if (preg_match('/\d{2,3}\s*(°|º|degrees?|grad|grados|graus|stupň\w*)\s*[cf]?\b/iu', $t, $m)) {
            return ['status' => self::STATED, 'evidence' => trim($m[0])];
        }
        if (preg_match('/\b(moderate|quick|slow|hot|cool|brisk|steady)\s+oven\b|horno\s+(moderado|caliente|suave|lento)|forno\s+(moderado|quente|brando)|mittelhitze|mäßige?r?\s+hitze|gas\s*mark/iu', $t, $m)) {
            return ['status' => self::UNRESOLVED, 'evidence' => trim($m[0]), 'note' => 'stated only as an oven description, no number'];
        }

        return ['status' => self::NOT_PROVIDED];
    }

    private static function time(string $t): array
    {
        if (preg_match('/\b'.self::NUMBER.'\s*(minutes?|mins?|hours?|hrs?|minutos?|horas?|minuten|stunden?|minut\w*|hodin\w*|timer?|tunti\w*|minuter|órá\w*|perc\w*)\b/iu', $t, $m)) {
            return ['status' => self::STATED, 'evidence' => trim($m[0])];
        }
        if (preg_match('/\b(until|till)\s+(done|tender|brown|cooked|soft|thick|ready)\b|hasta\s+que|bis\s+(es|sie)/iu', $t, $m)) {
            return ['status' => self::UNRESOLVED, 'evidence' => trim($m[0]), 'note' => 'stated as a condition, no duration'];
        }

        return ['status' => self::NOT_PROVIDED];
    }
}
