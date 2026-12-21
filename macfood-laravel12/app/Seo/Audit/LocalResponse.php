<?php

namespace App\Seo\Audit;

/**
 * A response rendered inside the application (no network).
 */
final readonly class LocalResponse
{
    public function __construct(
        public string $url,
        public int $status,
        public string $contentType,
        public string $robotsHeader,
        public string $body,
    ) {}

    public function ok(): bool
    {
        return $this->status === 200;
    }
}
