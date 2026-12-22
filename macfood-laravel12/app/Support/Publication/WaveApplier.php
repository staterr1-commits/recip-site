<?php

namespace App\Support\Publication;

use App\Models\ArchiveRecipe;
use App\Models\PublicationPermission;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Applies a reviewed wave manifest on behalf of a named person: for each
 * record, grant the publication permission and publish it editorially —
 * through the existing services, which refuse unless the gate has no other
 * objection (demo block, integrity, rights cleared by a person in every
 * required jurisdiction). Nothing is forced and nothing is derived.
 *
 * The person must quote the manifest's SHA-256 (they approve exactly that
 * list). A record whose source changed since the manifest is skipped. Each
 * record is its own transaction: a refused record leaves no permission.
 */
final class WaveApplier
{
    public function __construct(private readonly PublicationPermissions $permissions, private readonly EditorialDecisions $editorial, private readonly PublicationGate $gate) {}

    /** @return array{published: list<int>, refused: array<int, string>, already: list<int>} */
    public function apply(string $manifestJson, string $quotedSha256, string $person, string $reason, bool $dryRun = false): array
    {
        if (! hash_equals(hash('sha256', $manifestJson), strtolower(trim($quotedSha256)))) {
            throw new InvalidArgumentException('The quoted SHA-256 is not the SHA-256 of this manifest: nothing applied.');
        }
        $doc = json_decode($manifestJson, true);
        if (($doc['format'] ?? null) !== 'macfood-publication-wave/v1' || ! is_array($doc['items'] ?? null)) {
            throw new InvalidArgumentException('Not a macfood-publication-wave/v1 manifest.');
        }

        $out = ['published' => [], 'refused' => [], 'already' => []];
        foreach ($doc['items'] as $item) {
            $id = (int) $item['archive_recipe_id'];
            try {
                DB::transaction(function () use ($id, $item, $person, $reason, $dryRun, &$out) {
                    $r = ArchiveRecipe::query()->lockForUpdate()->find($id);
                    if ($r === null) {
                        throw new \RuntimeException('record_missing');
                    }
                    if ($r->record_sha256 !== $item['record_sha256']) {
                        throw new \RuntimeException('source_changed_since_manifest');
                    }
                    if ($this->gate->evaluate($r)->allowed) {
                        $out['already'][] = $id;

                        return;
                    }
                    $current = $this->permissions->current(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id);
                    if ($current?->status !== PublicationPermission::GRANTED) {
                        $this->permissions->grant(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id, $person, $reason);
                    }
                    if ($r->status !== $r::STATUS_PUBLISHED) {
                        $this->editorial->publish(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id, $person, $reason);
                    }
                    $reasons = $this->gate->evaluate($r->fresh())->reasons;
                    if ($reasons !== []) {
                        throw new \RuntimeException('Publication refused: '.implode(', ', $reasons));
                    }
                    $out['published'][] = $id;
                    if ($dryRun) {
                        throw new DryRunRollback;
                    }
                });
            } catch (DryRunRollback) {
                // counted as published; rolled back
            } catch (Throwable $e) {
                $out['refused'][$id] = mb_substr($e->getMessage(), 0, 300);
            }
        }

        return $out;
    }
}

/** @internal */
final class DryRunRollback extends \RuntimeException {}
