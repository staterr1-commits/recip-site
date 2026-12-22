<?php

namespace App\Content\Pipeline\Generation;

/** Stage 3 output: a reading edition of the source and its page texts. */
final class GeneratedDraft
{
    /**
     * @param  list<string>  $ingredients
     * @param  list<string>  $steps
     */
    public function __construct(
        public readonly string $title,
        public readonly string $intro,
        public readonly array $ingredients,
        public readonly array $steps,
        public readonly string $metaDescription,
        public readonly string $model,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        public readonly bool $tokensEstimated,
    ) {}

    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /** All text a reader would see. */
    public function fullText(): string
    {
        return implode("\n", [$this->title, $this->intro, ...$this->ingredients, ...$this->steps, $this->metaDescription]);
    }
}
