<?php

namespace App\Console\Commands;

use App\Content\Registry\DemoKeys;
use App\Content\Registry\RegistryBuilder;
use App\Content\Registry\Sources\ArchiveSource;
use App\Content\Registry\Sources\GutenbergCandidateSource;
use App\Content\Registry\Sources\LegacyRecipeSource;
use App\Models\ContentRegistryEntry as E;
use App\Support\Publication\PublicationGate;
use Illuminate\Console\Command;

/**
 * Builds or refreshes the content registry over every source.
 *
 *   php artisan content:registry                  (all sources, both passes)
 *   php artisan content:registry --max-seconds=60 (stops cleanly; run again to continue)
 *   php artisan content:registry --resolve-only   (pass 2 after a pipeline run)
 *
 * Idempotent: a material whose checksum and rule version are unchanged is
 * not analysed again. Reads the sources; writes only content_registry.
 */
class ContentRegistryCommand extends Command
{
    protected $signature = 'content:registry
        {--sources=archive,legacy,gutenberg : Which sources}
        {--max-seconds= : Stop pass 1 cleanly after this many seconds}
        {--resolve-only : Only pass 2 (duplicates, pipeline results, final status)}
        {--json= : Write the result as JSON to this path}';

    protected $description = 'Register, analyse and classify every material of every source (no publication, no drafts)';

    public function handle(): int
    {
        $cfg = config('content_pipeline');
        $connection = config('database.default');
        $database = (string) config("database.connections.{$connection}.database");
        if (in_array(basename($database), $cfg['forbidden_databases'], true)) {
            $this->error("Refused: database \"{$database}\" is on the forbidden list.");

            return self::FAILURE;
        }
        $builder = new RegistryBuilder($cfg, app(PublicationGate::class));
        $dk = $cfg['engine']['demo_keys'];
        $demo = DemoKeys::load($dk['path'], $dk['sha256'], (int) $dk['expected']);
        $this->line('Demo keys (DEC-02): '.($demo->unavailable ?? 'available, '.$demo->count().' keys'));
        $wanted = array_map('trim', explode(',', (string) $this->option('sources')));
        $sources = array_values(array_filter([
            in_array('archive', $wanted, true) ? new ArchiveSource($cfg, $demo) : null,
            in_array('gutenberg', $wanted, true) ? new GutenbergCandidateSource($cfg['engine']['gutenberg']['decisions'], $cfg['engine']['gutenberg']['manifest']) : null,
            in_array('legacy', $wanted, true) ? new LegacyRecipeSource : null,
        ]));

        $result = ['db' => basename($database)];
        if (! $this->option('resolve-only')) {
            $this->line('Pass 1: analysing '.implode(', ', array_map(fn ($s) => $s->type(), $sources)));
            $last = 0;
            $result['pass1'] = $builder->analyse($sources, function ($type, $n) use (&$last) {
                if ($n - $last >= 5000 || $n < $last) {
                    $this->line("  {$type}: {$n}");
                    $last = $n;
                }
            }, $this->option('max-seconds') !== null ? (float) $this->option('max-seconds') : null, $demo);
            foreach ($result['pass1']['sources'] as $type => $s) {
                $this->line(sprintf('  %-22s %s', $type, $s['available'] ? "read {$s['read']}" : 'UNAVAILABLE: '.$s['reason']));
            }
            $this->line(sprintf('  analysed %d, unchanged %d, errors %d, %.1f s%s', $result['pass1']['analysed'], $result['pass1']['skipped_unchanged'], $result['pass1']['errors'], $result['pass1']['seconds'], $result['pass1']['stopped_by'] ? ' — stopped by --max-seconds; run again to continue' : ''));
            if ($result['pass1']['stopped_by']) {
                $this->writeJson($result);

                return self::SUCCESS;
            }
        }
        $this->line('Pass 2: duplicates across sources, pipeline results, final status');
        $result['pass2'] = $builder->resolve();
        $rows = [];
        foreach ($result['pass2']['by_status'] as $type => $by) {
            foreach (E::STATUSES as $st) {
                $rows[$type][] = $by[$st] ?? 0;
            }
        }
        $this->table(['source', ...E::STATUSES, 'total'], array_map(fn ($t, $r) => [$t, ...$r, array_sum($r)], array_keys($rows), $rows));
        $this->line(sprintf('  exact text duplicates %d, near duplicates %d, %.1f s', $result['pass2']['exact_duplicates'], $result['pass2']['near_duplicates'], $result['pass2']['seconds']));
        foreach ($result['pass2']['cross_source'] as $k => $n) {
            $this->line("  cross-source {$k}: {$n}");
        }
        $this->writeJson($result);

        return self::SUCCESS;
    }

    private function writeJson(array $result): void
    {
        if ($path = $this->option('json')) {
            file_put_contents($path, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->line("JSON: {$path}");
        }
    }
}
