<?php

namespace App\Console\Commands;

use App\Models\MediaAsset;
use App\Models\SeoAltText;
use App\Seo\Alt\AltQualityChecker;
use Illuminate\Console\Command;

/**
 * Read-only report: which images lack an approved ALT text and which ALT
 * texts have quality issues (empty, generic, too long, duplicated, ...).
 */
class SeoAltAudit extends Command
{
    protected $signature = 'seo:alt:audit {--examples=10 : Examples per issue}';

    protected $description = 'Report images without an approved ALT text and ALT quality issues (read-only)';

    public function handle(AltQualityChecker $checker): int
    {
        $assets = MediaAsset::query()->count();
        $displayable = MediaAsset::query()->where('permission_status', MediaAsset::PERMISSION_GRANTED)->count();
        $approved = SeoAltText::query()->where('status', SeoAltText::STATUS_APPROVED)->get(['id', 'media_asset_id', 'alt_text', 'context']);
        $withAlt = $approved->pluck('media_asset_id')->unique()->count();

        $issues = [];
        foreach ($approved as $alt) {
            $others = $approved->where('media_asset_id', '<>', $alt->media_asset_id)->pluck('alt_text')->all();
            foreach ($checker->check($alt->alt_text, $alt->context['title'] ?? null, $others) as $code) {
                $issues[$code][] = "#{$alt->id} (asset {$alt->media_asset_id}): {$alt->alt_text}";
            }
        }

        $this->table(['', 'Count'], [
            ['Media assets', $assets],
            ['  with granted permission (may be shown)', $displayable],
            ['  with a local file', MediaAsset::query()->where('source_type', MediaAsset::SOURCE_LOCAL)->count()],
            ['  external references only (never shown)', MediaAsset::query()->where('source_type', MediaAsset::SOURCE_EXTERNAL)->count()],
            ['Assets with an approved ALT', $withAlt],
            ['Assets without an approved ALT', $assets - $withAlt],
            ['Proposed ALT texts waiting for review', SeoAltText::query()->where('status', SeoAltText::STATUS_PROPOSED)->count()],
        ]);
        if ($issues === []) {
            $this->info('No quality issues among approved ALT texts.');
        }
        foreach ($issues as $code => $examples) {
            $this->line("{$code}: ".count($examples));
            foreach (array_slice($examples, 0, (int) $this->option('examples')) as $e) {
                $this->line("  - {$e}");
            }
        }

        return self::SUCCESS;
    }
}
