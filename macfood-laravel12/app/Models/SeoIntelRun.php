<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One run of the SEO Intelligence analysis (php artisan seo:intel:analyze)
 * over one completed E1 audit run. Never deleted.
 */
class SeoIntelRun extends Model
{
    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'status', 'algorithm_version', 'source_channel', 'audit_run_id', 'created_count', 'seen_count',
        'regression_count', 'verified_count', 'skipped_count', 'not_verified', 'error', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'not_verified' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'audit_run_id' => 'integer',
            'created_count' => 'integer',
            'seen_count' => 'integer',
            'regression_count' => 'integer',
            'verified_count' => 'integer',
            'skipped_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('SEO intelligence runs are history and are never deleted.');
        });
    }

    public function auditRun(): BelongsTo
    {
        return $this->belongsTo(SeoAuditRun::class, 'audit_run_id');
    }
}
