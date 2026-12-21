<?php

namespace App\Seo\Audit;

use App\Models\ArchiveRecipe;
use App\Models\PublicationPermission;
use App\Models\Recipe;

/**
 * What the publication gate allows, read once per run with the gate's own SQL
 * rule (PublicationGate::applyVisibility through visibleOnSite). Read-only.
 */
final class GateSnapshot
{
    /** @var array<string, array<string, array<int, true>>> type => scope => id => true */
    private array $allowed = [];

    public static function read(): self
    {
        $snapshot = new self;
        foreach (PublicationPermission::SCOPES as $scope) {
            $snapshot->allowed[PublicationPermission::TYPE_RECIPE][$scope] = array_fill_keys(
                Recipe::query()->visibleOnSite($scope)->pluck('recipes.id')->map(fn ($id) => (int) $id)->all(), true);
            $snapshot->allowed[PublicationPermission::TYPE_ARCHIVE_RECIPE][$scope] = array_fill_keys(
                ArchiveRecipe::query()->visibleOnSite($scope)->pluck('archive_recipes.id')->map(fn ($id) => (int) $id)->all(), true);
        }

        return $snapshot;
    }

    public function allows(string $type, int $id, string $scope): bool
    {
        return isset($this->allowed[$type][$scope][$id]);
    }

    /**
     * A record belongs in the sitemap (and may be indexed) only when the gate
     * allows both its page and the sitemap, as SeoController lists it.
     */
    public function indexable(string $type, int $id): bool
    {
        return $this->allows($type, $id, PublicationPermission::SCOPE_WEB_PAGE)
            && $this->allows($type, $id, PublicationPermission::SCOPE_SITEMAP);
    }

    /**
     * @return list<int>
     */
    public function ids(string $type, string $scope): array
    {
        return array_keys($this->allowed[$type][$scope] ?? []);
    }
}
