<?php

namespace App\Support\Catalog;

use App\Models\ArchiveRecipe;

/**
 * Admin-only reader of the values the archive itself claims about a recipe's
 * source (book title, author, year, scan link, licence). They are not
 * verified: public pages never use this class; they show only what
 * AttributionPresenter allows. The admin shows them labelled as
 * "archive claim, unverified".
 */
final class ArchiveClaims
{
    public const TITLE_COLUMN = 'source_title';

    public const YEAR_COLUMN = 'source_year_num';

    /** Columns the admin catalog list needs. */
    public const LIST_COLUMNS = ['source_title', 'source_year'];

    public function __construct(
        public readonly ?string $book,
        public readonly ?string $author,
        public readonly ?string $year,
        public readonly ?string $scanUrl,
        public readonly ?string $license,
        public readonly ?string $basisUs,
        public readonly ?string $basisEu,
    ) {}

    public static function for(ArchiveRecipe $recipe): self
    {
        return new self(
            $recipe->source_title,
            $recipe->source_author,
            $recipe->source_year !== null ? (string) $recipe->source_year : null,
            $recipe->source_url,
            $recipe->license_claimed,
            $recipe->rights_basis_us,
            $recipe->rights_basis_eu,
        );
    }
}
