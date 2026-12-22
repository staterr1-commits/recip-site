<?php

namespace App\Content\Pipeline;

use App\Models\ArchiveRecipe;
use App\Seo\Audit\TextNormalizer;

/**
 * Stage 2: the content task. Search terms come from the record itself (its
 * title, cuisine and main ingredients); nothing is invented. Facts that are
 * not verified for this record (author, year, book title) are listed as
 * forbidden, because the page credits the source from the archive fields,
 * not from generated text.
 */
final class BriefBuilder
{
    public function build(ArchiveRecipe $r): ContentBrief
    {
        $title = trim($r->title) !== '' ? $r->title : $r->title_original;
        $cuisine = $r->culture ? (config("archive_catalog.cultures.{$r->culture}") ?: null) : null;
        $ingredients = $r->ingredientLines();

        $base = TextNormalizer::text($title);
        $keywords = array_values(array_unique(array_filter([
            $base,
            $base.' recipe',
            $cuisine ? mb_strtolower($cuisine).' '.$base : null,
            'historical '.$base.' recipe',
        ])));

        $forbidden = array_values(array_filter([
            $r->source_author ? trim((string) $r->source_author) : null,
            preg_match('/^\d{4}$/', (string) $r->source_year) ? (string) $r->source_year : null,
        ], fn ($v) => $v !== null && mb_strlen($v) >= 4));

        $notes = [];
        if ($r->text_layer) {
            $notes[] = 'Transcription layer: '.$r->text_layer;
        }

        return new ContentBrief(
            $r->id, $r->record_sha256, $title, $cuisine, $ingredients, $r->directionSteps(),
            $keywords, $forbidden, $notes, (string) $r->source_title,
        );
    }
}
