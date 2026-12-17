<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Something in a source that may carry rights of its own. A present component
 * without a current "cleared" assessment blocks publication.
 */
class RightsComponent extends Model
{
    public const COMPONENTS = [
        'original_text', 'editorial_additions', 'translation', 'notes', 'illustrations',
        'digital_edition', 'title_markup', 'metadata',
    ];

    public const LABELS = [
        'original_text' => 'Original text',
        'editorial_additions' => 'Editorial additions',
        'translation' => 'Translation',
        'notes' => 'Notes',
        'illustrations' => 'Illustrations',
        'digital_edition' => 'Digital edition',
        'title_markup' => 'Title and markup',
        'metadata' => 'Metadata',
    ];

    protected $fillable = ['source_id', 'component', 'present', 'holder_note', 'notes'];

    protected function casts(): array
    {
        return ['present' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $component): void {
            if (! in_array($component->component, self::COMPONENTS, true)) {
                throw new LogicException("Unknown rights component \"{$component->component}\".");
            }
        });
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(BibliographicSource::class, 'source_id');
    }

    public function assessments(): HasMany
    {
        return $this->hasMany(RightsAssessment::class, 'component_id')->orderBy('id');
    }

    public function label(): string
    {
        return self::LABELS[$this->component] ?? $this->component;
    }
}
