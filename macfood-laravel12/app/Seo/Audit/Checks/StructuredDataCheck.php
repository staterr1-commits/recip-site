<?php

namespace App\Seo\Audit\Checks;

use App\Models\ArchiveRecipe;
use App\Models\SeoAuditIssue as I;
use App\Seo\Audit\AuditContext;
use App\Seo\Content\RecipeMarkupQuality;
use JsonException;

/**
 * Group 4: JSON-LD on rendered pages. JSON must be valid; a Recipe needs
 * "name" (required) and "image" (needed for rich results); a BreadcrumbList
 * needs positioned items. Structured data must follow the gate's
 * structured_data decision for the record.
 */
final class StructuredDataCheck implements Check
{
    public function group(): string
    {
        return I::GROUP_STRUCTURED_DATA;
    }

    public function run(AuditContext $context): void
    {
        $g = $this->group();
        $recipePages = $withoutBreadcrumbs = $schemas = 0;
        $missing = [];

        foreach ($context->okPages() as $page) {
            if (! $page->html->parsed) {
                continue;
            }
            $t = $page->target;
            $key = $t->isRecord() ? $t->subjectKey : $t->url;
            $subject = $t->isRecord() ? 'entity' : 'url';
            $types = [];

            foreach ($page->html->jsonLd as $i => $raw) {
                $schemas++;
                try {
                    $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
                } catch (JsonException $e) {
                    $context->add($g, 'json_ld_invalid', I::CRITICAL, $subject, $key,
                        'A JSON-LD block is not valid JSON: '.$e->getMessage(), 'Build JSON-LD with json_encode from an array.', ['url' => $t->url, 'block' => $i]);

                    continue;
                }
                foreach ($this->items($data) as $item) {
                    $type = $item['@type'] ?? null;
                    $typeList = is_array($type) ? $type : [$type];
                    $types = array_merge($types, array_filter($typeList, 'is_string'));
                    if (in_array('Recipe', $typeList, true)) {
                        $this->recipe($context, $item, $subject, $key, $t->url);
                    }
                    if (in_array('BreadcrumbList', $typeList, true)) {
                        $this->breadcrumbs($context, $item, $subject, $key, $t->url);
                    }
                }
            }

            if (! $t->isRecord()) {
                continue;
            }
            $recipePages++;
            $hasRecipe = in_array('Recipe', $types, true);
            if ($hasRecipe && $t->expectStructuredData === false) {
                $context->add($g, 'structured_data_not_allowed', I::CRITICAL, 'entity', $key,
                    'The page outputs Recipe structured data, but the publication gate does not allow the structured_data scope.',
                    'Render JSON-LD only when the gate allows structured_data.', ['url' => $t->url]);
            } elseif (! $hasRecipe && $t->expectStructuredData === true) {
                $missing[$key] = $t->url;
            }
            if (! in_array('BreadcrumbList', $types, true)) {
                $withoutBreadcrumbs++;
            }
        }

        // A record whose text does not read as a recipe gets no Recipe markup
        // on purpose (RecipeMarkupQuality); that is a content fix, not a bug.
        $withheld = self::withheld(array_keys($missing));
        foreach ($missing as $key => $url) {
            if (isset($withheld[$key])) {
                $context->add($g, 'recipe_markup_withheld', I::WARNING, 'entity', $key,
                    'No Recipe structured data: '.$withheld[$key],
                    'Fix the record in the editor (approved edition with real ingredient lines and steps); the markup returns by itself.', ['url' => $url]);
            } else {
                $context->add($g, 'structured_data_missing', I::WARNING, 'entity', $key,
                    'The gate allows structured data, but the page has no Recipe JSON-LD.',
                    'Render Recipe JSON-LD for this record.', ['url' => $url]);
            }
        }

        if ($withoutBreadcrumbs > 0) {
            $context->add($g, 'breadcrumb_list_absent', I::INFO, 'summary', 'BreadcrumbList',
                "{$withoutBreadcrumbs} of {$recipePages} recipe pages have no BreadcrumbList structured data (the visible breadcrumb is HTML only).",
                'Consider BreadcrumbList JSON-LD matching the visible breadcrumb.', ['recipe_pages' => $recipePages, 'without' => $withoutBreadcrumbs]);
        }

        $context->add($g, 'rich_results_not_validated', I::NOT_VERIFIED, 'summary', 'rich_results',
            "{$schemas} JSON-LD blocks were checked locally for syntax and required fields only; eligibility for rich results was not validated with a search engine tool (no external requests in \$0 mode).",
            'When a page is public, test it once by hand with a rich results testing tool.', ['json_ld_blocks' => $schemas]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function items(mixed $data): array
    {
        if (! is_array($data) || $data === []) {
            return [];
        }
        if (array_is_list($data)) {
            return array_merge([], ...array_map(fn ($d) => $this->items($d), $data));
        }
        $items = [$data];
        if (isset($data['@graph']) && is_array($data['@graph'])) {
            $items = array_merge($items, $this->items($data['@graph']));
        }

        return $items;
    }

    private function recipe(AuditContext $context, array $item, string $subject, string $key, string $url): void
    {
        $name = $item['name'] ?? null;
        if (! is_string($name) || trim($name) === '') {
            $context->add($this->group(), 'recipe_name_missing', I::CRITICAL, $subject, $key,
                'Recipe structured data without "name".', 'Every Recipe needs a non-empty name.', ['url' => $url]);
        }
        $image = $item['image'] ?? null;
        if ($image === null || $image === '' || $image === []) {
            $context->add($this->group(), 'recipe_image_missing', I::WARNING, $subject, $key,
                'Recipe structured data without "image": search engines show recipe rich results only with an image.',
                'Add a photo of the dish (with confirmed rights) and its URL as "image".', ['url' => $url]);
        }
    }

    private function breadcrumbs(AuditContext $context, array $item, string $subject, string $key, string $url): void
    {
        $elements = $item['itemListElement'] ?? null;
        $valid = is_array($elements) && $elements !== [] && array_is_list($elements);
        if ($valid) {
            foreach ($elements as $n => $element) {
                $last = $n === count($elements) - 1;
                if (! is_array($element) || ! isset($element['position'], $element['name']) || (! $last && empty($element['item']))) {
                    $valid = false;
                    break;
                }
            }
        }
        if (! $valid) {
            $context->add($this->group(), 'breadcrumb_list_invalid', I::WARNING, $subject, $key,
                'BreadcrumbList without a valid itemListElement (each element needs position and name, all but the last an item URL).',
                'Fix the BreadcrumbList structure.', ['url' => $url]);
        }
    }

    /**
     * Why the Recipe markup of these archive records is withheld, by subject key.
     *
     * @param  list<string>  $keys  subject keys "archive_recipe:ID"
     * @return array<string, string>
     */
    public static function withheld(array $keys): array
    {
        $ids = [];
        foreach ($keys as $key) {
            if (preg_match('/^archive_recipe:(\d+)$/', $key, $m) === 1) {
                $ids[] = (int) $m[1];
            }
        }
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (ArchiveRecipe::query()->whereIn('id', $chunk)->with('editions')->get() as $r) {
                [$ingredients, $steps] = $r->shownLines();
                if (! RecipeMarkupQuality::fitForRecipeMarkup($ingredients, $steps)) {
                    $out['archive_recipe:'.$r->id] = $steps === [] ? 'the record has no steps.'
                        : RecipeMarkupQuality::fragmentCount($ingredients).' of '.count($ingredients).' ingredient lines read as pieces of sentences.';
                }
            }
        }

        return $out;
    }
}
