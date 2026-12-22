<?php

namespace App\Content\Registry\Sources;

use App\Content\Registry\SourceFields;
use App\Content\Registry\SourceItem;
use App\Models\ContentRegistryEntry as E;
use App\Models\Recipe;

/**
 * The 790 legacy recipes of the old site. Their origin (a TheMealDB copy)
 * is NOT VERIFIED (O-7), so none is cleared for rights; each is analysed but
 * no draft is made.
 */
final class LegacyRecipeSource implements Source
{
    public function type(): string
    {
        return E::LEGACY;
    }

    public function unavailable(): ?string
    {
        return null;
    }

    public function items(): iterable
    {
        foreach (Recipe::query()->with('ingredients')->orderBy('id')->lazyById(500) as $r) {
            yield $this->make($r);
        }
    }

    public function item(string $key): ?SourceItem
    {
        $r = Recipe::query()->with('ingredients')->find((int) $key);

        return $r ? $this->make($r) : null;
    }

    private function make(Recipe $r): SourceItem
    {
        $ingredients = $r->ingredients->map(fn ($i) => trim((string) ($i->raw ?: trim($i->quantity.' '.$i->name))))->filter()->values()->all();
        $steps = $r->instructionSteps();
        $checksum = hash('sha256', json_encode([$r->id, $r->title, $r->ingredients_raw, $r->instructions, $ingredients], JSON_UNESCAPED_UNICODE));
        $reasons = ['origin_not_verified:O-7', 'license:'.($r->license ?: 'unknown')];
        $status = count($ingredients) < 2 || $steps === [] ? E::DATA_INCOMPLETE : E::RIGHTS_UNRESOLVED;
        if ($status === E::DATA_INCOMPLETE) {
            array_unshift($reasons, 'ingredients:'.count($ingredients), $steps === [] ? 'no_steps' : 'steps:'.count($steps));
        }

        return new SourceItem(
            E::LEGACY, (string) $r->id, $checksum, (string) $r->title, $ingredients, $steps, $status, $reasons,
            recipeId: $r->id, collection: 'legacy', origin: $r->source_name ?: 'legacy site (TheMealDB, NOT VERIFIED)',
            sourceUrl: SourceFields::legacyUrl($r), extra: ['license' => (string) $r->license],
        );
    }
}
