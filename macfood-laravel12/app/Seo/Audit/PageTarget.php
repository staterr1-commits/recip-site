<?php

namespace App\Seo\Audit;

/**
 * A page the auditor renders, with what the publication gate expects of it.
 */
final readonly class PageTarget
{
    public const KIND_STATIC = 'static';

    public const KIND_LISTING = 'listing';

    public const KIND_RECIPE = 'recipe';

    public const KIND_ARCHIVE_RECIPE = 'archive_recipe';

    public const KIND_HIDDEN = 'hidden';

    /**
     * @param  bool|null  $expectIndex  true: must be indexable; false: must be noindex; null: no expectation
     * @param  bool|null  $expectStructuredData  for records: whether the gate allows structured data
     */
    public function __construct(
        public string $url,
        public string $kind,
        public string $subjectKey,
        public ?bool $expectIndex,
        public ?bool $expectStructuredData = null,
        public bool $mayBeMissing = false,
    ) {}

    public function isRecord(): bool
    {
        return in_array($this->kind, [self::KIND_RECIPE, self::KIND_ARCHIVE_RECIPE], true);
    }
}
