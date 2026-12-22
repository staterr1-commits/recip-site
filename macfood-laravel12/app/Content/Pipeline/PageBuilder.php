<?php

namespace App\Content\Pipeline;

use App\Content\Pipeline\Generation\GeneratedDraft;
use App\Models\ArchiveRecipe;
use Illuminate\Support\Facades\Storage;

/**
 * Stage 6: the finished page as the site would render it, with the draft
 * text, the source credit and the unchanged original. Written to the local
 * disk only (storage/app/content-pipeline), never to a public route.
 */
final class PageBuilder
{
    /** @return array{html: string, sha256: string, path: ?string, bytes: int} */
    public function build(ArchiveRecipe $recipe, GeneratedDraft $draft, ?int $runId): array
    {
        $html = view('content-pipeline.page', [
            'recipe' => $recipe,
            'draft' => $draft,
            'source' => $recipe->attribution()->sourceBlock(),
        ])->render();
        $sha = hash('sha256', $html);
        $path = null;
        if ($runId !== null) {
            $path = "content-pipeline/run-{$runId}/{$recipe->id}.html";
            Storage::disk('local')->put($path, $html);
        }

        return ['html' => $html, 'sha256' => $sha, 'path' => $path, 'bytes' => strlen($html)];
    }
}
