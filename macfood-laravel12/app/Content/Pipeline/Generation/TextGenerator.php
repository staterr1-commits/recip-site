<?php

namespace App\Content\Pipeline\Generation;

use App\Content\Pipeline\ContentBrief;

/** The two AI roles of the pipeline. */
interface TextGenerator
{
    /** Writer: a reading edition that keeps every fact of the source and adds none. */
    public function write(ContentBrief $brief): GeneratedDraft;

    /**
     * Reviewer: an independent reading of the draft against the source.
     *
     * @return array{unsupported: list<string>, model: string, input_tokens: int, output_tokens: int}
     */
    public function review(ContentBrief $brief, GeneratedDraft $draft): array;

    public function name(): string;
}
