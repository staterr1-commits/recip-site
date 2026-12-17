<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\DecisionCommand;
use App\Models\PublicationPermission;
use App\Support\Publication\PublicationPermissions;
use Illuminate\Console\Command;

/**
 * publication:grant | publication:revoke | publication:block, each by an
 * identified person. A grant is refused unless all rights of the record's
 * source are currently cleared.
 */
abstract class PublicationDecision extends Command
{
    use DecisionCommand;

    abstract protected function action(): string;

    public function handle(PublicationPermissions $permissions): int
    {
        $person = $this->requirePerson('by');
        $type = (string) $this->argument('type');
        $id = (int) $this->argument('id');
        if ($person === null) {
            return self::FAILURE;
        }
        if (! in_array($type, PublicationPermission::TYPES, true)) {
            $this->error('type must be one of: '.implode(', ', PublicationPermission::TYPES));

            return self::FAILURE;
        }
        $reason = (string) $this->option('reason');
        $action = $this->action();

        return $this->runDecision(
            "{$action} publication of {$type} #{$id} by {$person}",
            function () use ($permissions, $action, $type, $id, $person, $reason) {
                $row = match ($action) {
                    'grant' => $permissions->grant($type, $id, $person, $reason, $this->option('scope') ?: null),
                    'revoke' => $permissions->revoke($type, $id, $person, $reason),
                    'block' => $permissions->block($type, $id, 'person', $person, $reason),
                };

                return "publication permission #{$row->id}: {$row->status}";
            }
        );
    }
}
