<?php

namespace App\Content\Pipeline;

use App\Models\ArchiveRecipe;
use App\Support\Archive\CatalogRecord;
use App\Support\Publication\DemoBlocklist;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;

/**
 * Stage 1: archive records that may be used as a source. Rights group from
 * config (1 = public domain in the US and the EU), full text, review closed,
 * not excluded, not a duplicate, not a demo record, no edition yet, enough
 * ingredients and steps. Reads only.
 */
final class SourceSelector
{
    public function __construct(private readonly array $cfg) {}

    /**
     * @param  bool  $skipDone  leave out records already refused by an earlier
     *                          stored run (re-run them with $retry)
     * @param  string|null  $retry  null, "errors" (only items that failed with an
     *                              error) or "rejected" (every refused item)
     */
    public function query(array $ids = [], ?string $collection = null, bool $skipDone = false, ?string $retry = null): Builder
    {
        $q = ArchiveRecipe::query()
            ->whereIn('rights_group', $this->cfg['source']['rights_groups'])
            ->where('content_policy', CatalogRecord::FULL_TEXT)
            ->where('needs_review', false)
            ->whereNull('exclusion_reason')
            ->whereNull('duplicate_of_id')
            ->where('integrity_status', '<>', 'failed')
            ->whereDoesntHave('editions')
            ->orderBy('id');
        if (DemoBlocklist::isAvailable()) {
            DemoBlocklist::constrain($q, 'archive_recipes');
        }
        // The content registry may have found the text to be a duplicate of
        // another record (exact or near, across sources), or a demonstration
        // record (DEC-02): never draft those.
        if (self::registryExists()) {
            $q->whereNotIn('id', fn ($sub) => $sub->select('archive_recipe_id')->from('content_registry')
                ->whereIn('status', ['DUPLICATE', 'REJECTED_WITH_REASON'])->whereNotNull('archive_recipe_id'));
        }
        if ($skipDone && $retry !== 'rejected') {
            $q->whereNotIn('id', function ($sub) use ($retry) {
                $sub->select('archive_recipe_id')->from('content_pipeline_items')->where('status', 'rejected');
                if ($retry === 'errors') {
                    $sub->where('reasons', 'not like', '%"error:%');
                }
            });
        }
        if ($ids !== []) {
            $q->whereIn('id', $ids);
        }
        if ($collection !== null) {
            $q->where('collection', $collection);
        }

        return $q;
    }

    private static function registryExists(): bool
    {
        return Schema::hasTable('content_registry');
    }

    /** Why a record is not usable as a source ([] when it is). @return list<string> */
    public function refusals(ArchiveRecipe $r): array
    {
        $out = [];
        if (count($r->ingredientLines()) < $this->cfg['source']['min_ingredients']) {
            $out[] = 'too_few_ingredients';
        }
        if (count($r->directionSteps()) < $this->cfg['source']['min_steps']) {
            $out[] = 'no_steps';
        }
        $chars = mb_strlen(implode("\n", [...$r->ingredientLines(), ...$r->directionSteps()]));
        if ($chars > $this->cfg['source']['max_chars']) {
            $out[] = 'too_long';
        }

        return $out;
    }

    /** @return LazyCollection<int, ArchiveRecipe> */
    public function candidates(int $limit, array $ids = [], ?string $collection = null, bool $skipDone = false, ?string $retry = null): LazyCollection
    {
        return $this->query($ids, $collection, $skipDone, $retry)->reorder()->lazyById(500)->take($limit);
    }
}
