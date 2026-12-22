<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only log of the ALT workflow. */
class SeoAltEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['media_asset_id', 'seo_alt_text_id', 'event', 'actor', 'details'];

    protected function casts(): array
    {
        return ['details' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('seo_alt_events is append-only.'));
        static::deleting(fn () => throw new \LogicException('seo_alt_events is append-only.'));
    }
}
