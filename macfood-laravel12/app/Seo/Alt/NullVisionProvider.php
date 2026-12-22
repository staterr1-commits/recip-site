<?php

namespace App\Seo\Alt;

/**
 * The default provider: no image analysis is configured, so nothing is ever
 * described. Keeps the pipeline safe until the owner chooses and enables a
 * real vision provider (it needs an API key and has a cost).
 */
final class NullVisionProvider implements AltVisionProvider
{
    public function name(): string
    {
        return 'none';
    }

    public function model(): ?string
    {
        return null;
    }

    public function describe(string $imageBytes, string $mime, array $context): ?AltProposal
    {
        return null;
    }
}
