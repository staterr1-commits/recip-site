<?php

namespace App\Console\Commands;

use App\Models\ArchiveImportBatch;
use App\Models\ArchiveRecipe;
use App\Support\Archive\ArchiveZipReader;
use App\Support\Archive\CatalogRecord;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Imports the whole open-recipe-archive into archive_recipes as drafts.
 *
 * - Records already imported by the pilot keep every original column; only
 *   the new catalog columns (culture, tags, year, content hash, policy) are
 *   filled in.
 * - New records are inserted as drafts with needs_review = true. Records of
 *   metadata-only sources (rights group 3) are stored without text.
 * - Pilot "skip" decisions (non-food, exact duplicates) are imported too,
 *   with exclusion_reason set, so the catalog accounts for every record.
 * - Duplicates are marked by content hash; nothing is merged or deleted.
 * - Nothing is published and nothing is invented: titles, authors and years
 *   are copied from the archive as they are.
 */
class ArchiveCatalogImport extends Command
{
    public const CONFIRM_WORD = 'IMPORT-CATALOG-DRAFTS';

    protected $signature = 'macfood:archive-catalog-import
        {zip : Path to open-recipe-archive.zip (opened read-only)}
        {--dry-run : Read and validate everything, write nothing}
        {--confirm= : Must equal '.self::CONFIRM_WORD.' for a real import}
        {--chunk=500 : Rows per insert}';

    protected $description = 'Import every open-recipe-archive record into the catalog as a non-public draft';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && $this->option('confirm') !== self::CONFIRM_WORD) {
            $this->error('Refused: a real import needs --confirm='.self::CONFIRM_WORD.' (or use --dry-run).');

            return self::FAILURE;
        }

        $config = config('archive_catalog');
        $reader = new ArchiveZipReader($this->argument('zip'));
        $hashBefore = $reader->sha256();
        if (! hash_equals((string) $config['expected_sha256'], $hashBefore)) {
            $this->error("Refused: archive sha256 {$hashBefore} is not the audited archive.");

            return self::FAILURE;
        }

        $decisions = [];
        try {
            $decisions = ArchivePilotImport::loadDecisions(config('archive_pilot'), $hashBefore);
        } catch (\RuntimeException $e) {
            $this->error('Refused: '.$e->getMessage());

            return self::FAILURE;
        }

        $existing = DB::table('archive_recipes')->get(['collection', 'source_slug', 'record_sha256'])
            ->mapWithKeys(fn ($r) => [$r->collection.'/'.$r->source_slug => $r->record_sha256]);

        $new = [];
        $updates = [];
        $problems = [];
        $stats = ['total' => 0, 'existing' => 0, 'new' => 0, 'metadata_only' => 0, 'excluded' => [], 'groups' => [], 'unknown_source' => 0];

        foreach ($reader->records() as $rec) {
            $stats['total']++;
            $row = CatalogRecord::fromArchive($rec, $config, $decisions[$rec['collection'].'/'.($rec['data']['slug'] ?? '')] ?? null);
            if ($row['problem'] !== null) {
                $problems[] = $row['problem'];

                continue;
            }
            $key = $rec['collection'].'/'.$row['values']['source_slug'];
            $group = $row['values']['rights_group'];
            $stats['groups'][$group] = ($stats['groups'][$group] ?? 0) + 1;
            if ($row['values']['content_policy'] === CatalogRecord::METADATA_ONLY) {
                $stats['metadata_only']++;
            }
            if ($row['values']['exclusion_reason'] !== null) {
                $stats['excluded'][$row['values']['exclusion_reason']] = ($stats['excluded'][$row['values']['exclusion_reason']] ?? 0) + 1;
            }

            if (isset($existing[$key])) {
                if ($existing[$key] !== $rec['sha256']) {
                    $problems[] = "{$key}: stored record differs from the archive (record_sha256)";

                    continue;
                }
                $stats['existing']++;
                $updates[$key] = array_intersect_key($row['values'], array_flip(CatalogRecord::CATALOG_COLUMNS));

                continue;
            }
            $stats['new']++;
            $new[$key] = $row['values'];
        }
        $hashAfter = $reader->sha256();

        if ($stats['total'] !== (int) $config['expected_total']) {
            $problems[] = "archive has {$stats['total']} records, expected {$config['expected_total']}";
        }
        if ($hashBefore !== $hashAfter) {
            $problems[] = 'archive file changed while reading';
        }

        $this->table(['', 'Records'], [
            ['Read', $stats['total']],
            ['Already in catalog (pilot): catalog columns filled', $stats['existing']],
            ['New drafts', $stats['new']],
            ['Metadata only (no text stored)', $stats['metadata_only']],
            ...collect($stats['groups'])->sortKeys()->map(fn ($n, $g) => ["Audit rights group {$g}", $n])->values()->all(),
            ...collect($stats['excluded'])->map(fn ($n, $r) => ["Excluded: {$r}", $n])->values()->all(),
        ]);
        $this->line('Validation problems: '.count($problems));
        foreach (array_slice($problems, 0, 20) as $p) {
            $this->line("  - {$p}");
        }
        if ($problems !== []) {
            $this->error('Nothing written.');

            return self::FAILURE;
        }
        if ($dryRun) {
            $this->info('DRY RUN: nothing was written to the database.');

            return self::SUCCESS;
        }

        $chunk = max(1, (int) $this->option('chunk'));
        $batch = DB::transaction(function () use ($new, $updates, $stats, $config, $hashBefore, $chunk) {
            $batch = ArchiveImportBatch::create([
                'archive_sha256' => $hashBefore,
                'source_repository' => $config['source_repository'],
                'source_commit' => $config['source_commit'],
                'selection_version' => $config['selection_version'],
                'status' => ArchiveImportBatch::STATUS_RUNNING,
                'records_read' => $stats['total'],
                'records_excluded' => array_sum($stats['excluded']),
                'records_deferred' => 0,
                'started_at' => now(),
            ]);

            $now = now();
            foreach (array_chunk($new, $chunk) as $rows) {
                DB::table('archive_recipes')->insert(array_map(
                    fn (array $r) => CatalogRecord::forInsert($r) + ['batch_id' => $batch->id, 'created_at' => $now, 'updated_at' => $now],
                    $rows
                ));
            }
            foreach ($updates as $key => $values) {
                [$collection, $slug] = explode('/', $key, 2);
                DB::table('archive_recipes')->where('collection', $collection)->where('source_slug', $slug)
                    ->update(CatalogRecord::forInsert($values) + ['updated_at' => $now]);
            }

            self::linkDuplicates();

            $batch->update([
                'status' => ArchiveImportBatch::STATUS_COMPLETED,
                'records_imported' => count($new),
                'finished_at' => now(),
            ]);

            return $batch;
        });

        $this->info("Batch #{$batch->id}: {$batch->records_imported} new drafts, ".count($updates).' pilot records completed. archive_recipes rows: '.ArchiveRecipe::query()->count());

        return self::SUCCESS;
    }

    /**
     * Points every record at the first record (lowest id) with the same
     * content hash. Records already excluded keep their reason; others with
     * an earlier twin are excluded as exact duplicates.
     */
    public static function linkDuplicates(): void
    {
        $firsts = DB::table('archive_recipes')
            ->whereNotNull('content_sha256')
            ->groupBy('content_sha256')
            ->havingRaw('count(*) > 1')
            ->selectRaw('content_sha256, min(id) as first_id')
            ->get();

        foreach ($firsts as $group) {
            DB::table('archive_recipes')
                ->where('content_sha256', $group->content_sha256)
                ->where('id', '<>', $group->first_id)
                ->update(['duplicate_of_id' => $group->first_id]);
            DB::table('archive_recipes')
                ->where('content_sha256', $group->content_sha256)
                ->where('id', '<>', $group->first_id)
                ->whereNull('exclusion_reason')
                ->update(['exclusion_reason' => CatalogRecord::EXCLUDED_DUPLICATE]);
        }
    }
}
