<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SourceContributor extends Model
{
    public const ROLES = ['author', 'editor', 'translator', 'illustrator', 'annotator', 'compiler'];

    /** catalogue / title_page: shown as the author; attributed: shown as "attributed to"; unconfirmed: not shown. */
    public const STATUSES = ['catalogue', 'title_page', 'attributed', 'unconfirmed'];

    protected $fillable = ['source_id', 'person_id', 'role', 'attribution_status', 'evidence_item_id', 'position'];

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(BibliographicSource::class, 'source_id');
    }
}
