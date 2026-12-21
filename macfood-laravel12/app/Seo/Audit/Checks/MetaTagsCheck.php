<?php

namespace App\Seo\Audit\Checks;

use App\Models\SeoAuditIssue as I;
use App\Seo\Audit\AuditContext;
use App\Seo\Audit\LocalHttpClient;

/**
 * Group 3: title, meta description, canonical and H1 of every rendered page:
 * presence, exactly one canonical and one H1, length, and uniqueness among
 * the pages that may be indexed.
 */
final class MetaTagsCheck implements Check
{
    public function group(): string
    {
        return I::GROUP_META;
    }

    public function run(AuditContext $context): void
    {
        $g = $this->group();
        [$tMin, $tMax] = [(int) $context->setting('title_length.min', 10), (int) $context->setting('title_length.max', 65)];
        [$dMin, $dMax] = [(int) $context->setting('description_length.min', 50), (int) $context->setting('description_length.max', 160)];
        $titles = $descriptions = [];

        foreach ($context->okPages() as $page) {
            $html = $page->html;
            if (! $html->parsed) {
                continue; // reported as not_verified by the indexing check
            }
            $url = $page->target->url;
            $indexable = ! $html->isNoindex($page->robotsHeader);

            // Title
            $title = $html->titles[0] ?? '';
            if (count($html->titles) === 0 || $title === '') {
                $context->add($g, 'title_missing', I::CRITICAL, 'url', $url, 'The page has no title.', 'Set a descriptive title for the page.');
            } else {
                if (count($html->titles) > 1) {
                    $context->add($g, 'title_multiple', I::WARNING, 'url', $url, count($html->titles).' title elements.', 'Keep exactly one title element.');
                }
                $len = mb_strlen($title);
                if ($len < $tMin || $len > $tMax) {
                    $context->add($g, 'title_length', I::INFO, 'url', $url,
                        "The title has {$len} characters (guideline {$tMin}–{$tMax}).", 'Shorten or extend the title so that it is not cut off in results.', ['title' => $title]);
                }
                if ($indexable) {
                    $titles[$title][] = $url;
                }
            }

            // Meta description
            $description = $html->descriptions[0] ?? '';
            if (count($html->descriptions) === 0 || $description === '') {
                $context->add($g, 'description_missing', I::WARNING, 'url', $url, 'The page has no meta description.', 'Add a meta description that summarises the page.');
            } else {
                if (count($html->descriptions) > 1) {
                    $context->add($g, 'description_multiple', I::WARNING, 'url', $url, count($html->descriptions).' meta descriptions.', 'Keep exactly one meta description.');
                }
                $len = mb_strlen($description);
                if ($len < $dMin || $len > $dMax) {
                    $context->add($g, 'description_length', I::INFO, 'url', $url,
                        "The meta description has {$len} characters (guideline {$dMin}–{$dMax}).", 'Adjust the description length.', ['description' => $description]);
                }
                if ($indexable) {
                    $descriptions[$description][] = $url;
                }
            }

            // Canonical: exactly one, absolute, on this site.
            $count = count($html->canonicals);
            if ($count !== 1) {
                $context->add($g, $count === 0 ? 'canonical_missing' : 'canonical_multiple', I::CRITICAL, 'url', $url,
                    "{$count} canonical links (exactly one expected).", 'Render exactly one link rel="canonical".', ['canonicals' => $html->canonicals]);
            } else {
                $canonical = $html->canonicals[0];
                if (! LocalHttpClient::isLocal($canonical)) {
                    $context->add($g, 'canonical_not_local', I::WARNING, 'url', $url,
                        'The canonical link is not an absolute URL of this site.', 'Point the canonical link to an absolute URL on this site.', ['canonical' => $canonical]);
                } elseif ($indexable && $this->withoutQuery($canonical) !== $this->withoutQuery($url)) {
                    $context->add($g, 'canonical_elsewhere', I::INFO, 'url', $url,
                        'The canonical link of an indexable page points to another URL.', 'Check that this is intended (duplicate or filtered page).', ['canonical' => $canonical]);
                }
            }

            // H1: exactly one, not empty.
            $h1 = count($html->h1);
            if ($h1 !== 1 || trim($html->h1[0]) === '') {
                $context->add($g, $h1 === 0 ? 'h1_missing' : ($h1 > 1 ? 'h1_multiple' : 'h1_empty'), I::WARNING, 'url', $url,
                    "{$h1} H1 headings (exactly one non-empty heading expected).", 'Give the page exactly one H1 with its main topic.', ['h1' => $html->h1]);
            }
        }

        $this->duplicates($context, $titles, 'title_duplicate', 'The same title is used by several indexable pages.', 'Give each indexable page its own title.');
        $this->duplicates($context, $descriptions, 'description_duplicate', 'The same meta description is used by several indexable pages.', 'Give each indexable page its own description.');
    }

    /**
     * @param  array<string, list<string>>  $values
     */
    private function duplicates(AuditContext $context, array $values, string $code, string $description, string $recommendation): void
    {
        foreach ($values as $value => $urls) {
            if (count($urls) > 1) {
                $context->add($this->group(), $code, I::WARNING, 'url', $urls[0], $description, $recommendation,
                    ['value' => (string) $value, 'pages' => count($urls), 'urls' => array_slice($urls, 0, 50)]);
            }
        }
    }

    private function withoutQuery(string $url): string
    {
        return rtrim(strtok($url, '?#') ?: $url, '/');
    }
}
