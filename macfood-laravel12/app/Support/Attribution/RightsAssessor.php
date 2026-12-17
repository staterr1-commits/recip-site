<?php

namespace App\Support\Attribution;

use App\Models\RightsAssessment;
use App\Models\RightsComponent;
use App\Support\Publication\PublicationGate;
use App\Support\Publication\PublicationPermissions;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only writer of rights_assessments. A decision is appended and supersedes
 * the current one for the same component and jurisdiction. When the status
 * changes (or a decision is revoked) every publication permission that relied
 * on the old decision is blocked.
 *
 * Nothing here looks at dates of death, edition years or the licence of a
 * digital copy: a status is exactly what the decision maker wrote.
 */
final class RightsAssessor
{
    public function __construct(private readonly PublicationPermissions $permissions) {}

    /**
     * @param  list<int>  $evidenceIds
     */
    public function assess(
        RightsComponent $component,
        string $jurisdiction,
        string $status,
        string $basis,
        ?string $basisText,
        string $decidedByType,
        string $decidedBy,
        ?string $licenseId = null,
        array $evidenceIds = [],
        ?CarbonInterface $validFrom = null,
        ?CarbonInterface $validUntil = null,
    ): RightsAssessment {
        if ($validFrom && $validUntil && $validUntil->lte($validFrom)) {
            throw new InvalidArgumentException('valid_until must be after valid_from.');
        }

        return DB::transaction(function () use ($component, $jurisdiction, $status, $basis, $basisText, $decidedByType, $decidedBy, $licenseId, $evidenceIds, $validFrom, $validUntil) {
            $current = PublicationGate::currentAssessment($component->id, $jurisdiction);

            $new = RightsAssessment::create([
                'component_id' => $component->id,
                'jurisdiction' => $jurisdiction,
                'status' => $status,
                'basis' => $basis,
                'basis_text' => $basisText,
                'license_id' => $licenseId,
                'evidence_ids' => array_values(array_map('intval', $evidenceIds)),
                'decided_by_type' => $decidedByType,
                'decided_by' => $decidedBy,
                'decided_at' => now(),
                'valid_from' => $validFrom,
                'valid_until' => $validUntil,
                'supersedes_id' => $current?->id,
            ]);

            if ($current !== null && $current->status !== $new->status) {
                $this->permissions->blockDependentsOf($current, "Rights decision changed from {$current->status} to {$new->status}");
            }

            return $new;
        });
    }

    public function revoke(RightsAssessment $assessment, string $person, string $reason): RightsAssessment
    {
        if (trim($person) === '' || trim($reason) === '') {
            throw new InvalidArgumentException('Revoking a rights decision needs an identified person and a reason.');
        }
        if ($assessment->revoked_at !== null) {
            throw new InvalidArgumentException("Rights assessment #{$assessment->id} is already revoked.");
        }

        return DB::transaction(function () use ($assessment, $person, $reason) {
            $assessment->revoked_at = now();
            $assessment->revoked_by = $person;
            $assessment->revoked_reason = $reason;
            $assessment->save();

            $this->permissions->blockDependentsOf($assessment, 'Rights decision revoked: '.$reason);

            return $assessment;
        });
    }
}
