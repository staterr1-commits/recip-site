<?php

namespace App\Console\Commands;

use App\Seo\Intel\IntelAnalyzer;
use App\Seo\Intel\RecommendationWorkflow;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

/**
 * Stage E2.1: a person moves a recommendation to its next status. The --by
 * label is recorded as given; it is not authentication.
 */
class SeoRecommendationsTransition extends Command
{
    protected $signature = 'seo:recommendations:transition
        {id : Id of the recommendation}
        {status : REVIEWED, APPROVED, DONE or REJECTED}
        {--by= : Required operator label (recorded as given; not authentication)}
        {--note= : Optional note}';

    protected $description = 'SEO intelligence (E2.1): change the status of a recommendation (NEW → REVIEWED → APPROVED → DONE, or REJECTED)';

    public function handle(): int
    {
        if (! IntelAnalyzer::enabled()) {
            $this->error('SEO intelligence is disabled. Set SEO_AI_INTEL_ENABLED=true (config/seo_ai.php) to run it.');

            return self::FAILURE;
        }
        if (! ctype_digit((string) $this->argument('id'))) {
            $this->error('id must be the id of a recommendation.');

            return self::FAILURE;
        }

        try {
            $rec = RecommendationWorkflow::transition((int) $this->argument('id'), (string) $this->argument('status'),
                (string) $this->option('by'), $this->option('note') !== null ? (string) $this->option('note') : null);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('The status change failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Recommendation #{$rec->id} is now {$rec->status}.");
        $this->line('Recorded with the operator label "'.trim((string) $this->option('by')).'" (a label, not authentication).');

        return self::SUCCESS;
    }
}
