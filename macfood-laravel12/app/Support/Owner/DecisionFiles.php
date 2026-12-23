<?php

namespace App\Support\Owner;

use App\Content\Wave\WaveSelector;
use App\Models\ArchiveRecipe;
use App\Support\Archive\CatalogRecord;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The owner's decision files: one row per book (rights) and the demo list.
 * Generated with the decision columns EMPTY: nothing here decides anything.
 * The owner fills DECISION, DECIDED_BY and DECIDED_AT; owner:apply-decisions
 * applies only the rows that carry all three.
 */
final class DecisionFiles
{
    public const COLUMNS = [
        'book_key', 'kind', 'collection', 'source_title', 'author', 'author_life', 'author_death_year', 'edition_year',
        'records_in_catalog', 'records_full_text', 'us_basis_proposed', 'eu_basis_proposed', 'open_question', 'profile_proposed',
        'DECISION', 'DECIDED_BY', 'DECIDED_AT', 'OWNER_NOTE',
    ];

    /** @return list<array<string, string>> */
    public static function bookRows(): array
    {
        $facts = (array) config('owner_decisions.archive_books');
        $rows = [];
        $q = DB::table('archive_recipes')->whereIn('rights_group', WaveSelector::rightsGroups())
            ->selectRaw('collection, source_title, origin_type, min(source_year) as year, max(source_author) as author, max(rights_basis_us) as us, max(rights_basis_eu) as eu,
                count(*) as n, sum(case when content_policy = ? and exclusion_reason is null and duplicate_of_id is null then 1 else 0 end) as full_text', [CatalogRecord::FULL_TEXT])
            ->groupBy('collection', 'source_title', 'origin_type')->orderBy('origin_type')->orderByDesc('n');
        foreach ($q->get() as $b) {
            $gut = $b->origin_type === ArchiveRecipe::ORIGIN_GUTENBERG;
            [$author, $life, $death] = $gut ? self::gutenbergAuthor($b) : ($facts[$b->source_title] ?? [$b->author ?? 'unknown', 'not found', null]);
            $open = [];
            if ($death === null) {
                $open[] = 'author death year not established (EU: anonymous works 70 years from publication; otherwise life + 70)';
            } elseif ($death > 1955) {
                $open[] = "author died {$death}: not free in the EU";
            }
            if ($gut && ! preg_match('/^\d{4}$/', (string) $b->year)) {
                $open[] = 'edition year not read from the book';
            }
            if (! $gut && $b->source_title === 'The Whitehouse Cookbook') {
                $open[] = 'co-author Hugo Ziemann: death year not found (risk low, 1887)';
            }
            $rows[] = [
                'book_key' => $b->collection.'|'.$b->source_title,
                'kind' => $gut ? 'project-gutenberg' : 'open-recipe-archive (category A)',
                'collection' => (string) $b->collection,
                'source_title' => (string) $b->source_title,
                'author' => (string) $author,
                'author_life' => (string) $life,
                'author_death_year' => $death === null ? '' : (string) $death,
                'edition_year' => (string) $b->year,
                'records_in_catalog' => (string) $b->n,
                'records_full_text' => (string) $b->full_text,
                'us_basis_proposed' => (string) $b->us,
                'eu_basis_proposed' => $gut ? (string) $b->eu : (string) $b->eu.($death ? " (author died {$death})" : ''),
                'open_question' => implode('; ', $open),
                'profile_proposed' => (string) config('owner_decisions.profile_proposed'),
                'DECISION' => '', 'DECIDED_BY' => '', 'DECIDED_AT' => '', 'OWNER_NOTE' => '',
            ];
        }

        return $rows;
    }

    /**
     * Rows for second-queue books (rights group 2) of the given audit
     * categories (config/second_queue.php), with every decision field empty.
     *
     * @param  list<string>  $categories
     * @return list<array<string, string>>
     */
    public static function secondQueueRows(array $categories, string $basisNote = ''): array
    {
        $books = array_filter((array) config('second_queue'), fn ($b) => in_array($b['category'], $categories, true));
        $rows = [];
        $q = DB::table('archive_recipes')->where('rights_group', 2)->whereIn('source_title', array_keys($books))
            ->selectRaw('collection, source_title, count(*) as n, sum(case when content_policy = ? and exclusion_reason is null and duplicate_of_id is null then 1 else 0 end) as full_text', [CatalogRecord::FULL_TEXT])
            ->groupBy('collection', 'source_title')->orderByDesc('n');
        foreach ($q->get() as $b) {
            $f = $books[$b->source_title];
            $year = (string) $f['year'];
            $anonymous = $f['category'] === 'B' || in_array(trim((string) $f['author']), ['—', '-', ''], true);
            $open = [];
            if ($f['category'] === 'B') {
                $open[] = 'anonymity or collective authorship confirmed by catalogues; title page not checked here';
                if ((int) $year >= 1901) {
                    $open[] = "published {$year}: not a 19th-century edition";
                }
            }
            $rows[] = [
                'book_key' => $b->collection.'|'.$b->source_title,
                'kind' => 'open-recipe-archive (category '.$f['category'].')',
                'collection' => (string) $b->collection,
                'source_title' => (string) $b->source_title,
                'author' => in_array(trim((string) $f['author']), ['—', '-', ''], true) ? 'anonymous' : (string) $f['author'].($f['category'] === 'B' ? ' (collective)' : ''),
                'author_life' => '',
                'author_death_year' => '',
                'edition_year' => $year,
                'records_in_catalog' => (string) $b->n,
                'records_full_text' => (string) $b->full_text,
                'us_basis_proposed' => "Published {$year}, before 1931: public domain in the USA",
                'eu_basis_proposed' => $anonymous
                    ? 'Anonymous or collective work published '.$year.': free 70 years after publication ('.((int) $year + 70).')'
                    : 'Author death year not established (life + 70 not shown)',
                'open_question' => trim(implode('; ', $open).($basisNote !== '' ? '; owner basis to confirm: '.$basisNote : ''), '; '),
                'profile_proposed' => (string) config('owner_decisions.profile_proposed'),
                'DECISION' => '', 'DECIDED_BY' => '', 'DECIDED_AT' => '', 'OWNER_NOTE' => '',
            ];
        }

        return $rows;
    }

    /** @return array{0: string, 1: string, 2: ?int} */
    private static function gutenbergAuthor(object $b): array
    {
        $death = preg_match('/Author died (\d{4})/', (string) $b->eu, $m) ? (int) $m[1] : null;

        return [(string) ($b->author ?? 'unknown'), $death ? "†{$death}" : 'not found', $death];
    }

    public static function writeCsv(string $path, array $rows): void
    {
        $fh = fopen($path, 'wb');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, self::COLUMNS, ',', '"', '');
        foreach ($rows as $r) {
            fputcsv($fh, array_map(fn ($c) => $r[$c], self::COLUMNS), ',', '"', '');
        }
        fclose($fh);
    }

    /** @return list<array<string, string>> */
    public static function readCsv(string $path): array
    {
        $raw = (string) file_get_contents($path);
        $raw = str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw;
        $fh = fopen('php://memory', 'w+b');
        fwrite($fh, $raw);
        rewind($fh);
        $head = fgetcsv($fh, null, ',', '"', '');
        if ($head !== self::COLUMNS) {
            throw new RuntimeException('The book decision file does not have the expected columns.');
        }
        $rows = [];
        while (($r = fgetcsv($fh, null, ',', '"', '')) !== false) {
            if ($r === [null] || $r === ['']) {
                continue;
            }
            if (count($r) !== count(self::COLUMNS)) {
                throw new RuntimeException('Row '.(count($rows) + 2).' has '.count($r).' columns, expected '.count(self::COLUMNS).'.');
            }
            $rows[] = array_combine(self::COLUMNS, array_map(fn ($x) => trim((string) $x), $r));
        }
        fclose($fh);

        return $rows;
    }

    /** The demo list proposal with the approval fields empty. */
    public static function demoTemplate(array $proposal): array
    {
        return [
            'format' => $proposal['format'] ?? null,
            'reason' => 'DEC-02 demonstration records: never to be published. Fill approved_by and approved_at to approve this list.',
            'approved_by' => '',
            'approved_at' => '',
            'decision_ref' => $proposal['decision_ref'] ?? null,
            'entries' => array_values((array) ($proposal['entries'] ?? [])),
        ];
    }
}
