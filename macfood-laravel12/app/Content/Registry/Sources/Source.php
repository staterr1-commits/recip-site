<?php

namespace App\Content\Registry\Sources;

use App\Content\Registry\SourceItem;

interface Source
{
    public function type(): string;

    /** Null when the source can be read; otherwise why not (reported, never skipped silently). */
    public function unavailable(): ?string;

    /** @return iterable<SourceItem> */
    public function items(): iterable;

    public function item(string $key): ?SourceItem;
}
