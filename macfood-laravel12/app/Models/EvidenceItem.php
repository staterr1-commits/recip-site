<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A piece of evidence for a bibliographic or rights claim: a catalogue record,
 * a title page, a licence text, a letter... with a stored copy and its SHA-256.
 */
class EvidenceItem extends Model
{
    public const CLAIMS = ['edition_year', 'title', 'author', 'publisher', 'death_year', 'digitised_on', 'rights_status', 'license', 'permission'];

    public const KINDS = ['catalogue_record', 'title_page_text', 'scan_page', 'license_text', 'correspondence', 'legal_opinion', 'other'];

    protected $fillable = [
        'subject_type', 'subject_id', 'claim', 'claimed_value', 'kind', 'url', 'stored_path', 'stored_sha256',
        'excerpt', 'retrieved_at', 'collected_by_type', 'collected_by',
    ];

    protected function casts(): array
    {
        return ['retrieved_at' => 'datetime'];
    }
}
