<?php

namespace App\Seo\Audit\Checks;

use App\Models\SeoAuditIssue as I;
use App\Seo\Audit\AuditContext;

/**
 * Heading outline inside <main>: no level skipped on the way down (h1 → h3).
 * Navigation and footer are outside <main> and not counted. The number of
 * h1 headings is checked by MetaTagsCheck (h1_missing / h1_multiple).
 */
final class HeadingsCheck implements Check
{
    public function group(): string
    {
        return I::GROUP_HEADINGS;
    }

    public function run(AuditContext $context): void
    {
        $g = $this->group();
        foreach ($context->okPages() as $page) {
            $html = $page->html;
            if (! $html->parsed) {
                continue;
            }
            $url = $page->target->url;
            $prev = 0;
            foreach ($html->headings as [$level, $text]) {
                if ($prev > 0 && $level > $prev + 1) {
                    $context->add($g, 'heading_level_skip', I::INFO, 'url', $url,
                        "The heading \"{$text}\" is h{$level} right after an h{$prev}.", 'Use the next level down (no skipped levels) so the outline reads correctly.',
                        ['outline' => array_map(fn ($h) => 'h'.$h[0].' '.$h[1], array_slice($html->headings, 0, 20))]);
                    break;
                }
                $prev = $level;
            }
        }
    }
}
