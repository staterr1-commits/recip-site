<?php

namespace App\Support\Publication;

use App\Models\ArchiveRecipe;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * The two kinds of record that can be published, and how they are named in
 * publication_permissions.
 */
final class Publishable
{
    public static function typeOf(Model $model): string
    {
        return match (true) {
            $model instanceof ArchiveRecipe => PublicationPermission::TYPE_ARCHIVE_RECIPE,
            $model instanceof Recipe => PublicationPermission::TYPE_RECIPE,
            default => throw new InvalidArgumentException('Not a publishable record: '.$model::class),
        };
    }

    /**
     * @return class-string<Model>
     */
    public static function modelFor(string $type): string
    {
        return match ($type) {
            PublicationPermission::TYPE_ARCHIVE_RECIPE => ArchiveRecipe::class,
            PublicationPermission::TYPE_RECIPE => Recipe::class,
            default => throw new InvalidArgumentException("Unknown publishable type \"{$type}\"."),
        };
    }

    public static function find(string $type, int|string $id): Model
    {
        return self::modelFor($type)::query()->findOrFail($id);
    }
}
