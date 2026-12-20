<?php

namespace App\Support\Publication;

use App\Models\ArchiveRecipe;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use App\Models\RightsAssessment;
use App\Models\RightsComponent;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The only writer of publication_permissions. Every change appends a row that
 * supersedes the current one; nothing is updated or deleted.
 */
final class PublicationPermissions
{
    public function current(string $type, int $id): ?PublicationPermission
    {
        return PublicationPermission::query()
            ->where('publishable_type', $type)->where('publishable_id', $id)
            ->orderByDesc('id')->first();
    }

    /**
     * Grant publication for an identified person. Refused unless every present
     * rights component of the record's source is currently cleared in every
     * required jurisdiction; the ids of those decisions are stored as a snapshot.
     *
     * @param  list<string>|null  $scopes  null = all scopes
     */
    public function grant(string $type, int $id, string $person, string $reason, ?array $scopes = null): PublicationPermission
    {
        $this->assertPerson($person);
        $this->assertReason($reason);
        $record = Publishable::find($type, $id);
        if ($record instanceof ArchiveRecipe && ($demo = DemoBlocklist::refusal($record)) !== null) {
            throw new RuntimeException("Publication cannot be granted: {$demo}");
        }
        $sourceId = $record->bibliographic_source_id;

        $problems = PublicationGate::rightsProblems($sourceId);
        if ($problems !== []) {
            throw new RuntimeException('Publication cannot be granted: '.implode(', ', $problems));
        }

        $snapshot = [];
        $components = RightsComponent::query()->where('source_id', $sourceId)->where('present', true)->orderBy('id')->get();
        foreach ($components as $component) {
            foreach (PublicationGate::requiredJurisdictions() as $jurisdiction) {
                $snapshot[] = PublicationGate::currentAssessment($component->id, $jurisdiction)->id;
            }
        }

        return $this->append($type, $id, PublicationPermission::GRANTED, 'person', $person, $reason, $snapshot, $scopes);
    }

    public function revoke(string $type, int $id, string $person, string $reason): PublicationPermission
    {
        $this->assertPerson($person);
        $this->assertReason($reason);
        Publishable::find($type, $id);

        return $this->append($type, $id, PublicationPermission::REVOKED, 'person', $person, $reason, []);
    }

    public function block(string $type, int $id, string $byType, string $by, string $reason): PublicationPermission
    {
        $this->assertReason($reason);
        Publishable::find($type, $id);

        return $this->append($type, $id, PublicationPermission::BLOCKED, $byType, $by, $reason, []);
    }

    /**
     * The starting state written by the backfill: nothing has been requested.
     */
    public function recordNotRequested(string $type, int $id, string $process): PublicationPermission
    {
        return $this->append($type, $id, PublicationPermission::NOT_REQUESTED, 'process', $process, 'Initial state (no permission requested).', []);
    }

    /**
     * Called whenever a rights decision is superseded with another status or
     * revoked: every current "granted" permission whose snapshot contains it
     * becomes "blocked". Only a new decision by a person can grant again.
     *
     * @return int number of permissions blocked
     */
    public function blockDependentsOf(RightsAssessment $changed, string $reason): int
    {
        $sourceId = RightsComponent::query()->whereKey($changed->component_id)->value('source_id');
        $blocked = 0;

        $candidates = [
            PublicationPermission::TYPE_ARCHIVE_RECIPE => ArchiveRecipe::query()->where('bibliographic_source_id', $sourceId)->pluck('id'),
            PublicationPermission::TYPE_RECIPE => Recipe::query()->where('bibliographic_source_id', $sourceId)->pluck('id'),
        ];

        foreach ($candidates as $type => $ids) {
            foreach ($ids->chunk(500) as $chunk) {
                $current = PublicationPermission::query()
                    ->where('publishable_type', $type)
                    ->whereIn('publishable_id', $chunk->all())
                    ->whereRaw('id = (select max(p2.id) from publication_permissions as p2 where p2.publishable_type = publication_permissions.publishable_type and p2.publishable_id = publication_permissions.publishable_id)')
                    ->where('status', PublicationPermission::GRANTED)
                    ->get();
                foreach ($current as $permission) {
                    if (in_array($changed->id, array_map('intval', (array) $permission->rights_assessment_ids), true)) {
                        $this->append($type, (int) $permission->publishable_id, PublicationPermission::BLOCKED, 'process', 'rights-change',
                            $reason." (rights assessment #{$changed->id})", []);
                        $blocked++;
                    }
                }
            }
        }

        return $blocked;
    }

    /**
     * @param  list<int>  $snapshot
     * @param  list<string>|null  $scopes
     */
    private function append(string $type, int $id, string $status, string $byType, string $by, string $reason, array $snapshot, ?array $scopes = null): PublicationPermission
    {
        $scopes ??= PublicationPermission::SCOPES;
        foreach ($scopes as $scope) {
            if (! in_array($scope, PublicationPermission::SCOPES, true)) {
                throw new InvalidArgumentException("Unknown publication scope \"{$scope}\".");
            }
        }

        return DB::transaction(function () use ($type, $id, $status, $byType, $by, $reason, $snapshot, $scopes) {
            $current = $this->current($type, $id);
            $row = ['publishable_type' => $type, 'publishable_id' => $id, 'status' => $status,
                'rights_assessment_ids' => array_values($snapshot), 'decided_by_type' => $byType, 'decided_by' => $by,
                'decided_at' => now(), 'reason' => $reason, 'supersedes_id' => $current?->id];
            foreach (PublicationPermission::SCOPES as $scope) {
                $row['scope_'.$scope] = in_array($scope, $scopes, true);
            }

            return PublicationPermission::create($row);
        });
    }

    private function assertPerson(string $person): void
    {
        if (trim($person) === '') {
            throw new InvalidArgumentException('An identified person is required.');
        }
    }

    private function assertReason(string $reason): void
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A reason is required.');
        }
    }
}
