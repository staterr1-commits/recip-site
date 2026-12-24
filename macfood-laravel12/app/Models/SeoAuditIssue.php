<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One finding of an SEO audit run. not_verified means the check could not be
 * done reliably; it is never a pass.
 */
class SeoAuditIssue extends Model
{
    public const CRITICAL = 'critical';

    public const WARNING = 'warning';

    public const INFO = 'info';

    public const NOT_VERIFIED = 'not_verified';

    public const SEVERITIES = [self::CRITICAL, self::WARNING, self::INFO, self::NOT_VERIFIED];

    public const GROUP_INDEXING = 'indexing';

    public const GROUP_ROBOTS_SITEMAP = 'robots_sitemap';

    public const GROUP_META = 'meta';

    public const GROUP_STRUCTURED_DATA = 'structured_data';

    public const GROUP_DUPLICATES = 'duplicates';

    public const GROUP_HEADINGS = 'headings';

    public const GROUP_LINKS = 'internal_links';

    public const GROUP_CONTENT = 'content';

    public const GROUPS = [self::GROUP_INDEXING, self::GROUP_ROBOTS_SITEMAP, self::GROUP_META, self::GROUP_STRUCTURED_DATA, self::GROUP_DUPLICATES,
        self::GROUP_HEADINGS, self::GROUP_LINKS, self::GROUP_CONTENT];

    public const UPDATED_AT = null;

    protected $fillable = [
        'seo_audit_run_id', 'check_group', 'check_code', 'severity', 'subject_type', 'subject_key',
        'description', 'recommendation', 'details',
    ];

    protected function casts(): array
    {
        return ['details' => 'array'];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(SeoAuditRun::class, 'seo_audit_run_id');
    }
}
