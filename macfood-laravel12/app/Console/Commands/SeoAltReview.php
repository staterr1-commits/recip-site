<?php

namespace App\Console\Commands;

use App\Models\MediaAsset;
use App\Models\SeoAltText;
use App\Seo\Alt\AltWorkflow;
use Illuminate\Console\Command;

/**
 * Manual decisions on ALT texts: approve or reject a proposal, or write a
 * new ALT text for an image by hand (it is a proposal until approved).
 */
class SeoAltReview extends Command
{
    protected $signature = 'seo:alt:review
        {--approve= : ALT text id to approve}
        {--reject= : ALT text id to reject}
        {--reason= : Reason for a rejection}
        {--asset= : Media asset id for --write}
        {--write= : New ALT text written by hand}
        {--actor= : Who decides (required)}';

    protected $description = 'Approve, reject or write ALT texts by hand';

    public function handle(AltWorkflow $workflow): int
    {
        $actor = trim((string) $this->option('actor'));
        if ($actor === '') {
            $this->error('--actor is required.');

            return self::FAILURE;
        }
        try {
            if ($id = $this->option('approve')) {
                $alt = $workflow->approve(SeoAltText::query()->findOrFail($id), $actor);
                $this->info("Approved ALT #{$alt->id}: {$alt->alt_text}");
            } elseif ($id = $this->option('reject')) {
                $workflow->reject(SeoAltText::query()->findOrFail($id), $actor, null, $this->option('reason'));
                $this->info("Rejected ALT #{$id}.");
            } elseif ($this->option('write') !== null && $this->option('asset')) {
                $alt = $workflow->write(MediaAsset::query()->findOrFail($this->option('asset')), (string) $this->option('write'), $actor,
                    null, SeoAltPropose::contextFor(MediaAsset::query()->with('attachments')->findOrFail($this->option('asset'))));
                $this->info("Proposed ALT #{$alt->id}".($alt->issues ? ' — issues: '.implode(', ', $alt->issues) : '').'. Approve it with --approve='.$alt->id);
            } else {
                $this->error('Nothing to do: use --approve, --reject, or --asset with --write.');

                return self::FAILURE;
            }
        } catch (\DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
