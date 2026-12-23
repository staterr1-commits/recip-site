<?php

namespace App\Content\Folk;

/**
 * Writes a new, neutral method for a dish from free facts only: the name of
 * the dish and its list of ingredients. It never receives the text of the
 * source or of its translation, so it cannot reuse its wording.
 */
interface FolkRewriter
{
    /**
     * @param  list<string>  $ingredients
     * @return array{steps: list<string>, insufficient: bool, model: string, input_tokens: int, output_tokens: int, publishable: bool}
     */
    public function rewrite(string $dish, array $ingredients): array;

    public function name(): string;
}
