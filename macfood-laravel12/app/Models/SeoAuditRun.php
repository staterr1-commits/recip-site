<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One run of the local technical SEO auditor (php artisan seo:audit).
 */
class SeoAuditRun extends Model
{
    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'status', 'algorithm_version', 'started_at', 'finished_at', 'pages_checked', 'records_checked',
        'critical_count', 'warning_count', 'info_count', 'not_verified_count', 'options', 'error',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'options' => 'array',
            'pages_checked' => 'integer',
            'records_checked' => 'integer',
            'critical_count' => 'integer',
            'warning_count' => 'integer',
            'info_count' => 'integer',
            'not_verified_count' => 'integer',
        ];
    }

    public function issues(): HasMany
    {
        return $this->hasMany(SeoAuditIssue::class);
    }
}
