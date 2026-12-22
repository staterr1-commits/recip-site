<?php

namespace App\Seo\Alt;

/**
 * Describes what is visible in an image. Implementations must only describe
 * the pixels they are given; the recipe context is a hint for wording, never
 * a source of facts. Returning null means "cannot describe" (the caller then
 * records a refusal and writes no ALT).
 */
interface AltVisionProvider
{
    public function name(): string;

    public function model(): ?string;

    /**
     * @param  array{title?: string, cuisine?: string, source?: string}  $context
     */
    public function describe(string $imageBytes, string $mime, array $context): ?AltProposal;
}
