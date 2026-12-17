<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * A legal decision on one rights component for one jurisdiction. Append-only:
 * the only change allowed is filling the revocation fields once.
 *
 * "cleared" needs an identified person, a basis other than "none" and a
 * written basis_text. No code computes it from dates (see RightsNotDerivedTest).
 */
class RightsAssessment extends Model
{
    use AppendOnly;

    public const UNDETERMINED = 'undetermined';

    public const PENDING_REVIEW = 'pending_review';

    public const CLEARED = 'cleared';

    public const RESTRICTED = 'restricted';

    public const REJECTED = 'rejected';

    public const STATUSES = [self::UNDETERMINED, self::PENDING_REVIEW, self::CLEARED, self::RESTRICTED, self::REJECTED];

    public const JURISDICTIONS = ['US', 'EU', 'UA', 'GLOBAL'];

    public const BASES = ['public_domain_assessed', 'license', 'permission', 'own_work', 'none'];

    protected $fillable = [
        'component_id', 'jurisdiction', 'status', 'basis', 'basis_text', 'license_id', 'evidence_ids',
        'decided_by_type', 'decided_by', 'decided_at', 'valid_from', 'valid_until', 'supersedes_id',
    ];

    protected function casts(): array
    {
        return [
            'evidence_ids' => 'array',
            'decided_at' => 'datetime',
            'valid_from' => 'datetime',
            'valid_until' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    protected function appendOnlyServiceColumns(): array
    {
        return ['revoked_at', 'revoked_by', 'revoked_reason'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $a): void {
            if (! in_array($a->status, self::STATUSES, true)) {
                throw new InvalidArgumentException("Unknown rights status \"{$a->status}\".");
            }
            if (! in_array($a->jurisdiction, self::JURISDICTIONS, true)) {
                throw new InvalidArgumentException("Unknown jurisdiction \"{$a->jurisdiction}\".");
            }
            if (! in_array($a->basis, self::BASES, true)) {
                throw new InvalidArgumentException("Unknown rights basis \"{$a->basis}\".");
            }
            if (! in_array($a->decided_by_type, ['person', 'process'], true) || trim((string) $a->decided_by) === '') {
                throw new InvalidArgumentException('A rights assessment needs an identified decision maker.');
            }
            if ($a->status === self::CLEARED) {
                if ($a->decided_by_type !== 'person') {
                    throw new InvalidArgumentException('Only a person can clear rights.');
                }
                if (trim((string) $a->basis_text) === '' || $a->basis === 'none') {
                    throw new InvalidArgumentException('Clearing rights needs a basis and a written basis_text.');
                }
            }
        });
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(RightsComponent::class, 'component_id');
    }

    /**
     * Cleared, not revoked and inside its validity window.
     */
    public function isEffectivelyCleared(?CarbonInterface $at = null): bool
    {
        $at ??= now();

        return $this->status === self::CLEARED
            && $this->revoked_at === null
            && ($this->valid_from === null || $this->valid_from->lte($at))
            && ($this->valid_until === null || $this->valid_until->gt($at));
    }
}
