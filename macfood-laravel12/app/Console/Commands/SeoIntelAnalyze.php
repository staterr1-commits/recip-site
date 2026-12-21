<?php

namespace App\Console\Commands;

use App\Models\SeoAuditRun;
use App\Models\SeoIntelRun;
use App\Seo\Intel\IntelAnalyzer;
use App\Seo\Intel\IntelPlan;
use Illuminate\Console\Command;
use Throwable;

/**
 * Stage E2.1: builds recommendations from one completed E1 audit run.
 * With --dry-run nothing is written.
 */
class SeoIntelAnalyze extends Command
{
    protected $signature = 'seo:intel:analyze
        {--audit= : Id of the E1 audit run (default: the latest completed run)}
        {--dry-run : Show what would be done; write nothing}';

    protected $description = 'SEO intelligence (E2.1): evidence-based recommendations from a completed E1 audit (no external requests, no AI, nothing applied automatically)';

    public function handle(IntelAnalyzer $analyzer): int
    {
        if (! IntelAnalyzer::enabled()) {
            $this->error('SEO intelligence is disabled. Set SEO_AI_INTEL_ENABLED=true (config/seo_ai.php) to run it.');

            return self::FAILURE;
        }

        $option = $this->option('audit');
        if ($option !== null && ! ctype_digit((string) $option)) {
            $this->error('--audit must be the id of an audit run.');

            return self::FAILURE;
        }
        $run = $option !== null ? SeoAuditRun::query()->find((int) $option) : IntelAnalyzer::latestAuditRun();
        $refusal = IntelAnalyzer::refusal($run);
        if ($refusal !== null) {
            $this->error('Cannot analyse: '.($run === null && $option === null ? 'there is no completed audit run' : $refusal).'.');

            return self::FAILURE;
        }

        try {
            if ($this->option('dry-run')) {
                $this->showPlan($analyzer->plan($run));
                $this->line('Dry run: nothing was written.');

                return self::SUCCESS;
            }
            $intel = $analyzer->run($run);
        } catch (Throwable $e) {
            $this->error('The analysis failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->summary($intel);

        return self::SUCCESS;
    }

    private function showPlan(IntelPlan $plan): void
    {
        $this->info("Analysis plan for audit run #{$plan->view->id()} ({$plan->view->version()}).");
        $rows = [];
        foreach ($plan->creationsByRule() as $rule => $count) {
            $rows[] = ["create ({$rule})", $count];
        }
        $rows[] = ['seen again', count($plan->seen)];
        $rows[] = ['fix verified', $plan->confirmedCount()];
        foreach ($plan->skipped as $reason => $count) {
            $rows[] = ["skipped ({$reason})", $count];
        }
        $this->table(['Action', 'Count'], $rows);
        $this->notVerified($plan->notVerifiedSummary());
    }

    private function summary(SeoIntelRun $intel): void
    {
        $this->info("SEO intelligence run #{$intel->id} over audit run #{$intel->audit_run_id} completed.");
        $this->table(['Measure', 'Value'], [
            ['Recommendations created', $intel->created_count],
            ['  of which regressions', $intel->regression_count],
            ['Open recommendations seen again', $intel->seen_count],
            ['Fixes verified', $intel->verified_count],
            ['Skipped (rejected with unchanged evidence, or already open)', $intel->skipped_count],
        ]);
        $this->notVerified($intel->not_verified);
    }

    /**
     * @param  array<string, array{count: int, examples: list<string>}>|null  $notVerified
     */
    private function notVerified(?array $notVerified): void
    {
        if ($notVerified === null || $notVerified === []) {
            $this->line('NOT_VERIFIED: none.');

            return;
        }
        $this->warn('NOT_VERIFIED (no recommendation or no verified fix was derived from these):');
        $this->table(['Reason', 'Count', 'Examples'], array_map(
            fn (string $reason, array $v) => [$reason, $v['count'], implode('; ', array_slice($v['examples'], 0, 3))],
            array_keys($notVerified), $notVerified));
    }
}
