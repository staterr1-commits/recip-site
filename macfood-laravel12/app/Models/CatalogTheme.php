<?php

namespace App\Models;

use App\Support\Publication\PublicationGate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * An editorial themed collection of archive recipes. Publishing a theme does
 * not publish any recipe: its recipes are always filtered by the
 * publication gate, and a theme without a visible recipe is not shown.
 */
class CatalogTheme extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_PUBLISHED];

    protected $fillable = ['slug', 'title', 'summary', 'intro', 'position'];

    protected function casts(): array
    {
        return ['published_at' => 'datetime', 'position' => 'integer'];
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function recipes(): BelongsToMany
    {
        return $this->belongsToMany(ArchiveRecipe::class, 'catalog_theme_items')
            ->withPivot('position')->withTimestamps()
            ->orderByPivot('position')->orderBy('archive_recipes.title');
    }

    /** Published themes that have at least one recipe the gate shows in listings. */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('catalog_themes.status', self::STATUS_PUBLISHED)
            ->whereHas('recipes', fn (Builder $q) => PublicationGate::applyVisibility($q, PublicationPermission::SCOPE_LISTING));
    }

    /** Visible recipes of this theme (gate applied). */
    public function visibleRecipes()
    {
        return PublicationGate::applyVisibility($this->recipes()->getQuery(), PublicationPermission::SCOPE_LISTING);
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    public function url(): string
    {
        return route('themes.show', $this);
    }
}
