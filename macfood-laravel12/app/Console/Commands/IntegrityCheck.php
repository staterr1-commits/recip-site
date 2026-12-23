<?php

namespace App\Console\Commands;

use App\Support\Integrity\IntegrityChecker;
use Illuminate\Console\Command;
use Throwable;

class IntegrityCheck extends Command
{
    protected $signature = 'integrity:check
        {type : archive | legacy | gutenberg}
        {path : The audited source, opened read-only (archive zip, legacy .sql dump, or the directory of frozen Gutenberg book files)}
        {--sha256= : Expected SHA-256 of the legacy dump (required for legacy; the archive hash is pinned in config/archive_pilot.php)}
        {--manifest= : gutenberg: MANIFEST.json of the frozen books}
        {--decisions= : gutenberg: decisions.jsonl (R4)}
        {--write : Record the result (integrity_status ok | failed); without it nothing is written}';

    protected $description = 'Compare every record with its audited source and (with --write) record integrity ok or failed';

    public function handle(IntegrityChecker $checker): int
    {
        $type = (string) $this->argument('type');
        $path = (string) $this->argument('path');
        $write = (bool) $this->option('write');

        try {
            $report = match ($type) {
                'archive' => $checker->checkArchive($path, $write),
                'legacy' => $checker->checkLegacy($path, trim((string) $this->option('sha256')), $write),
                'gutenberg' => $checker->checkGutenberg($path, (string) $this->option('manifest'), (string) $this->option('decisions'), $write),
                default => null,
            };
        } catch (Throwable $e) {
            $this->error('Refused, nothing written: '.$e->getMessage());

            return self::FAILURE;
        }
        if ($report === null) {
            $this->error('type must be archive, legacy or gutenberg');

            return self::FAILURE;
        }

        $this->line('Source sha256: '.$report['source_sha256']);
        $this->table(['Check', 'Value'], [
            ['Records checked', $report['checked']],
            ['Identical to the source (ok)', $report['ok']],
            ['Different or missing (failed)', $report['failed']],
            ['Of which not in the source', $report['not_in_source']],
            ['Written', $report['written'] ? 'yes' : 'no (report only; use --write)'],
        ]);
        if ($report['changed_during_check'] !== []) {
            $this->warn('Saved while being checked, not written (run again): '.implode(', ', array_slice($report['changed_during_check'], 0, 50)));
        }
        if ($report['failed_ids'] !== []) {
            $this->warn('Failed ids (first 50): '.implode(', ', array_slice($report['failed_ids'], 0, 50)));
        }

        return $report['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
