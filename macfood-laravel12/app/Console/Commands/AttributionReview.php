<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\DecisionCommand;
use App\Models\BibliographicReview;
use App\Support\Attribution\BibliographicReviewer;
use Illuminate\Console\Command;

/**
 * A bibliographic decision by an identified person, e.g.
 *   php artisan attribution:review <source> --field=edition_year --decision=verified --value=1853 \
 *       --rationale="Title page of the transcribed copy" --evidence=12 --reviewer="Jane Doe"
 */
class AttributionReview extends Command
{
    use DecisionCommand;

    protected $signature = 'attribution:review
        {source : Source id or slug}
        {--field= : edition_year | title_full | author | publisher | place_of_publication | edition_statement | first_published_year_stated | digitised_on}
        {--decision= : verified | unverified | conflict}
        {--value= : The decided value (year, name, text)}
        {--attribution-status= : For --field=author: catalogue | title_page | attributed | unconfirmed}
        {--rationale= : Why (required)}
        {--evidence=* : Evidence item ids}
        {--reviewer= : Name of the person deciding (required)}
        {--dry-run : Run in a transaction that is rolled back}
        {--yes : Do not ask for confirmation}';

    protected $description = 'Record a bibliographic decision made by a person (stage 2)';

    public function handle(BibliographicReviewer $reviewer): int
    {
        $person = $this->requirePerson('reviewer');
        $source = $this->findSource((string) $this->argument('source'));
        if ($person === null || $source === null) {
            return self::FAILURE;
        }
        $field = (string) $this->option('field');
        $decision = (string) $this->option('decision');
        if (! in_array($field, BibliographicReview::FIELDS, true) || ! in_array($decision, BibliographicReview::DECISIONS, true)) {
            $this->error('--field and --decision must be one of the listed values.');

            return self::FAILURE;
        }
        $value = $this->option('value');
        $evidence = array_map('intval', (array) $this->option('evidence'));

        return $this->runDecision(
            "Source #{$source->id} {$source->slug}: {$field} → {$decision}".($value !== null ? " ({$value})" : '')." by {$person}",
            function () use ($reviewer, $source, $field, $decision, $value, $evidence, $person) {
                $review = $reviewer->decide($source, $field, $decision, $value, (string) $this->option('rationale'), $evidence, $person, $this->option('attribution-status'));
                $source->refresh();

                return "review #{$review->id}; edition year status: {$source->edition_year_status}".($source->edition_year_verified ? " ({$source->edition_year})" : '');
            }
        );
    }
}
