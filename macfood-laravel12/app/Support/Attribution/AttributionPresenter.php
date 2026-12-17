<?php

namespace App\Support\Attribution;

use App\Models\ArchiveRecipe;
use App\Models\BibliographicSource;
use App\Models\Recipe;
use App\Models\RightsAssessment;
use App\Models\SourceContributor;
use App\Support\Publication\PublicationGate;

/**
 * The single place that decides what may be said about a recipe's source.
 *
 * - A year is shown only when the edition year is verified by a person
 *   (edition_year_verified and status "verified"). Unverified, conflicting or
 *   missing years give null, and nothing else (first published, author's
 *   death, digitisation, the legacy source_year) is ever used instead.
 * - An author is named only when the attribution is from the catalogue or the
 *   title page; an attribution is shown as such; an unconfirmed one is not shown.
 * - Rights are described only as decisions that a person actually made.
 */
final class AttributionPresenter
{
    private function __construct(private readonly ?BibliographicSource $source) {}

    public static function for(ArchiveRecipe|Recipe $recipe): self
    {
        return new self($recipe->bibliographic_source_id ? $recipe->bibliographicSource : null);
    }

    public static function forSource(?BibliographicSource $source): self
    {
        return new self($source);
    }

    public function hasSource(): bool
    {
        return $this->source !== null;
    }

    public function editionYearForDisplay(): ?int
    {
        $s = $this->source;
        if ($s === null || ! $s->edition_year_verified || $s->edition_year_status !== BibliographicSource::YEAR_VERIFIED) {
            return null;
        }
        $year = (int) $s->edition_year;

        return $year > 0 ? $year : null;
    }

    /**
     * Decade of the verified edition ("1850s"), or null.
     */
    public function eraKey(): ?string
    {
        $year = $this->editionYearForDisplay();

        return $year === null ? null : intdiv($year, 10) * 10 .'s';
    }

    public function titleForDisplay(): ?string
    {
        $title = trim((string) $this->source?->title_short);

        return $title === '' ? null : $title;
    }

    /**
     * "Eliza Leslie", "Eliza Leslie and Jane Doe", "attributed to Judith Cohen
     * Montefiore", or null when no author can be named.
     */
    public function authorLine(): ?string
    {
        $named = $this->authorNames(['catalogue', 'title_page']);
        if ($named !== []) {
            return $this->join($named);
        }
        $attributed = $this->authorNames(['attributed']);

        return $attributed === [] ? null : 'attributed to '.$this->join($attributed);
    }

    /**
     * Authors that structured data may name (catalogue or title page only).
     *
     * @return list<string>
     */
    public function confirmedAuthors(): array
    {
        return $this->authorNames(['catalogue', 'title_page']);
    }

    /**
     * Everything the "Source" block of a page shows.
     *
     * @return array{title: ?string, title_full: ?string, author: ?string, year: ?int, year_note: ?string, publisher: ?string, edition: ?string, link: ?string, link_label: ?string, transcription: ?string}
     */
    public function sourceBlock(): array
    {
        $s = $this->source;
        $year = $this->editionYearForDisplay();
        $link = $s?->digitalCopyLink();

        return [
            'title' => $this->titleForDisplay(),
            'title_full' => $s?->title_full && $s->title_full !== $s->title_short ? $s->title_full : null,
            'author' => $this->authorLine(),
            'year' => $year,
            'year_note' => $s !== null && $year === null && $s->edition_year_status !== BibliographicSource::YEAR_NOT_APPLICABLE
                ? 'The year of this edition has not been confirmed.'
                : null,
            'publisher' => $s?->publisher ?: null,
            'edition' => $s?->edition_statement ?: null,
            'link' => $link,
            'link_label' => $link ? 'Read the source copy on '.($s->digital_copy_provider ?: parse_url($link, PHP_URL_HOST)) : null,
            'transcription' => $s?->transcription_layer ?: null,
        ];
    }

    /**
     * The current rights decisions for the source, as facts (component,
     * jurisdiction, status, date and licence when one was recorded). No
     * conclusion is added that nobody decided.
     *
     * @return list<array{component: string, jurisdiction: string, status: string, decided_on: ?string, license: ?string}>
     */
    public function rightsBlock(): array
    {
        if ($this->source === null) {
            return [];
        }
        $rows = [];
        foreach ($this->source->rightsComponents()->where('present', true)->get() as $component) {
            foreach (PublicationGate::requiredJurisdictions() as $jurisdiction) {
                $current = PublicationGate::currentAssessment($component->id, $jurisdiction);
                $rows[] = [
                    'component' => $component->label(),
                    'jurisdiction' => $jurisdiction,
                    'status' => $current === null ? 'no decision' : ($current->revoked_at ? 'revoked' : str_replace('_', ' ', $current->status)),
                    'decided_on' => $current?->decided_at?->toDateString(),
                    'license' => $current && $current->status === RightsAssessment::CLEARED ? ($current->license_id ?: null) : null,
                ];
            }
        }

        return $rows;
    }

    /**
     * @param  list<string>  $statuses
     * @return list<string>
     */
    private function authorNames(array $statuses): array
    {
        if ($this->source === null) {
            return [];
        }

        return $this->source->contributors
            ->filter(fn (SourceContributor $c) => $c->role === 'author' && in_array($c->attribution_status, $statuses, true))
            ->map(fn (SourceContributor $c) => (string) $c->person?->display_name)
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $names
     */
    private function join(array $names): string
    {
        return count($names) > 1 ? implode(', ', array_slice($names, 0, -1)).' and '.end($names) : $names[0];
    }
}
