<?php

namespace App\Support\Publication;

final class GateResult
{
    /**
     * @param  list<string>  $reasons  why the recipe may not be shown (empty when allowed)
     */
    public function __construct(
        public readonly bool $allowed,
        public readonly array $reasons,
    ) {}
}
