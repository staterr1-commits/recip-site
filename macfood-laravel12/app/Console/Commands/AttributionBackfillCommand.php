<?php

namespace App\Console\Commands;

use App\Support\Attribution\AttributionBackfill;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Plan 2.5 data migration. Test databases only (SQLite, or a server database
 * whose name contains "test"). --execute also needs --database=<name> equal
 * to the current database name.
 */
class AttributionBackfillCommand extends Command
{
    protected $signature = 'attribution:backfill
        {--dry-run : Do everything in a transaction and roll it back}
        {--execute : Commit the backfill}
        {--database= : Required with --execute: the name of the current database}
        {--report= : Write the full report as JSON to this path}';

    protected $description = 'Create bibliographic sources, rights components and publication permissions from existing records (stage 2, test database only)';

    public function handle(AttributionBackfill $backfill): int
    {
        if ($this->option('dry-run') === $this->option('execute')) {
            $this->error('Give exactly one of --dry-run or --execute.');

            return self::FAILURE;
        }
        $current = (string) DB::connection()->getDatabaseName();
        if ($this->option('execute') && $this->option('database') !== $current) {
            $this->error("--execute needs --database={$current} (the current database) as a confirmation.");

            return self::FAILURE;
        }

        try {
            $report = $backfill->run((bool) $this->option('dry-run'));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($path = $this->option('report')) {
            file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        }

        $this->table(['Source', 'Records', 'Old source_year', 'New edition year', 'Status'], array_map(fn ($s) => [
            $s['legacy_key'], $s['records'], implode(', ', $s['old']['source_year']), $s['new']['edition_year'] ?? '—', $s['new']['edition_year_status'],
        ], $report['sources']));
        if ($report['legacy_source']) {
            $this->line("Legacy MacFood source: {$report['legacy_source']['records']} recipes linked.");
        }
        $this->table(['Check', 'Result', 'Value'], array_map(fn ($k, $c) => [$k, $c['pass'] ? 'PASS' : 'FAIL', is_array($c['value']) ? json_encode($c['value']) : var_export($c['value'], true)],
            array_keys($report['checks']), $report['checks']));
        $this->info($report['result']);

        return self::SUCCESS;
    }
}
