<?php

namespace App\Console\Commands;

use App\Models\ArchiveRecipe;
use App\Models\MediaAsset;
use App\Models\Recipe;
use App\Models\SeoAltText;
use App\Seo\Alt\AltWorkflow;
use Illuminate\Console\Command;

/**
 * Batch ALT proposals for images without an approved or pending ALT text.
 * Images without a local file or without a granted permission are refused
 * (and logged): nothing is ever written for an image that is not there.
 */
class SeoAltPropose extends Command
{
    protected $signature = 'seo:alt:propose {--limit= : Maximum images (default: config seo_ai.alt.batch_limit)} {--dry-run : List what would be sent, write nothing}';

    protected $description = 'Ask the configured vision provider for ALT proposals (never auto-approved)';

    public function handle(AltWorkflow $workflow): int
    {
        $limit = (int) ($this->option('limit') ?: config('seo_ai.alt.batch_limit'));
        $assets = MediaAsset::query()
            ->whereDoesntHave('altTexts', fn ($q) => $q->whereIn('status', [SeoAltText::STATUS_APPROVED, SeoAltText::STATUS_PROPOSED]))
            ->with('attachments')
            ->orderBy('id')->limit($limit)->get();

        $this->line('Provider: '.config('seo_ai.alt.provider').'; candidates: '.$assets->count());
        if ($this->option('dry-run')) {
            $eligible = $assets->filter(fn (MediaAsset $a) => $a->hasLocalFile() && $a->permission_status === MediaAsset::PERMISSION_GRANTED)->count();
            $this->info("DRY RUN: {$eligible} eligible (local file + granted permission), ".($assets->count() - $eligible).' would be refused. Nothing written.');

            return self::SUCCESS;
        }

        $counts = [];
        foreach ($assets as $asset) {
            $result = $workflow->propose($asset, self::contextFor($asset), 'seo:alt:propose');
            $key = $result['status'].($result['reason'] ?? '' ? ': '.$result['reason'] : '');
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        $this->table(['Result', 'Images'], collect($counts)->map(fn ($n, $k) => [$k, $n])->values()->all());

        return self::SUCCESS;
    }

    /** Recipe context for wording only (title, cuisine) — never a source of facts. */
    public static function contextFor(MediaAsset $asset): array
    {
        $attachment = $asset->attachments->first();
        if ($attachment === null) {
            return [];
        }
        $target = match ($attachment->attachable_type) {
            'recipe' => Recipe::query()->with('cuisine')->find($attachment->attachable_id),
            'archive_recipe' => ArchiveRecipe::query()->find($attachment->attachable_id),
            default => null,
        };

        return match (true) {
            $target instanceof Recipe => array_filter(['title' => $target->title, 'cuisine' => $target->cuisine?->name]),
            $target instanceof ArchiveRecipe => array_filter(['title' => $target->displayTitle(), 'cuisine' => $target->cultureLabel()]),
            default => [],
        };
    }
}
