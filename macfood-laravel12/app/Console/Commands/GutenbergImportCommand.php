<?php

namespace App\Console\Commands;

use App\Models\ArchiveImportBatch;
use App\Models\ArchiveRecipe;
use App\Support\Archive\CatalogRecord;
use App\Support\Gutenberg\GutenbergRecord;
use App\Support\Gutenberg\GutenbergSource;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Imports the recipes of the frozen Project Gutenberg books into the catalog
 * (collection historic-cookbooks, rights group 4) as non-public drafts.
 *
 * Only candidates that R4 accepted or sent to review, that have at least two
 * ingredients and one step, whose span is byte for byte in the frozen book
 * and does not mention Gutenberg. R4 "review" candidates keep needs_review =
 * true. Nothing is published; one transaction; refused when the collection
 * already has records (no second import, nothing overwritten).
 */
class GutenbergImportCommand extends Command
{
    public const CONFIRM_WORD = 'IMPORT-GUTENBERG-DRAFTS';

    public const SELECTION_VERSION = 'historic-cookbooks-v1';

    protected $signature = 'content:gutenberg-import
        {books : Directory of the frozen book files (pg<ID>.txt)}
        {--manifest= : MANIFEST.json of the frozen books}
        {--decisions= : decisions.jsonl (R3 spans, R4 verdicts)}
        {--tar-sha256= : SHA-256 of the frozen tar the books came from (recorded with the batch)}
        {--dry-run : Read and check everything, write nothing}
        {--confirm= : Must equal '.self::CONFIRM_WORD.' for a real import}
        {--json= : Write the report as JSON to this path}';

    protected $description = 'Import Project Gutenberg recipes into the catalog as non-public drafts (rights group 4)';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        if (! $dry && $this->option('confirm') !== self::CONFIRM_WORD) {
            $this->error('Refused: a real import needs --confirm='.self::CONFIRM_WORD.' (or use --dry-run).');

            return self::FAILURE;
        }
        $database = (string) config('database.connections.'.config('database.default').'.database');
        if (in_array(basename($database), (array) config('content_pipeline.forbidden_databases'), true)) {
            $this->error("Refused: database \"{$database}\" is on the forbidden list.");

            return self::FAILURE;
        }
        $tar = (string) $this->option('tar-sha256');
        if (! preg_match('/^[0-9a-f]{64}$/', $tar)) {
            $this->error('Refused: --tar-sha256 must be the 64-character SHA-256 of the frozen tar.');

            return self::FAILURE;
        }
        if (ArchiveRecipe::query()->where('collection', GutenbergRecord::COLLECTION)->exists()) {
            $this->error('Refused: collection '.GutenbergRecord::COLLECTION.' already has records (nothing overwritten).');

            return self::FAILURE;
        }

        try {
            $src = GutenbergSource::open((string) $this->argument('books'), (string) $this->option('manifest'), (string) $this->option('decisions'));
            $rows = [];
            $refused = [];
            $books = [];
            $slugs = [];
            $read = 0;
            foreach ($src->candidates() as [$row, $book, $lines]) {
                $read++;
                $why = GutenbergRecord::refusal($row, $lines);
                if ($why === null && isset($slugs[$slug = GutenbergRecord::slug($row)])) {
                    $why = 'slug_repeated';
                }
                if ($why !== null) {
                    $refused[$why] = ($refused[$why] ?? 0) + 1;

                    continue;
                }
                $slugs[$slug] = true;
                $rows[] = GutenbergRecord::values($row, $book, 0);
                $b = &$books[(string) $row['pg_id']];
                $b ??= ['pg_id' => (string) $row['pg_id'], 'title' => $rows[array_key_last($rows)]['source_title'],
                    'author' => $rows[array_key_last($rows)]['source_author'], 'year' => $rows[array_key_last($rows)]['source_year'],
                    'records' => 0, 'needs_review' => 0];
                $b['records']++;
                $b['needs_review'] += $rows[array_key_last($rows)]['needs_review'] ? 1 : 0;
                unset($b);
            }
        } catch (Throwable $e) {
            $this->error('Refused, nothing written: '.$e->getMessage());

            return self::FAILURE;
        }

        $report = ['dry_run' => $dry, 'read' => $read, 'imported' => count($rows), 'refused' => $refused, 'books' => array_values($books),
            'manifest_sha256' => $src->manifestSha(), 'decisions_sha256' => $src->decisionsSha(), 'tar_sha256' => $tar, 'batch_id' => null];

        if (! $dry) {
            DB::transaction(function () use (&$report, $rows, $tar, $src, $read, $refused) {
                $batch = ArchiveImportBatch::create([
                    'archive_sha256' => $tar,
                    'source_repository' => 'gutenberg.org (frozen GB52)',
                    'source_commit' => substr($src->fingerprint(), 0, 64),
                    'selection_version' => self::SELECTION_VERSION,
                    'status' => 'running',
                    'records_read' => $read,
                    'records_excluded' => array_sum($refused),
                    'started_at' => now(),
                ]);
                $now = now();
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('archive_recipes')->insert(array_map(fn ($v) => CatalogRecord::forInsert(array_merge($v, [
                        'batch_id' => $batch->id, 'created_at' => $now, 'updated_at' => $now,
                    ])), $chunk));
                }
                $batch->forceFill(['status' => 'completed', 'records_imported' => count($rows), 'finished_at' => now()])->save();
                $report['batch_id'] = $batch->id;
            });
        }

        $this->table(['Read', 'Imported', 'Books', 'Of which needs review'], [[$read, count($rows), count($books), array_sum(array_column($books, 'needs_review'))]]);
        $this->table(['Refused', 'Count'], array_map(fn ($k, $v) => [$k, $v], array_keys($refused), $refused));
        if ($path = $this->option('json')) {
            file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        }
        $this->info($dry ? 'Dry run: nothing written.' : "Imported as drafts in batch {$report['batch_id']}. Next: integrity:check gutenberg … --write");

        return self::SUCCESS;
    }
}
