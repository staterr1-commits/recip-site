<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SeoAltText extends Model
{
    public const STATUS_PROPOSED = 'proposed';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_SUPERSEDED = 'superseded';

    public const ORIGIN_PROVIDER = 'provider';

    public const ORIGIN_MANUAL = 'manual';

    protected $fillable = [
        'media_asset_id', 'alt_text', 'language', 'origin', 'provider', 'model', 'image_sha256',
        'context', 'issues', 'status', 'created_by', 'reviewed_by', 'reviewed_at',
    ];

    protected function casts(): array
    {
        return ['context' => 'array', 'issues' => 'array', 'reviewed_at' => 'datetime'];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'media_asset_id');
    }
}
