<?php

namespace App\Seo\Search;

use App\Models\SeoSearchPerformance as P;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use ZipArchive;

/**
 * Reads a performance export of Google Search Console (Performance → Export
 * → CSV: a .zip with Queries.csv and Pages.csv, or one of those files) or of
 * Bing Webmaster Tools (Keywords / Pages CSV) into seo_search_performance.
 *
 * No API, no key, no account data on the server: the owner downloads the
 * export and runs `php artisan seo:search:import <file> --from= --to=`.
 * Re-importing the same period replaces its rows (upsert).
 */
final class SearchExportImporter
{
    private const ITEM_HEADERS = [
        P::DIMENSION_QUERY => ['top queries', 'queries', 'query', 'keyword', 'keywords', 'search query'],
        P::DIMENSION_PAGE => ['top pages', 'pages', 'page', 'url', 'landing page'],
    ];

    /**
     * @return array{rows: int, by_dimension: array<string, int>, skipped: int, files: list<string>}
     */
    public function import(string $path, string $source, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException("No such file: {$path}");
        }
        if (! in_array($source, ['gsc', 'bing'], true)) {
            throw new InvalidArgumentException('Source must be gsc or bing.');
        }
        if ($to->lessThan($from)) {
            throw new InvalidArgumentException('--to is before --from.');
        }

        $csvs = [];
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'zip') {
            $zip = new ZipArchive;
            if ($zip->open($path) !== true) {
                throw new InvalidArgumentException('Not a readable zip file.');
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (preg_match('/(^|\/)(queries|pages)\.csv$/i', $name) === 1) {
                    $csvs[$name] = (string) $zip->getFromIndex($i);
                }
            }
            $zip->close();
        } else {
            $csvs[basename($path)] = (string) file_get_contents($path);
        }
        if ($csvs === []) {
            throw new InvalidArgumentException('The export has no Queries.csv or Pages.csv.');
        }

        $stats = ['rows' => 0, 'by_dimension' => [], 'skipped' => 0, 'files' => array_keys($csvs)];
        $now = now();
        foreach ($csvs as $name => $content) {
            [$dimension, $rows, $skipped] = self::parse($content);
            $stats['skipped'] += $skipped;
            $records = array_map(fn (array $r) => [
                'source' => $source, 'dimension' => $dimension,
                'item' => mb_substr($r['item'], 0, 512), 'item_hash' => hash('sha256', $r['item']),
                'clicks' => $r['clicks'], 'impressions' => $r['impressions'], 'ctr' => $r['ctr'], 'position' => $r['position'],
                'period_start' => $from->toDateString(), 'period_end' => $to->toDateString(),
                'import_file' => mb_substr(basename($path).($name !== basename($path) ? ':'.$name : ''), 0, 255), 'imported_at' => $now,
            ], $rows);
            DB::transaction(function () use ($records) {
                foreach (array_chunk($records, 500) as $chunk) {
                    P::query()->upsert($chunk, ['source', 'dimension', 'period_start', 'period_end', 'item_hash'],
                        ['item', 'clicks', 'impressions', 'ctr', 'position', 'import_file', 'imported_at']);
                }
            });
            $stats['rows'] += count($records);
            $stats['by_dimension'][$dimension] = ($stats['by_dimension'][$dimension] ?? 0) + count($records);
        }

        return $stats;
    }

    /**
     * @return array{0: string, 1: list<array{item: string, clicks: int, impressions: int, ctr: ?float, position: ?float}>, 2: int}
     */
    public static function parse(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        $lines = preg_split('/\r\n|\n|\r/', trim($content)) ?: [];
        if ($lines === [] || $lines[0] === '') {
            throw new InvalidArgumentException('Empty CSV.');
        }
        $header = array_map(fn ($h) => mb_strtolower(trim((string) $h)), str_getcsv(array_shift($lines)));
        $dimension = null;
        foreach (self::ITEM_HEADERS as $dim => $names) {
            if (in_array($header[0] ?? '', $names, true)) {
                $dimension = $dim;
            }
        }
        $col = fn (string $name) => array_search($name, $header, true);
        [$clicks, $impressions, $ctr, $position] = [$col('clicks'), $col('impressions'), $col('ctr'), $col('position')];
        if ($dimension === null || $clicks === false || $impressions === false) {
            throw new InvalidArgumentException('Unrecognised columns: expected "Top queries"/"Top pages" (or Query/Page/Keyword), Clicks, Impressions, CTR, Position.');
        }

        $rows = [];
        $skipped = 0;
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line);
            $item = trim((string) ($cells[0] ?? ''));
            if ($item === '') {
                $skipped++;

                continue;
            }
            $rows[] = [
                'item' => $item,
                'clicks' => (int) self::number($cells[$clicks] ?? '0'),
                'impressions' => (int) self::number($cells[$impressions] ?? '0'),
                'ctr' => $ctr === false ? null : self::ratio($cells[$ctr] ?? ''),
                'position' => $position === false ? null : self::number($cells[$position] ?? ''),
            ];
        }

        return [$dimension, $rows, $skipped];
    }

    private static function number(string $v): ?float
    {
        $v = trim(str_replace([',', ' ', "\u{00A0}"], ['', '', ''], $v));

        return is_numeric($v) ? (float) $v : null;
    }

    /** "3.5%" → 0.035; 0.035 stays. */
    private static function ratio(string $v): ?float
    {
        $v = trim($v);
        if (str_ends_with($v, '%')) {
            $n = self::number(rtrim($v, '%'));

            return $n === null ? null : round($n / 100, 4);
        }
        $n = self::number($v);

        return $n === null ? null : round($n > 1 ? $n / 100 : $n, 4);
    }
}
