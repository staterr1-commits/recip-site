<?php

namespace App\Support\Publication;

use App\Models\ArchiveRecipe;
use App\Models\EditorialDecision;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The only code that sets the editorial status "published" (and published_at).
 *
 * Every decision is made by an identified person with a reason and appended to
 * editorial_decisions. Saving a model never publishes (Recipe and
 * ArchiveRecipe store "draft" for any other attempt), so this service writes
 * the status with the query builder inside the same transaction as the journal
 * row.
 *
 * Publishing is refused unless the publication gate has no other objection
 * than the editorial status itself, for the web page scope: demo block,
 * integrity (must be "ok"), open review, rights cleared by a person in every
 * required jurisdiction, a current granted permission. Missing data or a
 * missing check therefore always means "not published" (fail-closed).
 * Withdrawing is always allowed for a published record.
 */
final class EditorialDecisions
{
    public function __construct(private readonly PublicationGate $gate) {}

    public function publish(string $type, int $id, string $person, string $reason): EditorialDecision
    {
        $this->assertPerson($person);
        $this->assertReason($reason);

        return DB::transaction(function () use ($type, $id, $person, $reason) {
            $record = $this->lockedRecord($type, $id);
            if ($record->status === $record::STATUS_PUBLISHED) {
                throw new RuntimeException("{$type} #{$id} is already published.");
            }

            // The gate is asked as if the record were already published: any
            // remaining reason refuses the decision.
            $candidate = clone $record;
            $candidate->setRawAttributes(['status' => $record::STATUS_PUBLISHED] + $record->getAttributes(), false);
            $reasons = $this->gate->evaluate($candidate, PublicationPermission::SCOPE_WEB_PAGE)->reasons;
            if ($reasons !== []) {
                throw new RuntimeException('Publication refused: '.implode(', ', $reasons));
            }

            $now = now();
            DB::table($record->getTable())->where('id', $record->getKey())->update([
                'status' => $record::STATUS_PUBLISHED,
                'published_at' => $now,
                'updated_at' => $now,
            ]);

            return $this->journal($type, $id, EditorialDecision::PUBLISH, $record->status, $record::STATUS_PUBLISHED, $person, $reason, []);
        });
    }

    public function withdraw(string $type, int $id, string $person, string $reason): EditorialDecision
    {
        $this->assertPerson($person);
        $this->assertReason($reason);

        return DB::transaction(function () use ($type, $id, $person, $reason) {
            $record = $this->lockedRecord($type, $id);
            if ($record->status !== $record::STATUS_PUBLISHED) {
                throw new RuntimeException("{$type} #{$id} is not published.");
            }
            $gateReasons = $this->gate->evaluate($record, PublicationPermission::SCOPE_WEB_PAGE)->reasons;

            DB::table($record->getTable())->where('id', $record->getKey())->update([
                'status' => $record::STATUS_WITHDRAWN,
                'updated_at' => now(),
            ]);

            return $this->journal($type, $id, EditorialDecision::WITHDRAW, $record->status, $record::STATUS_WITHDRAWN, $person, $reason, $gateReasons);
        });
    }

    public function latest(string $type, int $id): ?EditorialDecision
    {
        return EditorialDecision::query()
            ->where('publishable_type', $type)->where('publishable_id', $id)
            ->orderByDesc('id')->first();
    }

    private function lockedRecord(string $type, int $id): ArchiveRecipe|Recipe
    {
        $model = Publishable::modelFor($type);

        return $model::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  list<string>  $gateReasons
     */
    private function journal(string $type, int $id, string $action, string $from, string $to, string $person, string $reason, array $gateReasons): EditorialDecision
    {
        return EditorialDecision::create([
            'publishable_type' => $type,
            'publishable_id' => $id,
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'decided_by' => trim($person),
            'reason' => trim($reason),
            'gate_reasons' => $gateReasons,
            'supersedes_id' => $this->latest($type, $id)?->id,
        ]);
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
