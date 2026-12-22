<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One image: a local file or a reference to an external one, with its
 * origin, credit, licence and permission. Only "granted" images may be shown
 * or used in structured data; an external reference is never hotlinked.
 */
class MediaAsset extends Model
{
    public const PERMISSION_UNKNOWN = 'unknown';

    public const PERMISSION_PENDING = 'pending';

    public const PERMISSION_GRANTED = 'granted';

    public const PERMISSION_DENIED = 'denied';

    public const PERMISSIONS = [self::PERMISSION_UNKNOWN, self::PERMISSION_PENDING, self::PERMISSION_GRANTED, self::PERMISSION_DENIED];

    public const SOURCE_EXTERNAL = 'external_url';

    public const SOURCE_LOCAL = 'local_file';

    protected $fillable = [
        'kind', 'source_type', 'external_url', 'storage_disk', 'storage_path', 'file_sha256', 'mime',
        'width', 'height', 'origin', 'credit', 'license', 'license_url', 'permission_status',
        'permission_evidence', 'dedupe_key',
    ];

    protected function casts(): array
    {
        return ['width' => 'integer', 'height' => 'integer'];
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(MediaAttachment::class);
    }

    public function altTexts(): HasMany
    {
        return $this->hasMany(SeoAltText::class)->orderByDesc('id');
    }

    /**
     * May this image be displayed? Needs a granted permission, a licence or
     * credit on record, and a local file (external images are not hotlinked).
     */
    public function isDisplayable(): bool
    {
        return $this->permission_status === self::PERMISSION_GRANTED
            && $this->source_type === self::SOURCE_LOCAL
            && $this->storage_path !== null
            && ($this->license !== null || $this->credit !== null);
    }

    public function hasLocalFile(): bool
    {
        return $this->source_type === self::SOURCE_LOCAL && $this->storage_path !== null;
    }

    public static function dedupeKeyFor(string $sourceType, string $locator): string
    {
        return hash('sha256', $sourceType.'|'.$locator);
    }
}
