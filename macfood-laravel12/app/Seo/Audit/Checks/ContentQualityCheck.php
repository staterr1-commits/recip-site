<?php

namespace App\Seo\Audit\Checks;

use App\Models\SeoAuditIssue as I;
use App\Seo\Audit\AuditContext;

/**
 * Thin recipe pages: an indexable recipe page with very little visible text
 * in <main> (a title and a few words) is unlikely to answer a search.
 */
final class ContentQualityCheck implements Check
{
    public function group(): string
    {
        return I::GROUP_CONTENT;
    }

    public function run(AuditContext $context): void
    {
        $min = (int) $context->setting('thin_words', 150);
        foreach ($context->okPages() as $page) {
            if (! $page->html->parsed || ! $page->target->isRecord() || $page->html->isNoindex($page->robotsHeader)) {
                continue;
            }
            if ($page->html->mainWords < $min) {
                $context->add($this->group(), 'thin_content', I::INFO, 'entity', $page->target->subjectKey,
                    "Only {$page->html->mainWords} words of visible text (guideline: at least {$min}).",
                    'Add what a cook needs: a short introduction, the historical context, quantities in today\'s units (an edition), or leave the page out of the index.',
                    ['url' => $page->target->url, 'words' => $page->html->mainWords]);
            }
        }
    }
}
