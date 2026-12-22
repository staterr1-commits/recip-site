<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class MediaAttachment extends Model
{
    public const ROLE_PRIMARY = 'primary';

    public const ROLE_GALLERY = 'gallery';

    protected $fillable = ['media_asset_id', 'attachable_type', 'attachable_id', 'role', 'position'];

    public function asset(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'media_asset_id');
    }

    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }
}
