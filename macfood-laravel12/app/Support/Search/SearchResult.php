<?php

namespace App\Support\Search;

use Illuminate\Pagination\LengthAwarePaginator;

final class SearchResult
{
    public function __construct(
        public readonly LengthAwarePaginator $results,
        public readonly SearchTerms $terms,
        public readonly bool $usedPrefix,
        public readonly int $recipeCount,
        public readonly int $historicalCount,
    ) {}
}
