<?php

namespace App\Seo\Alt;

use App\Models\MediaAsset;
use App\Models\SeoAltEvent;
use App\Models\SeoAltText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The SEO Alt AI workflow.
 *
 *  - propose(): asks the vision provider for an ALT text. Only images with a
 *    local file and a granted permission are sent; anything else is refused
 *    and logged, and no ALT is written (a missing image is never described).
 *    A proposal is never approved automatically.
 *  - write():   a person writes an ALT text (also a proposal until approved).
 *  - approve() / reject(): a person decides. Approving supersedes the
 *    previously approved text of that image.
 *  - currentAlt(): the approved ALT text of an image, if any.
 *
 * Every step is logged in seo_alt_events.
 */
final class AltWorkflow
{
    public function __construct(
        private readonly AltVisionProvider $provider,
        private readonly AltQualityChecker $checker,
    ) {}

    /** @return array{status: string, alt?: SeoAltText, reason?: string} */
    public function propose(MediaAsset $asset, array $context = [], string $actor = 'system'): array
    {
        $refusal = match (true) {
            ! $asset->hasLocalFile() => 'no_local_image',
            $asset->permission_status !== MediaAsset::PERMISSION_GRANTED => 'permission_not_granted',
            default => null,
        };
        $bytes = null;
        if ($refusal === null) {
            $disk = Storage::disk($asset->storage_disk ?: 'local');
            $bytes = $disk->exists($asset->storage_path) ? $disk->get($asset->storage_path) : null;
            if ($bytes === null) {
                $refusal = 'image_file_missing';
            } elseif ($asset->file_sha256 !== null && ! hash_equals($asset->file_sha256, hash('sha256', $bytes))) {
                $refusal = 'image_file_changed';
            }
        }
        if ($refusal === null) {
            $proposal = $this->provider->describe($bytes, (string) ($asset->mime ?: 'image/jpeg'), $context);
            if ($proposal === null || trim($proposal->altText) === '') {
                $refusal = 'provider_returned_nothing:'.$this->provider->name();
            }
        }
        if ($refusal !== null) {
            $this->log($asset, null, 'refused', $actor, ['reason' => $refusal]);

            return ['status' => 'refused', 'reason' => $refusal];
        }

        $alt = $this->store($asset, trim($proposal->altText), SeoAltText::ORIGIN_PROVIDER, $context, $actor, null, [
            'provider' => $this->provider->name(),
            'model' => $this->provider->model(),
            'image_sha256' => hash('sha256', $bytes),
        ]);

        return ['status' => 'proposed', 'alt' => $alt];
    }

    public function write(MediaAsset $asset, string $text, string $actor, ?int $userId = null, array $context = []): SeoAltText
    {
        return $this->store($asset, trim($text), SeoAltText::ORIGIN_MANUAL, $context, $actor, $userId, []);
    }

    public function approve(SeoAltText $alt, string $actor, ?int $userId = null): SeoAltText
    {
        if ($alt->status !== SeoAltText::STATUS_PROPOSED) {
            throw new \DomainException("Only a proposed ALT text can be approved (this one is {$alt->status}).");
        }
        if (in_array('alt_empty', (array) $alt->issues, true)) {
            throw new \DomainException('An empty ALT text cannot be approved.');
        }

        return DB::transaction(function () use ($alt, $actor, $userId) {
            $previous = SeoAltText::query()->where('media_asset_id', $alt->media_asset_id)
                ->where('status', SeoAltText::STATUS_APPROVED)->get();
            foreach ($previous as $old) {
                $old->update(['status' => SeoAltText::STATUS_SUPERSEDED]);
                $this->log($old->asset, $old, 'superseded', $actor, ['by' => $alt->id]);
            }
            $alt->update(['status' => SeoAltText::STATUS_APPROVED, 'reviewed_by' => $userId, 'reviewed_at' => now()]);
            $this->log($alt->asset, $alt, 'approved', $actor, null);

            return $alt;
        });
    }

    public function reject(SeoAltText $alt, string $actor, ?int $userId = null, ?string $reason = null): SeoAltText
    {
        if ($alt->status !== SeoAltText::STATUS_PROPOSED) {
            throw new \DomainException("Only a proposed ALT text can be rejected (this one is {$alt->status}).");
        }
        $alt->update(['status' => SeoAltText::STATUS_REJECTED, 'reviewed_by' => $userId, 'reviewed_at' => now()]);
        $this->log($alt->asset, $alt, 'rejected', $actor, ['reason' => $reason]);

        return $alt;
    }

    public static function currentAlt(MediaAsset $asset): ?string
    {
        return SeoAltText::query()->where('media_asset_id', $asset->id)
            ->where('status', SeoAltText::STATUS_APPROVED)->orderByDesc('id')->value('alt_text');
    }

    private function store(MediaAsset $asset, string $text, string $origin, array $context, string $actor, ?int $userId, array $extra): SeoAltText
    {
        $others = SeoAltText::query()->where('media_asset_id', '<>', $asset->id)
            ->whereIn('status', [SeoAltText::STATUS_APPROVED, SeoAltText::STATUS_PROPOSED])->pluck('alt_text')->all();
        $issues = $this->checker->check($text, $context['title'] ?? null, $others);

        return DB::transaction(function () use ($asset, $text, $origin, $context, $actor, $userId, $extra, $issues) {
            $alt = SeoAltText::create($extra + [
                'media_asset_id' => $asset->id,
                'alt_text' => mb_substr($text, 0, 250),
                'language' => 'en',
                'origin' => $origin,
                'context' => $context ?: null,
                'issues' => $issues ?: null,
                'status' => SeoAltText::STATUS_PROPOSED,
                'created_by' => $userId,
            ]);
            $this->log($asset, $alt, $origin === SeoAltText::ORIGIN_MANUAL ? 'edited' : 'proposed', $actor, ['issues' => $issues]);

            return $alt;
        });
    }

    private function log(MediaAsset $asset, ?SeoAltText $alt, string $event, string $actor, ?array $details): void
    {
        SeoAltEvent::create([
            'media_asset_id' => $asset->id,
            'seo_alt_text_id' => $alt?->id,
            'event' => $event,
            'actor' => $actor,
            'details' => $details,
        ]);
    }
}
