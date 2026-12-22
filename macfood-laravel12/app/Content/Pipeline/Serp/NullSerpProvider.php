<?php

namespace App\Content\Pipeline\Serp;

/** No SERP data: the SEO stage checks only the site itself. */
final class NullSerpProvider implements SerpProvider
{
    public function search(string $query): array
    {
        return ['results' => [], 'cost_usd' => 0.0, 'source' => 'none'];
    }

    public function name(): string
    {
        return 'none';
    }
}
