<?php

namespace App\Console\Commands;

use App\Models\SeoAuditRun;
use App\Seo\Intel\IntelAnalyzer;
use App\Seo\Intel\RunComparator;
use Illuminate\Console\Command;
use Throwable;

/**
 * Stage E2.1: compares the findings of two E1 audit runs. Read-only.
 */
class SeoIntelCompare extends Command
{
    protected $signature = 'seo:intel:compare
        {from : Id of the earlier E1 audit run}
        {to : Id of the later E1 audit run}
        {--output= : Also write the result as JSON to this new file (never overwritten)}
        {--limit=50 : Findings listed per status}';

    protected $description = 'SEO intelligence (E2.1): compare two E1 audit runs (read-only; a finding that is gone is not a fix unless verified)';

    public function handle(): int
    {
        if (! IntelAnalyzer::enabled()) {
            $this->error('SEO intelligence is disabled. Set SEO_AI_INTEL_ENABLED=true (config/seo_ai.php) to run it.');

            return self::FAILURE;
        }
        foreach (['from', 'to'] as $arg) {
            if (! ctype_digit((string) $this->argument($arg))) {
                $this->error("{$arg} must be the id of an audit run.");

                return self::FAILURE;
            }
        }
        if (! ctype_digit((string) $this->option('limit')) || (int) $this->option('limit') < 1) {
            $this->error('--limit must be a whole number of at least 1.');

            return self::FAILURE;
        }
        $output = $this->option('output');
        if ($output !== null && ($output === '' || file_exists($output) || ! is_dir(dirname($output)))) {
            $this->error('The output file must be new, in an existing folder.');

            return self::FAILURE;
        }

        $from = SeoAuditRun::query()->find((int) $this->argument('from'));
        $to = SeoAuditRun::query()->find((int) $this->argument('to'));
        if ($from === null || $to === null) {
            $this->error('Audit run not found: #'.($from === null ? $this->argument('from') : $this->argument('to')).'.');

            return self::FAILURE;
        }

        try {
            $result = RunComparator::compare($from, $to);
        } catch (Throwable $e) {
            $this->error('The comparison failed: '.$e->getMessage());

            return self::FAILURE;
        }

        if (! $result['comparable']) {
            $this->warn("NOT_VERIFIED: audit runs #{$from->id} and #{$to->id} cannot be compared: {$result['reason']}.");
        } else {
            $this->info("Audit run #{$from->id} → #{$to->id}: findings (critical and warning).");
            $this->table(['Status', 'Count'], array_map(fn ($s, $c) => [$s, $c], array_keys($result['counts']), $result['counts']));
            $limit = (int) $this->option('limit');
            $rows = [];
            $shown = [];
            foreach ($result['items'] as $item) {
                if ($item['status'] === RunComparator::PERSISTING || ($shown[$item['status']] = ($shown[$item['status']] ?? 0) + 1) > $limit) {
                    continue;
                }
                $rows[] = [$item['status'], $item['check_code'], $item['severity'], mb_strimwidth($item['subject_key'], 0, 70, '…'), $item['reason']];
            }
            if ($rows !== []) {
                $this->table(['Status', 'Code', 'Severity', 'Subject', 'Reason'], $rows);
            }
            $this->line('gone_unconfirmed: the finding is absent, but that is not proof of a fix (NOT_VERIFIED as a fix).');
        }

        if ($output !== null) {
            $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            // Mode "x": fails if the file appeared meanwhile; an existing file is never overwritten.
            $handle = @fopen($output, 'x');
            if ($handle === false || fwrite($handle, $json."\n") === false) {
                if ($handle !== false) {
                    fclose($handle);
                }
                $this->error("Could not write {$output} (it must be a new file).");

                return self::FAILURE;
            }
            fclose($handle);
            $this->line("Report written to {$output}");
        }

        return self::SUCCESS;
    }
}
