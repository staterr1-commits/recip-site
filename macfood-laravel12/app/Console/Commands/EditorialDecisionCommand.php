<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\DecisionCommand;
use App\Models\PublicationPermission;
use App\Support\Publication\EditorialDecisions;
use Illuminate\Console\Command;

/**
 * editorial:publish | editorial:withdraw, each by an identified person with a
 * reason, confirmed (or --yes) and journaled in editorial_decisions. Publishing
 * is refused unless the publication gate has no other objection.
 */
abstract class EditorialDecisionCommand extends Command
{
    use DecisionCommand;

    abstract protected function action(): string;

    public function handle(EditorialDecisions $decisions): int
    {
        $person = $this->requirePerson('by');
        if ($person === null) {
            return self::FAILURE;
        }
        $type = (string) $this->argument('type');
        if (! in_array($type, PublicationPermission::TYPES, true)) {
            $this->error('type must be one of: '.implode(', ', PublicationPermission::TYPES));

            return self::FAILURE;
        }
        $reason = trim((string) $this->option('reason'));
        if ($reason === '') {
            $this->error('--reason is required: every editorial decision is recorded with its reason.');

            return self::FAILURE;
        }
        $id = (int) $this->argument('id');
        $action = $this->action();

        return $this->runDecision(
            "{$action} {$type} #{$id} by {$person}",
            function () use ($decisions, $action, $type, $id, $person, $reason) {
                $row = $action === 'publish'
                    ? $decisions->publish($type, $id, $person, $reason)
                    : $decisions->withdraw($type, $id, $person, $reason);

                return "editorial decision #{$row->id}: {$row->from_status} -> {$row->to_status}";
            }
        );
    }
}
