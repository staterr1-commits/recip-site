<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only log of a recommendation: its creation, the runs that saw it
 * again, the verification of a fix and every status change made by a person.
 * A row is never changed or deleted.
 */
class SeoRecommendationEvent extends Model
{
    public const CREATED = 'created';

    public const SEEN = 'seen';

    public const VERIFICATION = 'verification';

    public const TRANSITION = 'transition';

    public const UPDATED_AT = null;

    protected $fillable = [
        'recommendation_id', 'event', 'from_status', 'to_status', 'actor', 'audit_run_id', 'intel_run_id', 'note', 'meta',
    ];

    protected function casts(): array
    {
        return ['meta' => 'array', 'recommendation_id' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Recommendation events are append-only.');
        });
        static::deleting(function (): void {
            throw new LogicException('Recommendation events are append-only.');
        });
    }

    public function recommendation(): BelongsTo
    {
        return $this->belongsTo(SeoRecommendation::class, 'recommendation_id');
    }
}
