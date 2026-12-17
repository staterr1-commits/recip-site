<?php

/*
|--------------------------------------------------------------------------
| open-recipe-archive pilot import (drafts only)
|--------------------------------------------------------------------------
|
| Only the sources listed in "allowed" are imported. Every other source is
| deferred automatically. "excluded" sources are never imported, whatever
| else is configured. Rights bases come from the final rights report of
| 2026-12-12 and were NOT verified online (archive.org and gutenberg.org
| were unreachable from the audit environment).
|
| Keys are "<collection>|<source_title>" exactly as in recipes.jsonl.
|
*/

// LEGACY CLAIM (NOT A DECISION). The four strings below were written by the
// import from dates in the archive data (source_year, an author's death year).
// They are kept unchanged only so that the pilot import keeps writing exactly
// the values already stored in archive_recipes. They are not a rights status: attribution:backfill
// copies them into bibliographic_sources.legacy_values and rights_components.notes
// marked "legacy claim, not a decision", and nothing displays them. Rights are
// decided only by a person (rights_assessments, see RightsAssessor).
$us = 'US: published before 1931 (source_year from archive data; scan not verified online)';
$editorial = 'English original; restructured into ingredient list and numbered steps by open-recipe-archive';
$e1 = 'EU: E1, published 1880 or earlier (source_year from archive data)';
$e2 = fn (int $year) => "EU: E2, author died {$year} (reference date, not verified online)";

return [

    'source_repository' => 'AdamBouhmad/open-recipe-archive',
    'source_commit' => 'ae3bd2c009a8899dfe63b9166fa98ae3fa8041a8',

    // SHA-256 of the uploaded open-recipe-archive.zip that was audited.
    // The import refuses any other file.
    'expected_sha256' => env('ARCHIVE_PILOT_SHA256', 'b172129ea0a6ffbecee2b9a6ed51e65c42414232441eb5667e321f699ef58311'),

    'selection_version' => '2026-12-12-final-report-group-1',

    'editor_credit' => 'open-recipe-archive (Unlicense)',

    'allowed' => [
        'australian-table|The English and Australian Cookery Book' => ['us' => $us, 'eu' => $e1, 'layer' => $editorial],
        'australian-table|The Art of Living in Australia' => ['us' => $us, 'eu' => $e2(1909), 'layer' => $editorial],
        'indian-kitchen|Culinary Jottings for Madras' => ['us' => $us, 'eu' => $e2(1916), 'layer' => $editorial],
        'indian-kitchen|The Indian Cookery Book' => ['us' => $us, 'eu' => $e1, 'layer' => $editorial],
        'jewish-kitchen|An Easy and Economical Book of Jewish Cookery' => ['us' => $us, 'eu' => $e1, 'layer' => $editorial],
        'jewish-kitchen|The Jewish Manual' => ['us' => $us, 'eu' => $e1, 'layer' => $editorial],
        'louisiana-creole|La Cuisine Creole' => ['us' => $us, 'eu' => $e2(1904), 'layer' => $editorial],
        'ottoman-turkish|A Turkish Cookery Book' => ['us' => $us, 'eu' => $e1, 'layer' => $editorial],
        'victorian-britain|The Book of Household Management' => ['us' => $us, 'eu' => $e2(1865), 'layer' => $editorial],
        'ye-old-american|The Boston Cooking-School Cook Book' => ['us' => $us, 'eu' => $e2(1915), 'layer' => $editorial],
        'ye-old-american|The Whitehouse Cookbook' => ['us' => $us, 'eu' => $e2(1926), 'layer' => $editorial],
        'ye-old-american|Common Sense in the Household' => ['us' => $us, 'eu' => $e2(1922), 'layer' => $editorial],
        "ye-old-american|Miss Leslie's Complete Cookery" => ['us' => $us, 'eu' => $e1, 'layer' => $editorial],
        'ye-old-american|The Virginia Housewife; Or, Methodical Cook' => ['us' => $us, 'eu' => $e1, 'layer' => $editorial],
        'ye-old-american|American Cookery' => ['us' => $us, 'eu' => $e1, 'layer' => $editorial],
    ],

    // Group 3: never imported. The archive files themselves are left untouched.
    'excluded' => [
        'hollandse-keuken|Kookboek van de Amsterdamse Huishoudschool',
    ],

    // Expected totals for the audited archive.
    'expected' => [
        'total' => 54843,
        'allowed' => 10953,
        'excluded' => 1067,
        'deferred' => 42823,
    ],

    // Per-record decisions made by tools/archive_pilot/classify.py from the same
    // archive: records to skip (non-food, exact duplicates) and review flags.
    // The import refuses to run if this file is missing or does not match the
    // archive record by record (sha256 of every JSONL line).
    'decisions_path' => env('ARCHIVE_PILOT_DECISIONS', database_path('data/archive_pilot_decisions.json')),

    'expected_decisions' => [
        'import' => 10874,
        'skip' => 79,
    ],

    // Flags that keep a draft out of publishing until someone has looked at it.
    'review_flags' => [
        'similar_review', 'incomplete', 'depends_on_other_recipe', 'ocr_title_suspected', 'ocr_homoglyph_suspected',
    ],
];
