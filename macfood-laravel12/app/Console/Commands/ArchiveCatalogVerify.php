<?php

namespace App\Console\Commands;

use App\Support\Archive\ArchiveZipReader;
use App\Support\Archive\CatalogRecord;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only: compares every catalog record with the archive, field by field.
 * Full-text records must keep the archive text verbatim; metadata-only
 * records must hold no text at all. Every archive record must be present
 * exactly once and no record may be public.
 */
class ArchiveCatalogVerify extends Command
{
    protected $signature = 'macfood:archive-catalog-verify {zip : Path to open-recipe-archive.zip}';

    protected $description = 'Verify the full catalog against the archive (read-only)';

    public function handle(): int
    {
        $config = config('archive_catalog');
        $reader = new ArchiveZipReader($this->argument('zip'));
        if (! hash_equals((string) $config['expected_sha256'], $reader->sha256())) {
            $this->error('Not the audited archive.');

            return self::FAILURE;
        }

        $rows = DB::table('archive_recipes')->get([
            'id', 'collection', 'source_slug', 'record_sha256', 'title_original', 'body_markdown', 'ingredients', 'directions',
            'source_author', 'source_title', 'source_year', 'source_url', 'license_claimed', 'content_policy', 'status', 'rights_group', 'culture',
        ])->keyBy(fn ($r) => $r->collection.'/'.$r->source_slug);

        $problems = [];
        $checked = 0;
        foreach ($reader->records() as $rec) {
            $d = $rec['data'];
            $key = $rec['collection'].'/'.$d['slug'];
            $row = $rows->pull($key);
            if ($row === null) {
                $problems[] = "{$key}: missing from catalog";

                continue;
            }
            $checked++;
            $group = $config['sources'][$rec['collection'].'|'.$d['source_title']]['group'] ?? null;
            $metadataOnly = in_array($group, $config['metadata_only_groups'], true);
            $parsed = ArchiveZipReader::parseBody($d['body']);
            $expect = [
                'record_sha256' => $rec['sha256'],
                'title_original' => $d['title'],
                'source_author' => ($d['author'] ?? '') !== '' ? $d['author'] : null,
                'source_title' => $d['source_title'],
                'source_year' => (string) $d['source_year'],
                'source_url' => $d['source_url'],
                'license_claimed' => $d['license'],
                'rights_group' => $group,
                'culture' => $d['culture'] ?? null,
                'content_policy' => $metadataOnly ? CatalogRecord::METADATA_ONLY : CatalogRecord::FULL_TEXT,
                'body_markdown' => $metadataOnly ? null : $d['body'],
                'ingredients' => $metadataOnly ? null : $parsed['ingredients'],
                'directions' => $metadataOnly ? null : $parsed['directions'],
            ];
            foreach ($expect as $column => $value) {
                $actual = $row->{$column};
                if (in_array($column, ['ingredients', 'directions'], true) && $actual !== null) {
                    $actual = json_decode($actual, true);
                }
                if ($column === 'rights_group') {
                    $actual = (int) $actual;
                }
                if ($actual !== $value) {
                    $problems[] = "{$key}: {$column} differs";
                }
            }
            if ($row->status === 'published') {
                $problems[] = "{$key}: published";
            }
        }
        foreach ($rows->keys() as $extra) {
            $problems[] = "{$extra}: in catalog but not in the archive";
        }

        $this->line("Archive records checked: {$checked}; expected {$config['expected_total']}");
        $this->line('Problems: '.count($problems));
        foreach (array_slice($problems, 0, 30) as $p) {
            $this->line("  - {$p}");
        }

        return $problems === [] && $checked === (int) $config['expected_total'] ? self::SUCCESS : self::FAILURE;
    }
}
