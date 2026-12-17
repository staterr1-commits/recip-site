<?php

namespace App\Support\Attribution;

use App\Models\BibliographicReview;
use App\Models\BibliographicSource;
use App\Models\Person;
use App\Models\SourceContributor;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only writer of bibliographic_reviews and of a source's edition-year
 * status. A process may only propose (the source stays unverified); a person
 * decides. edition_year_verified becomes true only for a person's "verified"
 * decision on the edition year.
 */
final class BibliographicReviewer
{
    /**
     * A proposal from a process (e.g. the V3 evidence check). Never verifies;
     * leaves the source's year status exactly as the last decision left it,
     * except that it can never raise it.
     *
     * @param  list<int>  $evidenceIds
     */
    public function propose(BibliographicSource $source, string $field, ?string $value, string $rationale, array $evidenceIds, string $process): BibliographicReview
    {
        return BibliographicReview::create([
            'source_id' => $source->id,
            'field' => $field,
            'decision' => BibliographicReview::UNVERIFIED,
            'decided_value' => $value,
            'rationale' => $rationale,
            'evidence_ids' => array_values(array_map('intval', $evidenceIds)),
            'reviewer_type' => 'process',
            'reviewer' => $process,
            'reviewed_at' => now(),
            'supersedes_id' => $this->latest($source, $field)?->id,
        ]);
    }

    /**
     * A decision by an identified person.
     *
     * @param  list<int>  $evidenceIds
     * @param  string|null  $attributionStatus  for field "author": catalogue | title_page | attributed | unconfirmed
     */
    public function decide(BibliographicSource $source, string $field, string $decision, ?string $value, string $rationale, array $evidenceIds, string $person, ?string $attributionStatus = null): BibliographicReview
    {
        if (trim($person) === '') {
            throw new InvalidArgumentException('A bibliographic decision needs an identified person.');
        }
        if ($field === 'edition_year' && $decision === BibliographicReview::VERIFIED) {
            if (! preg_match('/^\d{4}$/', (string) $value) || (int) $value < 1400 || (int) $value > (int) now()->year) {
                throw new InvalidArgumentException('A verified edition year must be a four-digit year.');
            }
        }
        if ($field === 'author' && $decision === BibliographicReview::VERIFIED) {
            if (trim((string) $value) === '' || ! in_array($attributionStatus, SourceContributor::STATUSES, true)) {
                throw new InvalidArgumentException('A verified author needs a name and an attribution status.');
            }
        }

        return DB::transaction(function () use ($source, $field, $decision, $value, $rationale, $evidenceIds, $person, $attributionStatus) {
            $review = BibliographicReview::create([
                'source_id' => $source->id,
                'field' => $field,
                'decision' => $decision,
                'decided_value' => $value,
                'rationale' => $rationale,
                'evidence_ids' => array_values(array_map('intval', $evidenceIds)),
                'reviewer_type' => 'person',
                'reviewer' => $person,
                'reviewed_at' => now(),
                'supersedes_id' => $this->latest($source, $field)?->id,
            ]);

            $this->apply($source, $field, $decision, $value, $attributionStatus, $evidenceIds);

            return $review;
        });
    }

    private function apply(BibliographicSource $source, string $field, string $decision, ?string $value, ?string $attributionStatus, array $evidenceIds): void
    {
        BibliographicSource::writingDecision(function () use ($source, $field, $decision, $value, $attributionStatus, $evidenceIds) {
            $source->bibliographic_checked_at = now();

            if ($field === 'edition_year') {
                if ($decision === BibliographicReview::VERIFIED) {
                    $source->edition_year = (int) $value;
                }
                $source->edition_year_status = $decision;
                $source->edition_year_verified = $decision === BibliographicReview::VERIFIED;
            } elseif ($decision === BibliographicReview::VERIFIED) {
                match ($field) {
                    'author' => $this->setAuthor($source, (string) $value, (string) $attributionStatus, $evidenceIds),
                    'title_full', 'publisher', 'place_of_publication', 'edition_statement' => $source->{$field} = $value,
                    'first_published_year_stated' => $source->first_published_year_stated = (int) $value,
                    'digitised_on' => $source->digitised_on = $value,
                };
            }

            $source->save();
        });
    }

    private function setAuthor(BibliographicSource $source, string $name, string $status, array $evidenceIds): void
    {
        $person = Person::query()->firstOrCreate(['display_name' => $name], ['sort_name' => $name]);
        SourceContributor::query()->updateOrCreate(
            ['source_id' => $source->id, 'person_id' => $person->id, 'role' => 'author'],
            ['attribution_status' => $status, 'evidence_item_id' => $evidenceIds[0] ?? null]
        );
    }

    private function latest(BibliographicSource $source, string $field): ?BibliographicReview
    {
        return BibliographicReview::query()->where('source_id', $source->id)->where('field', $field)->orderByDesc('id')->first();
    }
}
