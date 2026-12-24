<?php

namespace App\Seo\Content;

use App\Models\ArchiveRecipe;
use App\Models\SeoAuditIssue;
use App\Models\SeoAuditRun;
use App\Seo\Search\SearchOpportunities;
use App\Support\Catalog\CatalogDirectory;

/**
 * What an editor needs about one record's search presence, on its admin
 * page: how it appears in results (title, description), whether it carries
 * Recipe markup and why not, its findings in the last audit, the internal
 * hubs that link to it, and the intent its title answers.
 */
final class RecordSeoPanel
{
    /**
     * @return array<string, mixed>
     */
    public static function for(ArchiveRecipe $recipe): array
    {
        [$ingredients, $steps] = $recipe->shownLines();
        $fit = RecipeMarkupQuality::fitForRecipeMarkup($ingredients, $steps);
        $run = SeoAuditRun::query()->where('status', SeoAuditRun::STATUS_COMPLETED)->orderByDesc('id')->first();
        $url = $recipe->url();
        $issues = $run === null ? collect() : SeoAuditIssue::query()->where('seo_audit_run_id', $run->id)
            ->where(fn ($q) => $q->where('subject_key', 'archive_recipe:'.$recipe->id)->orWhere('subject_key', $url))
            ->orderBy('id')->limit(30)->get(['check_code', 'severity', 'description', 'recommendation']);
        $title = $recipe->publicTitle();

        return [
            'title' => $title,
            'title_length' => mb_strlen($title),
            'description' => $recipe->metaDescription(),
            'description_length' => mb_strlen($recipe->metaDescription()),
            'url' => $url,
            'markup' => $fit ? 'Recipe markup is output (when the gate allows structured data).'
                : 'No Recipe markup: '.($steps === [] ? 'no steps.' : RecipeMarkupQuality::fragmentCount($ingredients).' of '.count($ingredients).' ingredient lines read as pieces of sentences — an approved edition with real lines brings it back.'),
            'markup_fit' => $fit,
            'cuisine_hub' => CatalogDirectory::urlFor($recipe->culture),
            'collection_hub' => $recipe->collectionUrl(),
            'intent' => SearchOpportunities::intent($title),
            'audit_run' => $run?->id,
            'issues' => $issues,
        ];
    }
}
