<?php

namespace App\Seo\Alt;

final class AltProposal
{
    public function __construct(
        public readonly string $altText,
        public readonly ?float $confidence = null,
    ) {}
}
