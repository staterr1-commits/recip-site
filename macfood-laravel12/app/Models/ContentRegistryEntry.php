<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One material of any source in the E8 content registry. */
class ContentRegistryEntry extends Model
{
    public const READY = 'READY';

    public const NEEDS_REVIEW = 'NEEDS_REVIEW';

    public const RIGHTS_UNRESOLVED = 'RIGHTS_UNRESOLVED';

    public const DATA_INCOMPLETE = 'DATA_INCOMPLETE';

    public const DUPLICATE = 'DUPLICATE';

    public const REJECTED = 'REJECTED_WITH_REASON';

    public const PROCESSED = 'PROCESSED';

    public const STATUSES = [self::READY, self::NEEDS_REVIEW, self::RIGHTS_UNRESOLVED, self::DATA_INCOMPLETE, self::DUPLICATE, self::REJECTED, self::PROCESSED];

    public const ARCHIVE = 'archive_recipe';

    public const LEGACY = 'legacy_recipe';

    public const GUTENBERG = 'gutenberg_candidate';

    protected $table = 'content_registry';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'reasons' => 'array', 'base_reasons' => 'array', 'field_status' => 'array', 'quality' => 'array', 'classification' => 'array',
            'duplicate' => 'array', 'analysis' => 'array', 'analysed_at' => 'datetime', 'processed_at' => 'datetime',
            'cycle' => 'array', 'cycle_complete' => 'boolean', 'cycled_at' => 'datetime',
        ];
    }
}
