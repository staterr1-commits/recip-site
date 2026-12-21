<?php

namespace App\Seo\Audit\Checks;

use App\Models\SeoAuditIssue as I;
use App\Seo\Audit\AuditContext;
use App\Seo\Audit\PageTarget;
use App\Seo\Audit\RenderedPage;

/**
 * Group 1: the robots meta tag (and X-Robots-Tag header) of every rendered
 * page against the publication gate's decision.
 */
final class IndexingCheck implements Check
{
    public function group(): string
    {
        return I::GROUP_INDEXING;
    }

    public function run(AuditContext $context): void
    {
        $g = $this->group();

        foreach ($context->pages as $page) {
            $t = $page->target;
            $subject = $t->isRecord() || $t->kind === PageTarget::KIND_HIDDEN ? 'entity' : 'url';
            $key = $subject === 'entity' ? $t->subjectKey : $t->url;
            $details = ['url' => $t->url, 'status' => $page->status];

            if ($t->kind === PageTarget::KIND_HIDDEN) {
                $this->hidden($context, $page, $key, $details);

                continue;
            }

            if (! $page->ok()) {
                if ($page->status === 404 && $t->mayBeMissing) {
                    continue;
                }
                $context->add($g, 'page_unavailable', $t->isRecord() ? I::CRITICAL : I::WARNING, $subject, $key,
                    "The page answered HTTP {$page->status}, although the publication gate allows it.",
                    'Find out why the page does not render (application log) and fix it.', $details);

                continue;
            }
            if (! $page->html->parsed) {
                $context->add($g, 'html_not_parsed', I::NOT_VERIFIED, $subject, $key,
                    'The page could not be parsed as HTML, so its robots directives were not checked.',
                    'Open the page and check the HTML it returns.', $details);

                continue;
            }

            if (count($page->html->robots) === 0 && $page->robotsHeader === '') {
                $context->add($g, 'robots_meta_missing', I::WARNING, $subject, $key,
                    'No robots meta tag: search engines will index the page by default.',
                    'Give every page an explicit robots meta tag from the layout.', $details);
            } elseif (count($page->html->robots) > 1) {
                $context->add($g, 'robots_meta_multiple', I::WARNING, $subject, $key,
                    'More than one robots meta tag ('.implode(' | ', $page->html->robots).').',
                    'Keep exactly one robots meta tag per page.', $details);
            }

            if ($t->expectIndex === null) {
                continue;
            }
            $noindex = $page->html->isNoindex($page->robotsHeader);
            $details += ['robots' => implode(' | ', $page->html->robots), 'x_robots_tag' => $page->robotsHeader];

            if (! $t->expectIndex && ! $noindex) {
                $context->add($g, 'indexable_without_gate_permission', $t->isRecord() ? I::CRITICAL : I::WARNING, $subject, $key,
                    $t->isRecord()
                        ? 'The page may be indexed, but the publication gate does not allow this record in the sitemap.'
                        : 'The page may be indexed, but it has no content the publication gate allows in listings.',
                    'Render "noindex,follow" whenever the gate does not allow the sitemap scope (or the listing is empty).', $details);
            } elseif ($t->expectIndex && $noindex) {
                $context->add($g, 'noindex_on_indexable_page', I::WARNING, $subject, $key,
                    'The page says noindex, although the publication gate allows it in the sitemap.',
                    'Remove noindex, or withdraw the sitemap permission if the page should stay out of search.', $details);
            }
        }

        foreach ($context->unaddressable as $key) {
            $context->add($g, 'page_url_not_built', I::NOT_VERIFIED, 'entity', $key,
                'No page URL can be built for this entry (empty or invalid slug), so its page was not rendered or checked.',
                'Give the entry a valid slug (archive: lower-case letters, digits and hyphens).');
        }

        $skipped = count($context->skipped);
        if ($skipped > 0) {
            $context->add($g, 'page_limit_reached', I::NOT_VERIFIED, 'summary', 'max_pages',
                "{$skipped} pages were not rendered because of the page limit; their robots directives, meta tags and structured data were not checked.",
                'Raise seo_ai.audit.max_pages or run the audit with --max-pages.',
                ['skipped' => $skipped, 'first' => array_map(fn (PageTarget $p) => $p->url, array_slice($context->skipped, 0, 20))]);
        }

        $probed = count(array_filter($context->pages, fn (RenderedPage $p) => $p->target->kind === PageTarget::KIND_HIDDEN));
        $hiddenTotal = (int) $context->setting('hidden_total', 0);
        if ($hiddenTotal > $probed) {
            $context->add($g, 'hidden_records_not_probed', I::NOT_VERIFIED, 'summary', 'hidden_probe_limit',
                ($hiddenTotal - $probed).' of '.$hiddenTotal.' records the gate refuses were not requested over HTTP; that their pages answer 404 rests on the controllers using the same gate.',
                'Raise seo_ai.audit.hidden_probe_limit for a fuller check.',
                ['probed' => $probed, 'refused_records' => $hiddenTotal]);
        }
    }

    private function hidden(AuditContext $context, RenderedPage $page, string $key, array $details): void
    {
        if ($page->status === 404) {
            return;
        }
        if ($page->ok()) {
            $context->add($this->group(), 'gate_refused_page_reachable', I::CRITICAL, 'entity', $key,
                'The page of a record the publication gate refuses answered HTTP 200.',
                'The controller must answer 404 for every record the gate refuses (web_page scope).', $details);

            return;
        }
        $context->add($this->group(), 'gate_refused_page_unexpected_status', I::WARNING, 'entity', $key,
            "The page of a record the publication gate refuses answered HTTP {$page->status} instead of 404.",
            'Answer such pages exactly like a missing recipe (404).', $details);
    }
}
