<?php

namespace App\Console\Commands;

use App\Models\MediaAsset;
use App\Models\MediaAttachment;
use App\Models\Recipe;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Registers the image references of legacy recipes (recipes.image_url) in
 * the media registry. No file is downloaded and nothing becomes visible:
 * every asset is an external reference with permission "unknown" and the
 * credit and licence the recipe row has (none for TheMealDB). Running it
 * again changes nothing (dedupe key = the URL).
 */
class MediaImportLegacyReferences extends Command
{
    protected $signature = 'media:import-legacy-references {--dry-run : Count only, write nothing}';

    protected $description = 'Register recipes.image_url references as external, non-displayable media assets';

    public const ORIGIN = 'themealdb-via-legacy-macfood';

    public function handle(): int
    {
        $rows = Recipe::query()->whereNotNull('image_url')->where('image_url', '<>', '')
            ->orderBy('id')->get(['id', 'image_url', 'image_credit', 'image_license', 'source_name']);

        $created = 0;
        $linked = 0;
        $invalid = 0;
        $plan = [];
        foreach ($rows as $recipe) {
            $url = trim((string) $recipe->image_url);
            if (! preg_match('#^https?://#i', $url) || strlen($url) > 2048) {
                $invalid++;

                continue;
            }
            $plan[] = [$recipe, $url];
        }

        $this->line('Recipes with an image reference: '.$rows->count());
        $this->line("Invalid references skipped: {$invalid}");
        if ($this->option('dry-run')) {
            $this->info('DRY RUN: '.count($plan).' references would be registered. Nothing written.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($plan, &$created, &$linked) {
            foreach ($plan as [$recipe, $url]) {
                $asset = MediaAsset::query()->firstOrCreate(
                    ['dedupe_key' => MediaAsset::dedupeKeyFor(MediaAsset::SOURCE_EXTERNAL, $url)],
                    [
                        'kind' => 'image',
                        'source_type' => MediaAsset::SOURCE_EXTERNAL,
                        'external_url' => $url,
                        'origin' => self::ORIGIN,
                        'credit' => $recipe->image_credit ?: null,
                        'license' => $recipe->image_license ?: null,
                        'permission_status' => MediaAsset::PERMISSION_UNKNOWN,
                        'permission_evidence' => null,
                    ]
                );
                $created += $asset->wasRecentlyCreated ? 1 : 0;

                $attachment = MediaAttachment::query()->firstOrCreate(
                    ['media_asset_id' => $asset->id, 'attachable_type' => 'recipe', 'attachable_id' => $recipe->id],
                    ['role' => MediaAttachment::ROLE_PRIMARY, 'position' => 0]
                );
                $linked += $attachment->wasRecentlyCreated ? 1 : 0;
            }
        });

        $this->info("Assets created: {$created}; attachments created: {$linked}. All assets: ".MediaAsset::query()->count()
            .'; displayable: '.MediaAsset::query()->where('permission_status', MediaAsset::PERMISSION_GRANTED)->count());

        return self::SUCCESS;
    }
}
