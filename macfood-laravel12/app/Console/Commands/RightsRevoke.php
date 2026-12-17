<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\DecisionCommand;
use App\Models\RightsAssessment;
use App\Support\Attribution\RightsAssessor;
use Illuminate\Console\Command;

/**
 * Revokes a rights decision; every publication permission that relied on it
 * becomes "blocked".
 */
class RightsRevoke extends Command
{
    use DecisionCommand;

    protected $signature = 'rights:revoke
        {assessment : Rights assessment id}
        {--reason= : Why (required)}
        {--by= : Name of the person revoking (required)}
        {--dry-run : Run in a transaction that is rolled back}
        {--yes : Do not ask for confirmation}';

    protected $description = 'Revoke a rights decision (stage 2)';

    public function handle(RightsAssessor $assessor): int
    {
        $person = $this->requirePerson('by');
        $assessment = RightsAssessment::query()->find((int) $this->argument('assessment'));
        if ($person === null || $assessment === null) {
            $assessment === null && $this->error('No such rights assessment.');

            return self::FAILURE;
        }

        return $this->runDecision(
            "Revoke rights assessment #{$assessment->id} ({$assessment->status}) by {$person}",
            function () use ($assessor, $assessment, $person) {
                $assessor->revoke($assessment, $person, (string) $this->option('reason'));

                return "rights assessment #{$assessment->id} revoked";
            }
        );
    }
}
