<?php

namespace App\Content\Pipeline;

/**
 * Stage 2: what the writer is asked to do, built only from the source record.
 * Every fact the page may state is listed here; anything else is refused by
 * the fact check.
 */
final class ContentBrief
{
    /**
     * @param  list<string>  $ingredients
     * @param  list<string>  $steps
     * @param  list<string>  $keywords
     * @param  list<string>  $forbidden  facts that must not appear (unverified)
     * @param  list<string>  $notes
     */
    public function __construct(
        public readonly int $recordId,
        public readonly string $basedOnSha256,
        public readonly string $title,
        public readonly ?string $cuisine,
        public readonly array $ingredients,
        public readonly array $steps,
        public readonly array $keywords,
        public readonly array $forbidden,
        public readonly array $notes,
        public readonly string $sourceTitle,
    ) {}

    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
