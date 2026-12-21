<?php

namespace App\Console\Commands;

use App\Models\SeoAuditIssue;
use App\Models\SeoAuditRun;
use App\Seo\Audit\SeoAuditor;
use Illuminate\Console\Command;
use Throwable;

/**
 * Stage E1: runs the local technical SEO auditor once. Read-only for the
 * site's data; results go to seo_audit_runs / seo_audit_issues and,
 * optionally, to a new JSON file.
 */
class SeoAudit extends Command
{
    protected $signature = 'seo:audit
        {--output= : Also write the result as JSON to this new file (never overwritten)}
        {--max-pages= : Render at most this many pages (others are reported as not_verified)}
        {--fail-on-critical : Exit with code 2 when critical issues were found}';

    protected $description = 'Local technical SEO audit (no external requests, no AI): indexing vs. publication gate, robots.txt and sitemap, meta tags, JSON-LD, duplicates L0–L1';

    public function handle(SeoAuditor $auditor): int
    {
        if (! SeoAuditor::enabled()) {
            $this->error('The SEO auditor is disabled. Set SEO_AI_AUDIT_ENABLED=true (config/seo_ai.php) to run it.');

            return self::FAILURE;
        }

        $output = $this->option('output');
        if ($output !== null && ($output === '' || file_exists($output))) {
            $this->error($output === '' ? 'The --output path is empty.' : "The output file already exists and is not overwritten: {$output}");

            return self::FAILURE;
        }
        if ($output !== null && ! is_dir(dirname($output))) {
            $this->error('The folder of the output file does not exist: '.dirname($output));

            return self::FAILURE;
        }

        $options = [];
        if ($this->option('max-pages') !== null) {
            if (! ctype_digit((string) $this->option('max-pages'))) {
                $this->error('--max-pages must be a whole number.');

                return self::FAILURE;
            }
            $options['max_pages'] = (int) $this->option('max-pages');
        }

        try {
            $run = $auditor->run($options);
        } catch (Throwable $e) {
            $this->error('The audit failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->summary($run);

        if ($output !== null) {
            $json = json_encode($this->report($run), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if (@file_put_contents($output, $json."\n", LOCK_EX) === false) {
                $this->error("Could not write {$output}.");

                return self::FAILURE;
            }
            $this->line("Report written to {$output}");
        }

        return $this->option('fail-on-critical') && $run->critical_count > 0 ? 2 : self::SUCCESS;
    }

    private function summary(SeoAuditRun $run): void
    {
        $this->info("SEO audit #{$run->id} ({$run->algorithm_version}) completed.");
        $this->table(['Measure', 'Value'], [
            ['Pages checked', $run->pages_checked],
            ['Records checked', $run->records_checked],
            ['Critical', $run->critical_count],
            ['Warnings', $run->warning_count],
            ['Info', $run->info_count],
            ['Not verified', $run->not_verified_count],
        ]);

        $rows = $run->issues()
            ->selectRaw('check_group, severity, count(*) as stored')
            ->groupBy('check_group', 'severity')
            ->orderBy('check_group')->orderBy('severity')
            ->get()
            ->map(fn ($r) => [$r->check_group, $r->severity, $r->stored])
            ->all();
        if ($rows !== []) {
            $this->table(['Group', 'Severity', 'Stored issues'], $rows);
        }
        $this->line('not_verified means the check could not be done reliably; it is not a pass.');
    }

    /**
     * @return array<string, mixed>
     */
    private function report(SeoAuditRun $run): array
    {
        return [
            'run' => $run->only(['id', 'status', 'algorithm_version', 'pages_checked', 'records_checked',
                'critical_count', 'warning_count', 'info_count', 'not_verified_count', 'options']) + [
                    'started_at' => $run->started_at?->toIso8601String(),
                    'finished_at' => $run->finished_at?->toIso8601String(),
                ],
            'issues' => $run->issues()->orderBy('id')->get()->map(fn (SeoAuditIssue $i) => $i->only([
                'check_group', 'check_code', 'severity', 'subject_type', 'subject_key', 'description', 'recommendation', 'details',
            ]))->all(),
        ];
    }
}
