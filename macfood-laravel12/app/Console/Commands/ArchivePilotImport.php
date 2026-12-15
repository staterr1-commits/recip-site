<?php

namespace App\Console\Commands;

use App\Models\ArchiveImportBatch;
use App\Models\ArchiveRecipe;
use App\Support\Archive\ArchiveZipReader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ArchivePilotImport extends Command
{
    public const CONFIRM_WORD = 'IMPORT-PILOT-DRAFTS';

    protected $signature = 'macfood:archive-pilot-import
        {zip : Path to open-recipe-archive.zip (opened read-only)}
        {--dry-run : Read and validate everything, write nothing}
        {--confirm= : Must equal '.self::CONFIRM_WORD.' for a real import}';

    protected $description = 'Import the allowed open-recipe-archive sources into archive_recipes as drafts';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && $this->option('confirm') !== self::CONFIRM_WORD) {
            $this->error('Refused: a real import needs --confirm='.self::CONFIRM_WORD.' (or use --dry-run).');

            return self::FAILURE;
        }

        $config = config('archive_pilot');
        $reader = new ArchiveZipReader($this->argument('zip'));

        $hashBefore = $reader->sha256();
        if ($config['expected_sha256'] && ! hash_equals($config['expected_sha256'], $hashBefore)) {
            $this->error("Refused: archive sha256 {$hashBefore} does not match the audited archive {$config['expected_sha256']}.");

            return self::FAILURE;
        }

        try {
            $decisions = self::loadDecisions($config, $hashBefore);
        } catch (\RuntimeException $e) {
            $this->error('Refused: '.$e->getMessage());

            return self::FAILURE;
        }

        [$rows, $stats, $problems] = $this->collect($reader, $config, $decisions);

        $hashAfter = $reader->sha256();
        $this->report($stats, $problems, $hashBefore, $hashAfter, $config['expected'] ?? null);

        if ($hashBefore !== $hashAfter) {
            $this->error('Archive file changed while reading. Nothing written.');

            return self::FAILURE;
        }
        if ($problems !== []) {
            $this->error('Validation problems found. Nothing written.');

            return self::FAILURE;
        }

        if ($dryRun) {
            $existing = ArchiveRecipe::query()->count();
            $this->line("archive_recipes rows now: {$existing}");
            $this->info('DRY RUN: nothing was written to the database.');

            return self::SUCCESS;
        }

        $batch = DB::transaction(function () use ($rows, $stats, $config, $hashBefore) {
            $batch = ArchiveImportBatch::create([
                'archive_sha256' => $hashBefore,
                'source_repository' => $config['source_repository'],
                'source_commit' => $config['source_commit'],
                'selection_version' => $config['selection_version'],
                'status' => ArchiveImportBatch::STATUS_RUNNING,
                'records_read' => $stats['total'],
                'records_excluded' => $stats['excluded'],
                'records_deferred' => $stats['deferred'],
                'started_at' => now(),
            ]);

            foreach ($rows as $row) {
                ArchiveRecipe::updateOrCreate(
                    ['collection' => $row['collection'], 'source_slug' => $row['source_slug']],
                    $row + ['batch_id' => $batch->id],
                );
            }

            $batch->update([
                'status' => ArchiveImportBatch::STATUS_COMPLETED,
                'records_imported' => count($rows),
                'finished_at' => now(),
            ]);

            return $batch;
        });

        $this->info("Imported {$batch->records_imported} drafts in batch #{$batch->id}. archive_recipes rows: ".ArchiveRecipe::query()->count());

        return self::SUCCESS;
    }

    /**
     * @return array{0: list<array>, 1: array, 2: list<string>}
     */
    /**
     * Load the per-record decisions written by tools/archive_pilot/classify.py
     * and check that they were made from this very archive.
     *
     * @return array<string, array> keyed by "<collection>/<slug>"
     */
    public static function loadDecisions(array $config, string $archiveSha256): array
    {
        $path = $config['decisions_path'] ?? null;
        if (! $path || ! is_file($path)) {
            throw new \RuntimeException('decisions file not found: '.($path ?: '(not configured)'));
        }

        $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (($data['meta']['archive_sha256'] ?? null) !== $archiveSha256) {
            throw new \RuntimeException('decisions file was made from another archive ('.($data['meta']['archive_sha256'] ?? 'unknown').')');
        }

        $decisions = [];
        foreach ($data['records'] ?? [] as $record) {
            $decisions[$record['key']] = $record;
        }

        return $decisions;
    }

    private function collect(ArchiveZipReader $reader, array $config, array $decisions): array
    {
        $rows = [];
        $problems = [];
        $stats = ['total' => 0, 'import' => 0, 'excluded' => 0, 'deferred' => 0, 'per_source' => [], 'anomalies' => 0,
            'decided_import' => 0, 'decided_skip' => 0, 'skip_reasons' => [], 'flags' => [], 'needs_review' => 0];
        $seen = [];
        $decided = [];
        $reviewFlags = $config['review_flags'] ?? [];

        foreach ($reader->records() as $rec) {
            $d = $rec['data'];
            $stats['total']++;
            $decision = ArchiveZipReader::classify($config, $rec['collection'], (string) ($d['source_title'] ?? ''));
            $stats[$decision]++;
            if ($decision !== ArchiveZipReader::IMPORT) {
                continue;
            }

            $where = "{$rec['collection']}/recipes.jsonl:{$rec['line']}";
            $key = $rec['collection'].'|'.$d['source_title'];
            $stats['per_source'][$key] = ($stats['per_source'][$key] ?? 0) + 1;

            $recordKey = $rec['collection'].'/'.($d['slug'] ?? '');
            $ruling = $decisions[$recordKey] ?? null;
            $decided[$recordKey] = true;
            if ($ruling === null) {
                $problems[] = "{$where}: no decision for {$recordKey}";

                continue;
            }
            if (($ruling['record_sha256'] ?? null) !== $rec['sha256']) {
                $problems[] = "{$where}: decision was made for a different version of this record";

                continue;
            }
            if (($ruling['title_original'] ?? null) !== $d['title']) {
                $problems[] = "{$where}: decision title differs from archive title";
            }
            if ($ruling['decision'] === 'skip') {
                $stats['decided_skip']++;
                $reason = $ruling['excluded_reason'] ?? 'unknown';
                $stats['skip_reasons'][$reason] = ($stats['skip_reasons'][$reason] ?? 0) + 1;

                continue;
            }
            if ($ruling['decision'] !== 'import') {
                $problems[] = "{$where}: unknown decision {$ruling['decision']}";

                continue;
            }
            $stats['decided_import']++;
            $flags = $ruling['flags'] ?? [];
            foreach ($flags as $flag) {
                $stats['flags'][$flag] = ($stats['flags'][$flag] ?? 0) + 1;
            }
            $needsReview = array_intersect($flags, $reviewFlags) !== [];
            $stats['needs_review'] += $needsReview ? 1 : 0;

            foreach (['title', 'slug', 'body', 'source_title', 'source_year', 'source_url', 'license'] as $field) {
                if (! isset($d[$field]) || trim((string) $d[$field]) === '') {
                    $problems[] = "{$where}: empty {$field}";
                }
            }
            if (($d['collection'] ?? null) !== $rec['collection']) {
                $problems[] = "{$where}: collection field does not match folder";
            }
            if ($rec['md'] === false) {
                $problems[] = "{$where}: missing {$rec['md_path']}";
            } elseif (! str_contains($rec['md'], trim($d['body']))) {
                $problems[] = "{$where}: body differs from {$rec['md_path']}";
            }
            if (mb_strlen($d['title']) > 255 || strlen($d['slug']) > 255 || strlen($d['source_url']) > 2048) {
                $problems[] = "{$where}: field too long";
            }
            if (isset($seen[$rec['collection'].'/'.$d['slug']])) {
                $problems[] = "{$where}: duplicate slug {$d['slug']}";
            }
            $seen[$rec['collection'].'/'.$d['slug']] = true;

            $parsed = ArchiveZipReader::parseBody($d['body']);
            $stats['anomalies'] += count($parsed['anomalies']);
            if ($parsed['ingredients'] === [] || $parsed['directions'] === []) {
                $problems[] = "{$where}: no ingredients or no directions";
            }

            $rights = $config['allowed'][$key];
            $rows[] = [
                'collection' => $rec['collection'],
                'source_slug' => $d['slug'],
                'md_path' => $rec['md_path'],
                'jsonl_line' => $rec['line'],
                'record_sha256' => $rec['sha256'],
                // Titles are never corrected here: both columns hold the archive title.
                'title' => $d['title'],
                'title_original' => $d['title'],
                'duplicate_group' => $ruling['duplicate_group'] ?? null,
                'similar_to' => ($ruling['similar_to'] ?? []) ?: null,
                'quality_flags' => $flags,
                'incomplete_reasons' => $ruling['incomplete_reasons'] ?? null,
                'needs_review' => $needsReview,
                'body_markdown' => $d['body'],
                'ingredients' => $parsed['ingredients'],
                'directions' => $parsed['directions'],
                'source_author' => ($d['author'] ?? '') !== '' ? $d['author'] : null,
                'source_title' => $d['source_title'],
                'source_year' => (string) $d['source_year'],
                'source_url' => $d['source_url'],
                'license_claimed' => $d['license'],
                'rights_group' => 1,
                'rights_basis_us' => $rights['us'],
                'rights_basis_eu' => $rights['eu'],
                'text_layer' => $rights['layer'],
                'editor_credit' => $config['editor_credit'],
            ];
        }

        foreach (array_diff_key($decisions, $decided) as $key => $unused) {
            $problems[] = "decision for a record that is not in the selection: {$key}";
        }

        foreach ($config['expected_decisions'] ?? [] as $name => $count) {
            $actual = $stats['decided_'.$name] ?? null;
            if ($actual !== $count) {
                $problems[] = "decisions {$name}: {$actual} records, expected {$count}";
            }
        }

        foreach (array_keys($config['allowed']) as $key) {
            if (! isset($stats['per_source'][$key])) {
                $problems[] = "allowed source not found in archive: {$key}";
            }
        }

        // For the audited archive the totals are known; any drift blocks the import.
        foreach ($config['expected'] ?? [] as $name => $count) {
            $actual = $stats[$name === 'allowed' ? 'import' : $name];
            if ($actual !== $count) {
                $problems[] = "{$name}: {$actual} records, expected {$count}";
            }
        }

        return [$rows, $stats, $problems];
    }

    private function report(array $stats, array $problems, string $before, string $after, ?array $expected): void
    {
        $this->line("Archive sha256 before: {$before}");
        $this->line("Archive sha256 after:  {$after}");
        $this->table(['', 'Records', 'Expected (audited archive)'], [
            ['Read', $stats['total'], $expected['total'] ?? '-'],
            ['To import (allowed sources)', $stats['import'], $expected['allowed'] ?? '-'],
            ['Excluded (never imported)', $stats['excluded'], $expected['excluded'] ?? '-'],
            ['Deferred (not allowed yet)', $stats['deferred'], $expected['deferred'] ?? '-'],
        ]);
        $this->table(['Allowed source', 'Records'], collect($stats['per_source'])->map(fn ($n, $k) => [$k, $n])->values()->all());
        $this->table(['Decision for selected records', 'Records'], array_merge(
            [['import (drafts)', $stats['decided_import']], ['skip', $stats['decided_skip']]],
            collect($stats['skip_reasons'])->map(fn ($n, $r) => ["  skip: {$r}", $n])->values()->all(),
        ));
        $this->table(['Flag among records to import', 'Records'], array_merge(
            collect($stats['flags'])->sortKeys()->map(fn ($n, $f) => [$f, $n])->values()->all(),
            [['needs_review (any review flag)', $stats['needs_review']], ['without review flags', $stats['decided_import'] - $stats['needs_review']]],
        ));
        $this->line("Parsing anomalies (body kept verbatim regardless): {$stats['anomalies']}");
        $this->line('Validation problems: '.count($problems));
        foreach (array_slice($problems, 0, 20) as $p) {
            $this->line("  - {$p}");
        }
    }
}
