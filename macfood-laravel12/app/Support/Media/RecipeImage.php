<?php

namespace App\Support\Media;

use App\Models\MediaAsset;
use App\Models\MediaAttachment;
use App\Seo\Alt\AltWorkflow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * The image a recipe page may show: the primary attachment, only if the
 * asset is displayable (local file, licence or credit, permission granted)
 * AND has an approved ALT text. Otherwise null, and the page shows the
 * placeholder. Nothing is ever substituted.
 */
final class RecipeImage
{
    public function __construct(
        public readonly MediaAsset $asset,
        public readonly string $url,
        public readonly string $alt,
    ) {}

    public static function for(Model $recipe): ?self
    {
        $attachment = MediaAttachment::query()
            ->where('attachable_type', $recipe->getMorphClass())
            ->where('attachable_id', $recipe->getKey())
            ->where('role', MediaAttachment::ROLE_PRIMARY)
            ->orderBy('position')
            ->with('asset')
            ->first();
        $asset = $attachment?->asset;
        if ($asset === null || ! $asset->isDisplayable()) {
            return null;
        }
        $alt = AltWorkflow::currentAlt($asset);
        if ($alt === null || trim($alt) === '') {
            return null;
        }

        return new self($asset, Storage::disk($asset->storage_disk ?: 'public')->url($asset->storage_path), $alt);
    }
}
