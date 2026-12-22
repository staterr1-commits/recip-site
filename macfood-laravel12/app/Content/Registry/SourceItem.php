<?php

namespace App\Content\Registry;

use App\Models\ArchiveRecipe;

/**
 * One material as a source gives it: identity, origin, checksum, its text
 * and the status the source data already implies (before the pipeline).
 */
final class SourceItem
{
    /**
     * @param  list<string>  $ingredients
     * @param  list<string>  $steps
     * @param  list<string>  $reasons
     */
    public function __construct(
        public readonly string $sourceType,
        public readonly string $sourceKey,
        public readonly string $checksum,
        public readonly string $title,
        public readonly array $ingredients,
        public readonly array $steps,
        public readonly string $baseStatus,
        public readonly array $reasons,
        public readonly ?int $archiveRecipeId = null,
        public readonly ?int $recipeId = null,
        public readonly ?string $collection = null,
        public readonly ?string $origin = null,
        public readonly ?string $sourceUrl = null,
        public readonly ?string $culture = null,
        public readonly array $extra = [],
        public readonly ?ArchiveRecipe $model = null,
    ) {}

    /**
     * The record the pipeline stages read. For the archive it is the real
     * model; for other sources an unsaved model that is never stored.
     */
    public function record(): ArchiveRecipe
    {
        if ($this->model !== null) {
            return $this->model;
        }
        if ($this->archiveRecipeId !== null) {
            return ArchiveRecipe::query()->findOrFail($this->archiveRecipeId);
        }
        $r = new ArchiveRecipe;
        $r->forceFill([
            'id' => 0,
            'collection' => $this->collection ?? $this->sourceType,
            'culture' => $this->culture,
            'source_slug' => $this->sourceKey,
            'record_sha256' => $this->checksum,
            'title' => $this->title,
            'title_original' => $this->title,
            'ingredients' => $this->ingredients,
            'directions' => $this->steps,
            'rights_group' => 0,
            'text_layer' => (string) ($this->extra['text_layer'] ?? ''),
            'content_policy' => 'full_text',
            'status' => 'draft',
        ] + SourceFields::standIn($this->origin, $this->sourceUrl, $this->extra));
        $r->exists = false;

        return $r;
    }
}
