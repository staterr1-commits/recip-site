<?php

namespace App\Content\Registry\Sources;

use App\Content\Registry\DemoKeys;
use App\Content\Registry\SourceFields;
use App\Content\Registry\SourceItem;
use App\Models\ArchiveRecipe;
use App\Models\ContentRegistryEntry as E;
use App\Support\Archive\CatalogRecord;

/**
 * The imported open-recipe-archive (31 collections; text from archive.org
 * and Project Gutenberg scans). Status from the data already decided:
 * exclusions, duplicates, rights groups, review flags, completeness.
 */
final class ArchiveSource implements Source
{
    public function __construct(private readonly array $cfg, private readonly ?DemoKeys $demo = null) {}

    public function type(): string
    {
        return E::ARCHIVE;
    }

    public function unavailable(): ?string
    {
        return null;
    }

    public function items(): iterable
    {
        foreach (ArchiveRecipe::query()->orderBy('id')->lazyById(1000) as $r) {
            yield $this->make($r);
        }
    }

    public function item(string $key): ?SourceItem
    {
        $r = ArchiveRecipe::query()->find((int) $key);

        return $r ? $this->make($r) : null;
    }

    private function make(ArchiveRecipe $r): SourceItem
    {
        [$status, $reasons] = $this->status($r);
        $src = SourceFields::of($r);
        $host = parse_url((string) $src['url'], PHP_URL_HOST) ?: null;

        return new SourceItem(
            E::ARCHIVE, (string) $r->id, $r->record_sha256, $r->displayTitle(),
            $r->ingredientLines(), $r->directionSteps(), $status, $reasons,
            archiveRecipeId: $r->id, collection: $r->collection, origin: $src['title'],
            sourceUrl: $src['url'], culture: $r->culture,
            extra: ['host' => $host, 'rights_group' => (int) $r->rights_group, 'content_policy' => $r->content_policy],
            model: $r,
        );
    }

    /** @return array{0: string, 1: list<string>} */
    private function status(ArchiveRecipe $r): array
    {
        if ($this->demo?->unavailable === null && $this->demo?->matches($r->collection, $r->source_slug, $r->record_sha256)) {
            return [E::REJECTED, ['demo_record:DEC-02', 'never_to_be_published']];
        }
        if ($r->exclusion_reason === 'exact_duplicate' || $r->duplicate_of_id !== null) {
            return [E::DUPLICATE, array_values(array_filter(['exact_duplicate_of:'.($r->duplicate_of_id ?? '?'), $r->duplicate_group ? 'group:'.$r->duplicate_group : null]))];
        }
        if ($r->exclusion_reason !== null) {
            return [E::REJECTED, ['catalog_excluded:'.$r->exclusion_reason]];
        }
        if ($r->content_policy !== CatalogRecord::FULL_TEXT || $r->isMetadataOnly()) {
            return [E::RIGHTS_UNRESOLVED, ['metadata_only:rights_group_'.$r->rights_group, 'text_not_usable_until_edition_confirmed']];
        }
        $ing = count($r->ingredientLines());
        $steps = count($r->directionSteps());
        if ($ing < $this->cfg['source']['min_ingredients'] || $steps < $this->cfg['source']['min_steps']) {
            $why = array_values(array_filter([$ing < $this->cfg['source']['min_ingredients'] ? "ingredients:{$ing}" : null, $steps < $this->cfg['source']['min_steps'] ? 'no_steps' : null]));
            foreach ((array) $r->incomplete_reasons as $x) {
                $why[] = 'archive:'.(is_string($x) ? $x : json_encode($x));
            }

            return [E::DATA_INCOMPLETE, $why];
        }
        if (! in_array((int) $r->rights_group, $this->cfg['source']['rights_groups'], true)) {
            return [E::RIGHTS_UNRESOLVED, ['rights_group_'.$r->rights_group.':eu_status_not_established']];
        }
        if ((bool) $r->needs_review) {
            $flags = array_slice(array_map(fn ($f) => 'flag:'.(is_string($f) ? $f : json_encode($f)), (array) $r->quality_flags), 0, 6);

            return [E::NEEDS_REVIEW, $flags ?: ['needs_review']];
        }

        return [E::READY, []];
    }
}
