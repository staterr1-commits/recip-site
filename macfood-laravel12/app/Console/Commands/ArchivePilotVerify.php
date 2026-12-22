<?php

namespace App\Console\Commands;

use App\Models\ArchiveImportBatch;
use App\Models\ArchiveRecipe;
use App\Support\Archive\ArchiveZipReader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class ArchivePilotVerify extends Command
{
    protected $signature = 'macfood:archive-pilot-verify
        {zip : Path to open-recipe-archive.zip (opened read-only)}
        {--pre-import : Check the state before an import: tables exist and are empty}';

    protected $description = 'Compare archive_recipes field by field with the archive (read-only)';

    public function handle(): int
    {
        $config = config('archive_pilot');
        $reader = new ArchiveZipReader($this->argument('zip'));
        $hashBefore = $reader->sha256();
        $failures = [];

        foreach (['archive_import_batches', 'archive_recipes'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->error("Table {$table} does not exist.");

                return self::FAILURE;
            }
        }

        if ($config['expected_sha256'] && ! hash_equals($config['expected_sha256'], $hashBefore)) {
            $failures[] = "archive sha256 {$hashBefore} is not the audited archive";
        }

        try {
            $decisions = ArchivePilotImport::loadDecisions($config, $hashBefore);
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $reviewFlags = $config['review_flags'] ?? [];
        $decisionCounts = ['import' => 0, 'skip' => 0];
        $skippedInDb = 0;
        $titleChanged = 0;

        $counts = ['total' => 0, ArchiveZipReader::IMPORT => 0, ArchiveZipReader::EXCLUDED => 0, ArchiveZipReader::DEFERRED => 0];
        $matched = 0;
        $missing = 0;
        $mismatched = 0;
        $expectedKeys = [];
        $preImport = (bool) $this->option('pre-import');

        foreach ($reader->records() as $rec) {
            $d = $rec['data'];
            $counts['total']++;
            $decision = ArchiveZipReader::classify($config, $rec['collection'], (string) ($d['source_title'] ?? ''));
            $counts[$decision]++;
            if ($decision !== ArchiveZipReader::IMPORT) {
                continue;
            }

            $ruling = $decisions[$rec['collection'].'/'.$d['slug']] ?? null;
            if ($ruling === null || $ruling['record_sha256'] !== $rec['sha256']) {
                $failures[] = "{$rec['collection']}/{$d['slug']}: no matching decision";

                continue;
            }
            $decisionCounts[$ruling['decision']] = ($decisionCounts[$ruling['decision']] ?? 0) + 1;
            if ($preImport) {
                continue;
            }

            $row = ArchiveRecipe::query()->where('collection', $rec['collection'])->where('source_slug', $d['slug'])->first();
            if ($ruling['decision'] === 'skip') {
                // The full catalog keeps skipped records too, marked with an
                // exclusion reason; only an unmarked one is a pilot failure.
                $skippedInDb += ($row && $row->exclusion_reason === null) ? 1 : 0;

                continue;
            }
            $expectedKeys[$rec['collection'].'|'.$d['slug']] = true;
            if (! $row) {
                $missing++;

                continue;
            }

            $parsed = ArchiveZipReader::parseBody($d['body']);
            $checks = [
                'title' => $row->title === $d['title'],
                'body' => $row->body_markdown === $d['body'],
                'record_sha256' => $row->record_sha256 === $rec['sha256'],
                'ingredients' => $row->ingredients === $parsed['ingredients'],
                'directions' => $row->directions === $parsed['directions'],
                'author' => $row->source_author === (($d['author'] ?? '') !== '' ? $d['author'] : null),
                'source_title' => $row->source_title === $d['source_title'],
                'source_year' => $row->source_year === (string) $d['source_year'],
                'source_url' => $row->source_url === $d['source_url'],
                'license' => $row->license_claimed === $d['license'],
                'status' => $row->status === ArchiveRecipe::STATUS_DRAFT,
                'title_original' => $row->title_original === $d['title'],
                'quality_flags' => $row->quality_flags === ($ruling['flags'] ?? []),
                'duplicate_group' => $row->duplicate_group === ($ruling['duplicate_group'] ?? null),
                'similar_to' => $row->similar_to === (($ruling['similar_to'] ?? []) ?: null),
                'needs_review' => $row->needs_review === (array_intersect($ruling['flags'] ?? [], $reviewFlags) !== []),
            ];
            $titleChanged += $row->title !== $row->title_original ? 1 : 0;
            $bad = array_keys(array_filter($checks, fn ($ok) => ! $ok));
            if ($bad === []) {
                $matched++;
            } else {
                $mismatched++;
                if ($mismatched <= 20) {
                    $failures[] = "{$rec['collection']}/{$d['slug']}: ".implode(', ', $bad);
                }
            }
        }

        $inDb = ArchiveRecipe::query()->count();
        $notDraft = ArchiveRecipe::query()->where('status', '!=', ArchiveRecipe::STATUS_DRAFT)->count();
        // Rows added by the full-catalog import (its own batches) are checked
        // by macfood:archive-catalog-verify, not here.
        $catalogBatches = ArchiveImportBatch::query()->where('selection_version', config('archive_catalog.selection_version'))->pluck('id')->all();
        $unexpected = $preImport ? $inDb : ArchiveRecipe::query()->whereNotIn('batch_id', $catalogBatches)->get(['collection', 'source_slug'])
            ->reject(fn ($r) => isset($expectedKeys[$r->collection.'|'.$r->source_slug]))->count();

        foreach ($config['expected'] ?? [] as $name => $count) {
            $actual = $counts[$name === 'allowed' ? ArchiveZipReader::IMPORT : $name];
            if ($actual !== $count) {
                $failures[] = "{$name}: {$actual} records in archive, expected {$count}";
            }
        }

        if ($preImport) {
            if ($inDb !== 0) {
                $failures[] = "archive_recipes is not empty ({$inDb} rows)";
            }
        } else {
            if ($missing > 0) {
                $failures[] = "{$missing} allowed records are missing from archive_recipes";
            }
            if ($unexpected > 0) {
                $failures[] = "{$unexpected} rows in archive_recipes are not from allowed sources";
            }
        }
        foreach ($config['expected_decisions'] ?? [] as $name => $count) {
            if (($decisionCounts[$name] ?? 0) !== $count) {
                $failures[] = "decisions {$name}: ".($decisionCounts[$name] ?? 0)." records, expected {$count}";
            }
        }
        if ($skippedInDb > 0) {
            $failures[] = "{$skippedInDb} skipped records (non-food or duplicate) are in archive_recipes";
        }
        if ($titleChanged > 0) {
            $failures[] = "{$titleChanged} rows have a title different from the archive title";
        }
        if ($notDraft > 0) {
            $failures[] = "{$notDraft} rows are not drafts";
        }

        $hashAfter = $reader->sha256();
        if ($hashBefore !== $hashAfter) {
            $failures[] = 'archive file changed while reading';
        }

        $this->line("Archive sha256 before: {$hashBefore}");
        $this->line("Archive sha256 after:  {$hashAfter}");
        $this->table(['Check', 'Value'], [
            ['Mode', $preImport ? 'pre-import' : 'post-import'],
            ['Records in archive', $counts['total']],
            ['Allowed (to import)', $counts[ArchiveZipReader::IMPORT]],
            ['Excluded', $counts[ArchiveZipReader::EXCLUDED]],
            ['Deferred', $counts[ArchiveZipReader::DEFERRED]],
            ['Decisions: import', $decisionCounts['import'] ?? 0],
            ['Decisions: skip (non-food, duplicate)', $decisionCounts['skip'] ?? 0],
            ['Skipped records found in table', $preImport ? '-' : $skippedInDb],
            ['Rows with changed title', $preImport ? '-' : $titleChanged],
            ['archive_recipes rows', $inDb],
            ['Matched field by field', $preImport ? '-' : $matched],
            ['Mismatched', $preImport ? '-' : $mismatched],
            ['Missing', $preImport ? '-' : $missing],
            ['Rows not from allowed sources', $unexpected],
            ['Rows not draft', $notDraft],
        ]);

        if ($failures !== []) {
            foreach ($failures as $f) {
                $this->error($f);
            }

            return self::FAILURE;
        }

        $this->info($preImport ? 'OK: tables exist and are empty; archive selection matches the audit.' : 'OK: every allowed record matches the archive.');

        return self::SUCCESS;
    }
}
