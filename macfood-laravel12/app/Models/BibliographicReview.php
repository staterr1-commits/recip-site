<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * One bibliographic decision. Append-only. A process may only propose
 * (decision "unverified"); "verified" and "conflict" need a person.
 */
class BibliographicReview extends Model
{
    use AppendOnly;

    public const VERIFIED = 'verified';

    public const UNVERIFIED = 'unverified';

    public const CONFLICT = 'conflict';

    public const DECISIONS = [self::VERIFIED, self::UNVERIFIED, self::CONFLICT];

    public const FIELDS = ['edition_year', 'title_full', 'author', 'publisher', 'place_of_publication', 'edition_statement', 'first_published_year_stated', 'digitised_on'];

    protected $fillable = [
        'source_id', 'field', 'decision', 'decided_value', 'rationale', 'evidence_ids',
        'reviewer_type', 'reviewer', 'reviewed_at', 'supersedes_id',
    ];

    protected function casts(): array
    {
        return ['evidence_ids' => 'array', 'reviewed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $review): void {
            if (! in_array($review->decision, self::DECISIONS, true)) {
                throw new InvalidArgumentException("Unknown bibliographic decision \"{$review->decision}\".");
            }
            if (! in_array($review->field, self::FIELDS, true)) {
                throw new InvalidArgumentException("Unknown bibliographic field \"{$review->field}\".");
            }
            if (! in_array($review->reviewer_type, ['person', 'process'], true) || trim((string) $review->reviewer) === '') {
                throw new InvalidArgumentException('A bibliographic decision needs an identified reviewer.');
            }
            if ($review->reviewer_type === 'process' && $review->decision !== self::UNVERIFIED) {
                throw new InvalidArgumentException('A process may only propose: its decision must be "unverified".');
            }
            if (trim((string) $review->rationale) === '') {
                throw new InvalidArgumentException('A bibliographic decision needs a rationale.');
            }
        });
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(BibliographicSource::class, 'source_id');
    }
}
