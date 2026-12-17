<?php

namespace App\Console\Commands;

use App\Support\Attribution\EvidenceProposals;
use Illuminate\Console\Command;
use Throwable;

class AttributionProposeFromEvidence extends Command
{
    protected $signature = 'attribution:propose-from-evidence
        {--file= : Proposals file (default: database/data/attribution_v3_proposals.json)}
        {--dry-run : Run in a transaction that is rolled back}
        {--execute : Write the proposals}
        {--require-originals : Fail unless every original of a redacted archive.org copy is on disk and verified}';

    protected $description = 'Record evidence and unverified proposals from the V3 attribution check (stage 2, test database only)';

    public function handle(EvidenceProposals $proposals): int
    {
        if ($this->option('dry-run') === $this->option('execute')) {
            $this->error('Give exactly one of --dry-run or --execute.');

            return self::FAILURE;
        }
        try {
            $report = $proposals->run($this->option('file') ?: database_path('data/attribution_v3_proposals.json'), (bool) $this->option('dry-run'), (bool) $this->option('require-originals'));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(['Source', 'Evidence', 'Proposals', 'Proposed year', 'Status after', 'Verified'],
            array_map(fn ($r) => [$r['legacy_key'], $r['evidence_items'], $r['proposals'], $r['proposed_edition_year'] ?? '—', $r['edition_year_status_after'], $r['edition_year_verified_after'] ? 'yes' : 'no'], $report['sources']));
        foreach ($report['missing_sources'] as $key) {
            $this->warn("No source for {$key} (run attribution:backfill first).");
        }
        $counts = array_count_values($report['originals']);
        if ($report['originals'] !== []) {
            $this->line(sprintf('Redacted copies checked: %d. Originals: %d verified, %d not_available.',
                count($report['originals']), $counts['verified'] ?? 0, $counts['not_available'] ?? 0));
            if (($counts['not_available'] ?? 0) > 0) {
                $this->warn('NOT VERIFIED: originals not available. Check them with attribution:verify-redaction --originals=<dir>.');
            }
        }
        $this->info(($report['dry_run'] ? 'Dry run, rolled back. ' : 'Recorded. ').'Verified years after: '.$report['verified_after']);

        return self::SUCCESS;
    }
}
