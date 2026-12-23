<?php

namespace App\Models;

use App\Support\Publication\ComponentProfiles;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * One concrete edition (copy) a recipe text was taken from.
 *
 * edition_year_status and edition_year_verified are derived from the latest
 * bibliographic decision and are written only by BibliographicReviewer.
 * Nothing here says anything about rights: see RightsComponent.
 */
class BibliographicSource extends Model
{
    public const YEAR_UNVERIFIED = 'unverified';

    public const YEAR_VERIFIED = 'verified';

    public const YEAR_CONFLICT = 'conflict';

    public const YEAR_NOT_APPLICABLE = 'not_applicable';

    public const YEAR_STATUSES = [self::YEAR_UNVERIFIED, self::YEAR_VERIFIED, self::YEAR_CONFLICT, self::YEAR_NOT_APPLICABLE];

    public const TITLE_SOURCES = ['title_page', 'catalogue', 'transcription', 'unknown'];

    protected $fillable = [
        'slug', 'legacy_key', 'title_full', 'title_short', 'title_source', 'publisher', 'place_of_publication',
        'edition_statement', 'edition_year', 'first_published_year_stated', 'language',
        'digital_copy_provider', 'digital_copy_identifier', 'digital_copy_url', 'digitised_on',
        'transcription_layer', 'bibliographic_checked_at', 'legacy_values', 'edition_year_status',
        'component_profile', 'component_profile_decided_by', 'component_profile_decided_at',
    ];

    protected $attributes = [
        'edition_year_status' => self::YEAR_UNVERIFIED,
        'edition_year_verified' => false,
    ];

    protected function casts(): array
    {
        return [
            'edition_year' => 'integer',
            'edition_year_verified' => 'boolean',
            'first_published_year_stated' => 'integer',
            'digitised_on' => 'date',
            'bibliographic_checked_at' => 'datetime',
            'legacy_values' => 'array',
        ];
    }

    private static bool $writingDecision = false;

    /**
     * Runs $write with permission to change the year status. Used only by
     * BibliographicReviewer, after it has recorded the decision.
     */
    public static function writingDecision(Closure $write): mixed
    {
        self::$writingDecision = true;
        try {
            return $write();
        } finally {
            self::$writingDecision = false;
        }
    }

    protected static function booted(): void
    {
        static::saving(function (self $source): void {
            // Lower-case ASCII slugs only: the publication gate matches slugs to
            // component profiles both in PHP (exact) and in SQL (collation-aware),
            // and the two must agree.
            if (! is_string($source->slug) || ! preg_match(ComponentProfiles::SLUG_PATTERN, $source->slug)) {
                throw new LogicException('A source slug must be lower-case letters, digits and single hyphens.');
            }
            if ((bool) $source->edition_year_verified !== ($source->edition_year_status === self::YEAR_VERIFIED)) {
                throw new LogicException('edition_year_verified must be true exactly when edition_year_status is "verified".');
            }
            if (! in_array($source->edition_year_status, self::YEAR_STATUSES, true)) {
                throw new LogicException("Unknown edition year status \"{$source->edition_year_status}\".");
            }
            if (self::$writingDecision) {
                return;
            }
            $creatingWithDefaults = ! $source->exists
                && in_array($source->edition_year_status, [self::YEAR_UNVERIFIED, self::YEAR_NOT_APPLICABLE], true);
            if (! $creatingWithDefaults && $source->isDirty(['edition_year_status', 'edition_year_verified'])) {
                throw new LogicException('The edition year status is set only by a bibliographic decision (BibliographicReviewer).');
            }
        });
    }

    public function contributors(): HasMany
    {
        return $this->hasMany(SourceContributor::class, 'source_id')->orderBy('position')->orderBy('id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(BibliographicReview::class, 'source_id')->orderBy('id');
    }

    public function rightsComponents(): HasMany
    {
        return $this->hasMany(RightsComponent::class, 'source_id')->orderBy('id');
    }

    public function archiveRecipes(): HasMany
    {
        return $this->hasMany(ArchiveRecipe::class, 'bibliographic_source_id');
    }

    /**
     * The digital copy link, only when it is a plain https URL.
     */
    public function digitalCopyLink(): ?string
    {
        $url = (string) $this->digital_copy_url;

        return preg_match('#^https://[^\s"<>]+$#i', $url) ? $url : null;
    }
}
