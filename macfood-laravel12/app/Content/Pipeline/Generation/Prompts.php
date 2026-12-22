<?php

namespace App\Content\Pipeline\Generation;

use App\Content\Pipeline\ContentBrief;

/**
 * The prompts of both AI roles. The mock adapter uses the same text to
 * estimate token counts, so estimates follow the real request size.
 */
final class Prompts
{
    public const WRITER_SYSTEM = <<<'TXT'
You prepare reading editions of historical recipes for MacFood, an archive of recipes transcribed from old cookbooks.
Work only from the source given. Keep every ingredient and every step, in order, with the same quantities.
You may modernise spelling and punctuation, split long sentences and capitalise lines.
Never add an ingredient, quantity, time, temperature, serving size, author, date, place or claim that the source does not contain.
Never name the cookbook's author or year. Write in English.
The introduction is one or two sentences describing what the dish is, using only facts from the source.
The title is 10 to 65 characters: keep the source title, and if it is shorter than 10 characters add a plain descriptor such as "(historical recipe)".
The meta description is 50 to 160 characters.
TXT;

    public const REVIEWER_SYSTEM = <<<'TXT'
You check a reading edition of a historical recipe against its source transcription.
List every statement in the edition that the source does not support: an added ingredient, quantity, time, temperature, serving size, author, date, place, health or history claim.
Do not list changes of spelling, punctuation or sentence order. If everything is supported, return an empty list.
TXT;

    public static function writerUser(ContentBrief $brief): string
    {
        return "Source title: {$brief->title}\n"
            .($brief->cuisine ? "Cuisine (catalogue label): {$brief->cuisine}\n" : '')
            ."Ingredients (source):\n- ".implode("\n- ", $brief->ingredients)."\n"
            ."Steps (source):\n".implode("\n", array_map(fn ($s, $i) => ($i + 1).'. '.$s, $brief->steps, array_keys($brief->steps)))."\n"
            .'Search terms to use naturally where they fit: '.implode(', ', $brief->keywords);
    }

    public static function reviewerUser(ContentBrief $brief, GeneratedDraft $draft): string
    {
        return "SOURCE\n".self::writerUser($brief)."\n\nEDITION\n".$draft->fullText();
    }

    /** JSON schema of the writer's answer (structured outputs). */
    public static function writerSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string'],
                'intro' => ['type' => 'string'],
                'ingredients' => ['type' => 'array', 'items' => ['type' => 'string']],
                'steps' => ['type' => 'array', 'items' => ['type' => 'string']],
                'meta_description' => ['type' => 'string'],
            ],
            'required' => ['title', 'intro', 'ingredients', 'steps', 'meta_description'],
            'additionalProperties' => false,
        ];
    }

    public static function reviewerSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['unsupported' => ['type' => 'array', 'items' => ['type' => 'string']]],
            'required' => ['unsupported'],
            'additionalProperties' => false,
        ];
    }

    /** Rough token estimate (about four characters per token in English). */
    public static function estimateTokens(string $text): int
    {
        return (int) ceil(mb_strlen($text) / 4);
    }
}
