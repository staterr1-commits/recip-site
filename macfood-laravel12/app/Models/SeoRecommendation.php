<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * An evidence-based SEO recommendation. The evidence, its hash, the first
 * audit run and the deduplication keys are fixed when it is created; only the
 * workflow fields may change afterwards. Never deleted.
 */
class SeoRecommendation extends Model
{
    public const STATUS_NEW = 'NEW';

    public const STATUS_REVIEWED = 'REVIEWED';

    public const STATUS_APPROVED = 'APPROVED';

    public const STATUS_REJECTED = 'REJECTED';

    public const STATUS_DONE = 'DONE';

    public const STATUSES = [self::STATUS_NEW, self::STATUS_REVIEWED, self::STATUS_APPROVED, self::STATUS_REJECTED, self::STATUS_DONE];

    /** Statuses in which a recommendation is open (holds its open_key). */
    public const OPEN_STATUSES = [self::STATUS_NEW, self::STATUS_REVIEWED, self::STATUS_APPROVED];

    /** Allowed status changes; nothing leaves DONE or REJECTED. */
    public const TRANSITIONS = [
        self::STATUS_NEW => [self::STATUS_REVIEWED, self::STATUS_REJECTED],
        self::STATUS_REVIEWED => [self::STATUS_APPROVED, self::STATUS_REJECTED],
        self::STATUS_APPROVED => [self::STATUS_DONE, self::STATUS_REJECTED],
        self::STATUS_REJECTED => [],
        self::STATUS_DONE => [],
    ];

    public const RULE_CRITICAL = 'e1_critical';

    public const RULE_WARNING = 'e1_warning';

    public const RULE_REGRESSION = 'regression_after_done';

    public const PRIORITY_P1 = 'P1';

    public const PRIORITY_P2 = 'P2';

    public const CONFIDENCE_CONFIRMED = 'confirmed';

    public const VERIFICATION_CONFIRMED = 'confirmed';

    public const VERIFICATION_NOT_VERIFIED = 'not_verified';

    public const VERIFICATION_FAILED = 'failed';

    /** Where the evidence of a recommendation comes from. E2.1 uses only seo_audit. */
    public const CHANNEL_SEO_AUDIT = 'seo_audit';

    /** Reserved for later stages (search data, E6 social trends and content); not used in E2.1. */
    public const FUTURE_CHANNELS = ['search', 'social_trend', 'content_repurpose'];

    /** Subject type of a finding that names no page or record: one recommendation per check code. */
    public const SUBJECT_CHECK_CODE = 'check_code';

    /** Fields fixed at creation. */
    public const IMMUTABLE = [
        'source_channel', 'rule_code', 'rule_version', 'priority', 'confidence', 'check_group', 'check_code', 'severity',
        'subject_type', 'subject_key', 'issue_key', 'dedupe_key', 'evidence', 'evidence_hash', 'problem', 'proposed_action',
        'first_audit_run_id', 'intel_run_id', 'previous_recommendation_id', 'created_at',
    ];

    protected $fillable = [
        'source_channel', 'rule_code', 'rule_version', 'priority', 'confidence', 'status', 'check_group', 'check_code',
        'severity', 'subject_type', 'subject_key', 'issue_key', 'dedupe_key', 'open_key', 'evidence', 'evidence_hash',
        'problem', 'proposed_action', 'first_audit_run_id', 'last_seen_audit_run_id', 'intel_run_id',
        'previous_recommendation_id', 'verification', 'verified_audit_run_id', 'reviewed_by', 'reviewed_at',
        'decided_by', 'decided_at', 'done_by', 'done_at',
    ];

    protected function casts(): array
    {
        return [
            'evidence' => 'array',
            'first_audit_run_id' => 'integer',
            'last_seen_audit_run_id' => 'integer',
            'intel_run_id' => 'integer',
            'previous_recommendation_id' => 'integer',
            'verified_audit_run_id' => 'integer',
            'reviewed_at' => 'datetime',
            'decided_at' => 'datetime',
            'done_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $recommendation): void {
            $changed = array_intersect(array_keys($recommendation->getDirty()), self::IMMUTABLE);
            if ($changed !== []) {
                throw new LogicException('Fixed fields of a recommendation cannot change: '.implode(', ', $changed));
            }
        });
        static::deleting(function (): void {
            throw new LogicException('Recommendations are history and are never deleted.');
        });
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function events(): HasMany
    {
        return $this->hasMany(SeoRecommendationEvent::class, 'recommendation_id');
    }

    public function previous(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_recommendation_id');
    }
}
