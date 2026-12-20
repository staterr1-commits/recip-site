<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * One editorial decision (publish or withdraw) about one recipe, made by an
 * identified person. Append-only: never edited or deleted; the newest row of a
 * record is the latest decision. Written only by EditorialDecisions.
 */
class EditorialDecision extends Model
{
    use AppendOnly;

    public const PUBLISH = 'publish';

    public const WITHDRAW = 'withdraw';

    public const ACTIONS = [self::PUBLISH, self::WITHDRAW];

    protected $fillable = [
        'publishable_type', 'publishable_id', 'action', 'from_status', 'to_status',
        'decided_by', 'reason', 'gate_reasons', 'supersedes_id',
    ];

    protected function casts(): array
    {
        return ['gate_reasons' => 'array', 'publishable_id' => 'integer'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $d): void {
            if (! in_array($d->action, self::ACTIONS, true)) {
                throw new InvalidArgumentException("Unknown editorial action \"{$d->action}\".");
            }
            if (! in_array($d->publishable_type, PublicationPermission::TYPES, true)) {
                throw new InvalidArgumentException("Unknown publishable type \"{$d->publishable_type}\".");
            }
            if (trim((string) $d->decided_by) === '' || trim((string) $d->reason) === '') {
                throw new InvalidArgumentException('An editorial decision needs an identified person and a reason.');
            }
        });
    }
}
