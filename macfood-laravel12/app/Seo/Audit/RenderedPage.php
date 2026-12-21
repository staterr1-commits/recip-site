<?php

namespace App\Seo\Audit;

/**
 * A rendered page reduced to what the checks need (the body is not kept).
 */
final readonly class RenderedPage
{
    public function __construct(
        public PageTarget $target,
        public int $status,
        public string $robotsHeader,
        public HtmlPage $html,
    ) {}

    public function ok(): bool
    {
        return $this->status === 200;
    }
}
