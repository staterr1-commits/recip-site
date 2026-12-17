<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\DecisionCommand;
use App\Models\RightsAssessment;
use App\Models\RightsComponent;
use App\Support\Attribution\RightsAssessor;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * A rights decision by an identified person for one component of a source in
 * one jurisdiction. "cleared" needs --basis (not "none") and --basis-text.
 * Nothing is inferred from dates.
 */
class RightsAssess extends Command
{
    use DecisionCommand;

    protected $signature = 'rights:assess
        {source : Source id or slug}
        {component : original_text | editorial_additions | translation | notes | illustrations | digital_edition | title_markup | metadata}
        {jurisdiction : US | EU | UA | GLOBAL}
        {--status= : undetermined | pending_review | cleared | restricted | rejected}
        {--basis=none : public_domain_assessed | license | permission | own_work | none}
        {--basis-text= : The written explanation of the decision (required for cleared)}
        {--license= : Licence identifier, e.g. Unlicense}
        {--evidence=* : Evidence item ids}
        {--valid-from= : Date the decision applies from}
        {--valid-until= : Date the decision stops applying}
        {--decided-by= : Name of the person deciding (required)}
        {--dry-run : Run in a transaction that is rolled back}
        {--yes : Do not ask for confirmation}';

    protected $description = 'Record a rights decision made by a person (stage 2)';

    public function handle(RightsAssessor $assessor): int
    {
        $person = $this->requirePerson('decided-by');
        $source = $this->findSource((string) $this->argument('source'));
        if ($person === null || $source === null) {
            return self::FAILURE;
        }
        $component = RightsComponent::query()->where('source_id', $source->id)->where('component', $this->argument('component'))->first();
        if ($component === null) {
            $this->error('This source has no such rights component.');

            return self::FAILURE;
        }
        $jurisdiction = (string) $this->argument('jurisdiction');
        $status = (string) $this->option('status');
        if (! in_array($status, RightsAssessment::STATUSES, true)) {
            $this->error('--status must be one of: '.implode(', ', RightsAssessment::STATUSES));

            return self::FAILURE;
        }

        return $this->runDecision(
            "Source #{$source->id} {$component->component} [{$jurisdiction}] → {$status} by {$person}",
            function () use ($assessor, $component, $jurisdiction, $status, $person) {
                $a = $assessor->assess(
                    $component, $jurisdiction, $status, (string) $this->option('basis'), $this->option('basis-text'),
                    'person', $person, $this->option('license'), array_map('intval', (array) $this->option('evidence')),
                    $this->option('valid-from') ? Carbon::parse($this->option('valid-from')) : null,
                    $this->option('valid-until') ? Carbon::parse($this->option('valid-until')) : null,
                );

                return "rights assessment #{$a->id}".($a->supersedes_id ? " (supersedes #{$a->supersedes_id})" : '');
            }
        );
    }
}
