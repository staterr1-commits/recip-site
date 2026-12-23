<?php

namespace App\Support\Gutenberg;

use App\Models\ArchiveRecipe;
use App\Support\Archive\CatalogRecord;
use Illuminate\Support\Str;

/**
 * One recipe of a frozen Project Gutenberg book (R3 span, R4 verdict) as an
 * archive_recipes row. Used by the import and by the integrity check, so the
 * two can never disagree about what a record must contain.
 *
 * The text is the span of the book exactly as printed, minus the
 * "[Illustration: …]" markers (MacFood shows no illustrations). The licence
 * header and footer of the digital edition lie outside every span and are
 * never copied; a span that mentions "Gutenberg" is refused. Attribution
 * keeps the book, its author and the edition year stated in the book.
 */
final class GutenbergRecord
{
    public const COLLECTION = 'historic-cookbooks';

    public const RIGHTS_GROUP = 4;

    /** Years outside this range from the front matter are not edition years. */
    public const YEAR_MIN = 1600;

    public const YEAR_MAX = 1930;

    /**
     * Why this candidate is not imported (null: it is).
     *
     * @param  list<string>  $bookLines  lines of the frozen book file
     */
    public static function refusal(array $row, array $bookLines): ?string
    {
        if (! in_array($row['status'] ?? null, ['accept', 'review'], true)) {
            return 'r4_'.($row['status'] ?? 'unknown');
        }
        [$ing, $steps] = self::parts($row);
        if (count($ing) < 2 || $steps === []) {
            return 'incomplete';
        }
        if (! hash_equals((string) $row['span_sha256'], hash('sha256', (string) $row['span_text']))) {
            return 'span_sha256_mismatch';
        }
        if (self::span($bookLines, (int) $row['line_from'], (int) $row['line_to']) !== $row['span_text']) {
            return 'span_not_in_frozen_book';
        }
        if (preg_match('/gutenberg/i', (string) $row['span_text'])) {
            return 'span_mentions_gutenberg';
        }

        return null;
    }

    public static function span(array $lines, int $from, int $to): string
    {
        return implode("\n", array_slice($lines, $from - 1, $to - $from + 1));
    }

    /** @return array{0: list<string>, 1: list<string>} */
    public static function parts(array $row): array
    {
        $clean = fn (array $xs) => array_values(array_filter(array_map(fn ($x) => trim(self::stripIllustrations((string) $x)), $xs), fn ($x) => $x !== ''));

        return [
            $clean(array_merge((array) ($row['ingredients'] ?? []), (array) ($row['ingredients_from_prose'] ?? []))),
            $clean((array) ($row['directions'] ?? [])),
        ];
    }

    public static function stripIllustrations(string $text): string
    {
        // A marker can close after the span ends: then it runs to the end of the text.
        $text = (string) preg_replace('/\[Illustration[^\]]*(\]|$)/is', '', $text);

        return (string) preg_replace("/\n{3,}/", "\n\n", $text);
    }

    /** "BOILED CUSTARD." → "Boiled Custard"; mixed case is kept. */
    public static function cleanTitle(string $heading): string
    {
        $t = trim((string) preg_replace('/\s+/u', ' ', str_replace('_', '', $heading)));
        $t = trim((string) preg_replace('/^(No\.\s*)?[0-9IVXLC]+\.\s*[—–-]?\s*/u', '', $t)) ?: $t;
        $t = rtrim($t, ' .:;,—–-');
        $letters = preg_replace('/[^\p{L}]/u', '', $t);
        if ($letters !== '' && mb_strtoupper($letters) === $letters) {
            $small = ['a', 'an', 'and', 'as', 'at', 'au', 'by', 'de', 'du', 'for', 'from', 'in', 'into', 'la', 'le', 'of', 'on', 'or', 'the', 'to', 'with', 'à'];
            $words = explode(' ', mb_strtolower($t));
            foreach ($words as $i => $w) {
                $words[$i] = $i > 0 && in_array($w, $small, true) ? $w : mb_convert_case($w, MB_CASE_TITLE);
            }
            $t = implode(' ', $words);
            // Roman numerals of numbered variants stay upper case ("Baked Sardines--IV").
            $t = (string) preg_replace_callback('/(?<![\p{L}])([ivxlc]{1,6})(?![\p{L}])/iu',
                fn ($m) => preg_match('/^(?=[ivxlc])m{0,3}(c[md]|d?c{0,3})(x[cl]|l?x{0,3})(i[xv]|v?i{0,3})$/i', $m[1]) && ! in_array(mb_strtolower($m[1]), ['i', 'l', 'c', 'cc', 'lil', 'civil', 'vic'], true)
                    ? mb_strtoupper($m[1]) : $m[1], $t);
        }

        return mb_substr($t === '' ? $heading : $t, 0, 255);
    }

    /** Edition year stated in the front matter (machine-read; null when implausible). */
    public static function editionYear(array $book): ?int
    {
        $y = (int) ($book['e0c']['fm_year_max'] ?? 0);

        return $y >= self::YEAR_MIN && $y <= self::YEAR_MAX ? $y : null;
    }

    /** @return array{name: ?string, life: ?string, death: ?int} */
    public static function author(array $book): array
    {
        $cat = (string) ($book['catalog']['Authors'] ?? '');
        $first = trim(explode(';', $cat)[0]);
        $life = preg_match('/(-?\d{3,4}\??\s*-\s*\d{0,4}|active [0-9-]+)\s*$/', $first, $m) ? trim($m[1]) : null;
        $name = $book['pg_header']['author'] ?? null;
        if (! $name && $first !== '') {
            $plain = trim((string) preg_replace('/\[[^\]]*\]|,?\s*(-?\d{3,4}\??\s*-\s*\d{0,4}|active [0-9-]+)\s*$/', '', $first), ' ,');
            $p = array_map('trim', explode(',', $plain));
            $name = count($p) >= 2 ? trim(preg_replace('/\s*\(.*\)$/', '', $p[1]).' '.$p[0]) : $plain;
        }
        $name = $name ? trim((string) preg_replace('/^active [0-9-]+\s*/', '', $name)) : null;
        $death = isset($book['e0c']['death_max']) ? (int) $book['e0c']['death_max'] : null;

        return ['name' => $name ?: null, 'life' => $life, 'death' => $death];
    }

    public static function culture(array $book): ?string
    {
        $s = mb_strtolower((string) ($book['catalog']['Subjects'] ?? ''));

        return match (true) {
            str_contains($s, 'italian') => 'italian',
            str_contains($s, 'american') => 'american',
            str_contains($s, 'english'), str_contains($s, 'british') => 'british',
            default => null,
        };
    }

    public static function slug(array $row): string
    {
        $base = Str::limit(Str::slug(self::cleanTitle((string) $row['title_original'])), 180, '') ?: 'recipe';

        return $base.'-'.substr((string) $row['span_sha256'], 0, 8);
    }

    /**
     * The row exactly as the import writes it (JSON columns as arrays).
     */
    public static function values(array $row, array $book, int $batchId): array
    {
        [$ing, $steps] = self::parts($row);
        $body = trim(self::stripIllustrations((string) $row['span_text']));
        $year = self::editionYear($book);
        $a = self::author($book);
        $pg = (string) $row['pg_id'];

        return [
            'batch_id' => $batchId,
            'origin_type' => ArchiveRecipe::ORIGIN_GUTENBERG,
            'collection' => self::COLLECTION,
            'culture' => self::culture($book),
            'collection_name' => 'Historic cookbooks',
            'source_slug' => self::slug($row),
            'source_locator' => (string) $row['key'],
            'md_path' => 'txt/pg'.$pg.'.txt',
            'jsonl_line' => (int) $row['line_from'],
            'record_sha256' => (string) $row['span_sha256'],
            'content_sha256' => CatalogRecord::contentHash($ing, $steps, $body),
            'title' => self::cleanTitle((string) $row['title_original']),
            'title_original' => mb_substr(trim((string) $row['title_original']), 0, 255),
            'quality_flags' => array_values(array_merge(['r4_'.$row['status']], (array) ($row['review_flags'] ?? []))),
            'needs_review' => $row['status'] === 'review',
            'body_markdown' => $body,
            'ingredients' => $ing,
            'directions' => $steps,
            'source_author' => $a['name'],
            'source_title' => mb_substr((string) ($book['catalog']['Title'] ?? $book['pg_header']['title'] ?? 'Unknown book'), 0, 255),
            'source_year' => $year !== null ? (string) $year : 'n.d.',
            'source_year_num' => $year,
            'source_url' => 'https://www.gutenberg.org/ebooks/'.$pg,
            'license_claimed' => 'Public domain in the USA (published before 1931)',
            'rights_group' => self::RIGHTS_GROUP,
            'rights_basis_us' => 'Published before 1931'.($year ? " (edition year {$year} in the book)" : ''),
            'rights_basis_eu' => $a['death'] !== null && $a['death'] <= 1955
                ? "Author died {$a['death']} (life + 70 years expired)" : 'Author death year not established',
            'text_layer' => 'plain-text transcription of the printed book; licence header and footer not copied',
            'editor_credit' => 'volunteer transcription of the printed book',
            'status' => 'draft',
            'content_policy' => CatalogRecord::FULL_TEXT,
            'exclusion_reason' => null,
        ];
    }

    /** Values of ArchiveRecipe::INTEGRITY_COLUMNS, in that order. */
    public static function integrityValues(array $row, array $book): array
    {
        $v = self::values($row, $book, 0);

        return array_map(fn (string $c) => $v[$c], ArchiveRecipe::INTEGRITY_COLUMNS);
    }
}
