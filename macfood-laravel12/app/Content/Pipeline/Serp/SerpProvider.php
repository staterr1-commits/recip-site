<?php

namespace App\Content\Pipeline\Serp;

/** Search results for a query, for the title and duplicate checks. */
interface SerpProvider
{
    /**
     * @return array{results: list<array{position: int, title: string, url: string}>, cost_usd: float, source: string}
     */
    public function search(string $query): array;

    public function name(): string;
}
