<?php

namespace App\Jobs;

use App\Content\Cycle\CycleProcessor;
use App\Content\Registry\Sources\ArchiveSource;
use App\Content\Registry\Sources\GutenbergCandidateSource;
use App\Content\Registry\Sources\LegacyRecipeSource;
use App\Content\Registry\Sources\Source;
use App\Models\ContentRegistryEntry;
use App\Support\Publication\PublicationGate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * One batch of the full cycle (queue "content-cycle"). Idempotent: running
 * it twice, or after a crash, finishes the materials still open and leaves
 * the complete ones alone. Failed materials keep their error and attempt
 * count; the batch itself is retried by the queue (tries/backoff).
 */
class ContentCycleBatch implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 600;

    /** @var list<int> */
    public array $backoff = [10, 60];

    /** @param list<int> $ids registry ids */
    public function __construct(public readonly array $ids)
    {
        $this->onQueue('content-cycle');
    }

    public function handle(PublicationGate $gate): void
    {
        $processor = new CycleProcessor(self::sources(), $gate);
        $result = $processor->process(ContentRegistryEntry::query()->whereIn('id', $this->ids)->orderBy('id')->cursor());
        Log::info('content-cycle batch', ['first' => $this->ids[0] ?? null, 'size' => count($this->ids)] + $result);
    }

    /** @return array<string, Source> */
    public static function sources(): array
    {
        $cfg = config('content_pipeline');
        static $gutenberg = null; // one offset index per worker process
        $gutenberg ??= new GutenbergCandidateSource($cfg['engine']['gutenberg']['decisions'], $cfg['engine']['gutenberg']['manifest']);

        return [
            ContentRegistryEntry::ARCHIVE => new ArchiveSource($cfg),
            ContentRegistryEntry::LEGACY => new LegacyRecipeSource,
            ContentRegistryEntry::GUTENBERG => $gutenberg,
        ];
    }
}
