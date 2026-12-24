<?php

namespace App\Models;

use App\Support\Archive\ArchiveZipReader;
use App\Support\Archive\CatalogRecord;
use App\Support\Attribution\AttributionPresenter;
use App\Support\Catalog\CatalogDirectory;
use App\Support\Gutenberg\GutenbergReading;
use App\Support\Media\RecipeImage;
use App\Support\Publication\PublicationGate;
use App\Support\Text\PublicText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Routing\Exceptions\UrlGenerationException;
use Illuminate\Support\Str;

/**
 * A recipe from the open-recipe-archive pilot. Records are imported as
 * drafts and drafts are never shown on the site.
 *
 * "status" is the editorial state only (draft | in_review | published |
 * withdrawn). The model can never set "published": a save that asks for it
 * (or for an unknown value) stores "draft" (see booted()); only
 * EditorialDecisions publishes, by a person's journaled decision. Being
 * published is also not enough to be shown: PublicationGate additionally
 * requires a granted publication permission, rights cleared by a person,
 * integrity ok and a record outside the demo block (DemoBlocklist).
 *
 * Integrity: "ok" is written only by IntegrityChecker (integrity:check). A
 * save never stores "ok", and changing a checked field of the content resets
 * the record to "unchecked".
 *
 * The legacy provenance columns (source_year, source_author, source_title,
 * source_url, license_claimed, rights_*, text_layer, editor_credit) are kept
 * unchanged as imported but are not used for display: everything shown about
 * the source comes from AttributionPresenter.
 */
class ArchiveRecipe extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_IN_REVIEW = 'in_review';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_WITHDRAWN = 'withdrawn';

    /**
     * Editorial states a save may store. "published" is deliberately absent.
     */
    public const SAVEABLE_STATUSES = [self::STATUS_DRAFT, self::STATUS_IN_REVIEW, self::STATUS_WITHDRAWN];

    /**
     * Columns compared by the integrity check: changing one resets integrity.
     */
    public const INTEGRITY_COLUMNS = [
        'collection', 'source_slug', 'record_sha256', 'title_original', 'body_markdown',
        'ingredients', 'directions', 'source_author', 'source_title', 'source_year',
        'source_url', 'license_claimed',
    ];

    /**
     * Values of INTEGRITY_COLUMNS of this record, in that order.
     *
     * @return list<mixed>
     */
    public function integrityValues(): array
    {
        return array_map(fn (string $column) => $this->getAttribute($column), self::INTEGRITY_COLUMNS);
    }

    /**
     * Values of INTEGRITY_COLUMNS as the import writes them from one archive
     * record (ArchiveZipReader::records()), in the same order.
     *
     * @param  array{collection: string, sha256: string, data: array}  $rec
     * @return list<mixed>
     */
    public static function integrityValuesFromArchive(array $rec): array
    {
        $d = $rec['data'];
        $parsed = ArchiveZipReader::parseBody((string) ($d['body'] ?? ''));
        // Records of metadata-only sources are stored without text.
        $group = config('archive_catalog.sources.'.$rec['collection'].'|'.($d['source_title'] ?? '').'.group');
        $textless = in_array($group, (array) config('archive_catalog.metadata_only_groups', []), true);

        return [
            $rec['collection'], $d['slug'] ?? null, $rec['sha256'], $d['title'] ?? null, $textless ? null : ($d['body'] ?? null),
            $textless ? null : $parsed['ingredients'], $textless ? null : $parsed['directions'],
            ($d['author'] ?? '') !== '' ? $d['author'] : null, $d['source_title'] ?? null,
            isset($d['source_year']) ? (string) $d['source_year'] : null, $d['source_url'] ?? null, $d['license'] ?? null,
        ];
    }

    /**
     * Language of every archive record (the source books are in English).
     */
    public const LOCALE = 'en';

    /**
     * Columns a listing card needs; the large text/JSON columns are left out.
     */
    public const LISTING_COLUMNS = [
        'id', 'collection', 'source_slug', 'title', 'title_original',
        'bibliographic_source_id', 'status', 'culture', 'origin_type', 'title_suffix',
    ];

    public const ORIGIN_ARCHIVE = 'open-recipe-archive';

    public const ORIGIN_GUTENBERG = 'project-gutenberg';

    protected $fillable = [
        'batch_id', 'collection', 'source_slug', 'md_path', 'jsonl_line', 'record_sha256',
        'title', 'title_original', 'body_markdown', 'ingredients', 'directions',
        'duplicate_group', 'similar_to', 'quality_flags', 'incomplete_reasons', 'needs_review',
        'source_author', 'source_title', 'source_year', 'source_url',
        'license_claimed', 'rights_group', 'rights_basis_us', 'rights_basis_eu', 'text_layer', 'editor_credit',
        'culture', 'collection_name', 'source_tags', 'source_year_num', 'content_sha256', 'content_policy', 'exclusion_reason',
        'origin_type', 'title_suffix', 'source_locator',
    ];

    protected function casts(): array
    {
        return [
            'ingredients' => 'array',
            'directions' => 'array',
            'similar_to' => 'array',
            'quality_flags' => 'array',
            'incomplete_reasons' => 'array',
            'needs_review' => 'boolean',
            'rights_group' => 'integer',
            'jsonl_line' => 'integer',
            'bibliographic_source_id' => 'integer',
            'recipe_year' => 'integer',
            'integrity_checked_at' => 'datetime',
            'published_at' => 'datetime',
            'source_tags' => 'array',
            'source_year_num' => 'integer',
            'duplicate_of_id' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // The model never publishes: "published" (or anything unknown) is stored as a draft.
        static::saving(function (ArchiveRecipe $recipe): void {
            if (! in_array($recipe->status, self::SAVEABLE_STATUSES, true)) {
                $recipe->status = self::STATUS_DRAFT;
            }
            Recipe::guardIntegrity($recipe, self::INTEGRITY_COLUMNS);
        });
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ArchiveImportBatch::class, 'batch_id');
    }

    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'duplicate_of_id');
    }

    public function editions(): HasMany
    {
        return $this->hasMany(RecipeEdition::class)->orderByDesc('version');
    }

    public function mediaAttachments(): MorphMany
    {
        return $this->morphMany(MediaAttachment::class, 'attachable');
    }

    /** The record keeps metadata only: no text may be shown or published. */
    public function isMetadataOnly(): bool
    {
        return $this->content_policy === CatalogRecord::METADATA_ONLY;
    }

    public function cultureLabel(): ?string
    {
        return $this->culture === null ? null
            : (CatalogDirectory::label(CatalogDirectory::canonical((string) $this->culture)) ?? ucwords(str_replace('-', ' ', (string) $this->culture)));
    }

    public function bibliographicSource(): BelongsTo
    {
        return $this->belongsTo(BibliographicSource::class, 'bibliographic_source_id');
    }

    /**
     * Editorial state only. Not enough to be shown: use visibleOnSite().
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('status'), self::STATUS_PUBLISHED);
    }

    /**
     * Records that visitors may see in the given scope (see PublicationGate).
     */
    public function scopeVisibleOnSite(Builder $query, string $scope): Builder
    {
        return PublicationGate::applyVisibility($query, $scope);
    }

    public function attribution(): AttributionPresenter
    {
        return AttributionPresenter::for($this);
    }

    public function allowsStructuredData(): bool
    {
        return app(PublicationGate::class)->evaluate($this, PublicationPermission::SCOPE_STRUCTURED_DATA)->allowed;
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    /**
     * Title exactly as in the source book (never corrected).
     */
    public function displayTitle(): string
    {
        // A plain-text transcription sets its headings in capitals; the
        // importer keeps that heading in title_original and stores the
        // same words in normal case in title (nothing else changes).
        // The words stay as printed; PublicText only repairs the form
        // (stray transcription marks, capitals, look-alike letters).
        if ($this->origin_type === self::ORIGIN_GUTENBERG) {
            return PublicText::title(PublicText::withoutMarkup((string) ($this->title ?: $this->title_original)));
        }

        return PublicText::title((string) ($this->title_original ?: $this->title));
    }

    /**
     * Title for the public page: the source title and, when several records
     * share it, the book after it (title_suffix, content:title-suffixes), the
     * edition year when it is verified (AttributionPresenter) and a number
     * when the title repeats within the book.
     */
    public function publicTitle(?string $base = null): string
    {
        $base ??= $this->displayTitle();
        if (! $this->title_suffix) {
            return $base;
        }
        [$book, $n] = array_pad(explode('#', (string) $this->title_suffix, 2), 2, null);
        $year = $this->bibliographic_source_id ? $this->attribution()->editionYearForDisplay() : null;

        return $base.' ('.implode(', ', array_filter([$book, $year ? (string) $year : null, $n ? 'no. '.$n : null])).')';
    }

    public function collectionLabel(): string
    {
        return self::labelForCollection((string) $this->collection);
    }

    /**
     * Display name of a collection slug (config label, else the slug in words).
     */
    public static function labelForCollection(string $collection): string
    {
        return config('macfood.archive_collections.'.$collection)
            ?? config('archive_catalog.collections.'.$collection.'.name')
            ?? ucwords(str_replace('-', ' ', $collection));
    }

    public function collectionUrl(): string
    {
        return route('archive-recipes.collection', ['collection' => $this->collection]);
    }

    /**
     * URL of the record page, or null when the stored collection or slug does
     * not fit the route ([a-z0-9-]+, as the sitemap requires), for example an
     * empty slug: route() fails on an empty part and would build a dead link
     * for any other invalid one. Nothing is generated or changed: such a
     * record has no page and no link.
     */
    public function pageUrl(): ?string
    {
        foreach (['collection', 'source_slug'] as $part) {
            if (preg_match('/^[a-z0-9-]+$/', (string) $this->getRawOriginal($part)) !== 1) {
                return null;
            }
        }
        try {
            return $this->url();
        } catch (UrlGenerationException) {
            return null;
        }
    }

    public function url(): string
    {
        return route('archive-recipes.show', ['collection' => $this->collection, 'slug' => $this->source_slug]);
    }

    /**
     * Ingredient lines for display, as stored (presentation trims blanks only).
     *
     * @return list<string>
     */
    public function ingredientLines(): array
    {
        return array_values(array_filter(array_map(
            fn ($line) => trim((string) $line),
            (array) $this->ingredients
        ), fn (string $line) => $line !== ''));
    }

    /**
     * @return list<string>
     */
    public function directionSteps(): array
    {
        return array_values(array_filter(array_map(
            fn ($line) => trim((string) $line),
            (array) $this->directions
        ), fn (string $line) => $line !== ''));
    }

    /** @var array{0: list<string>, 1: list<string>}|null */
    private ?array $reading = null;

    /**
     * The original text as the public page reads it: for a Project Gutenberg
     * record the lines read again from the stored book text (see
     * GutenbergReading: method steps no longer lose wrapped lines), for any
     * other record the stored lines; both with the form repaired by
     * PublicText. No word or quantity is changed; the stored columns stay
     * as they are.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    public function readingLines(): array
    {
        if ($this->reading !== null) {
            return $this->reading;
        }
        $lines = [$this->ingredientLines(), $this->directionSteps()];
        if ($this->origin_type === self::ORIGIN_GUTENBERG && ! $this->isMetadataOnly() && trim((string) $this->body_markdown) !== '') {
            $lines = GutenbergReading::read((string) $this->body_markdown, $lines[0]) ?? $lines;
        }

        $gutenberg = $this->origin_type === self::ORIGIN_GUTENBERG;

        return $this->reading = [PublicText::lines($lines[0], $gutenberg), PublicText::lines($lines[1], $gutenberg)];
    }

    /**
     * The heading as printed, for display under the title (transcription
     * marks removed, words unchanged), or null when it reads the same as
     * the title.
     */
    public function originalTitleForDisplay(): ?string
    {
        if (! $this->title_original) {
            return null;
        }
        $original = PublicText::clean(PublicText::withoutMarkup((string) $this->title_original));

        return $original !== '' && $original !== $this->shownTitle() ? $original : null;
    }

    /** The approved edition the page shows, while it still matches the archived original. */
    public function shownEdition(): ?RecipeEdition
    {
        return $this->editions->where('status', 'approved')->where('based_on_sha256', $this->record_sha256)->sortByDesc('version')->first();
    }

    /** Title the page shows: the approved edition's, else the source title. */
    public function shownTitle(): string
    {
        $edition = $this->shownEdition();

        return $edition?->title ? PublicText::title($edition->title) : $this->displayTitle();
    }

    /**
     * The ingredient lines and steps the public page shows: an approved
     * edition while it still matches the archived original, else the original.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    public function shownLines(): array
    {
        $edition = $this->shownEdition();

        return $edition
            ? [PublicText::lines((array) $edition->ingredients, $this->origin_type === self::ORIGIN_GUTENBERG), PublicText::lines((array) $edition->directions, $this->origin_type === self::ORIGIN_GUTENBERG)]
            : $this->readingLines();
    }

    public function metaDescription(): string
    {
        $a = $this->attribution();
        $year = $a->editionYearForDisplay();
        $author = $a->authorLine();
        $book = $a->titleForDisplay();

        [$ingredients, $steps] = $this->shownLines();
        $i = count($ingredients);
        $s = count($steps);
        $steps = $s.' '.Str::plural('step', $s);
        // The same number the page title carries when a title repeats in a book,
        // so two recipes of one name never share a description.
        $n = $this->title_suffix ? (explode('#', (string) $this->title_suffix, 2)[1] ?? null) : null;

        return sprintf(
            '%s%s: a historical recipe%s%s%s, %s.',
            $this->shownTitle(),
            $n ? ' (no. '.$n.')' : '',
            $book ? ' from '.$book : '',
            $year ? " ({$year})" : '',
            $author ? ($book ? '' : ' from a book').' by '.$author : '',
            $i > 0
                ? 'with '.$i.' '.Str::plural('ingredient', $i).' and '.$steps
                : 'with the full method in '.$steps
        );
    }

    /**
     * schema.org/Recipe structured data, crediting the source edition.
     * The book's datePublished only for a verified edition year; the page's
     * datePublished only from an editorial publication (published_at); authors
     * only from the catalogue or title page; no licence is claimed.
     *
     * @return array<string, mixed>
     */
    public function toSchemaOrg(?array $ingredients = null, ?array $steps = null): array
    {
        // The lines the page shows (an approved edition when there is one).
        [$readIngredients, $readSteps] = $ingredients === null || $steps === null ? $this->shownLines() : [[], []];
        $ingredients = array_values($ingredients ?? $readIngredients);
        $steps = array_values($steps ?? $readSteps);
        $a = $this->attribution();
        $authors = array_map(fn (string $name) => ['@type' => 'Person', 'name' => $name], $a->confirmedAuthors());
        $block = $a->sourceBlock();

        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'Recipe',
            'name' => $this->publicTitle($this->shownTitle()),
            'url' => $this->url(),
            'description' => $this->metaDescription(),
            'recipeIngredient' => $ingredients,
            'recipeInstructions' => array_map(
                fn (string $step) => ['@type' => 'HowToStep', 'text' => $step],
                $steps
            ),
        ];
        // A recipe printed as running text has no list (its quantities are in the steps).
        if ($ingredients === []) {
            unset($data['recipeIngredient']);
        }
        // A cuisine, never a collection or book name; none when the record has no known cuisine.
        if ($this->culture !== null && ($cuisine = CatalogDirectory::label(CatalogDirectory::canonical((string) $this->culture))) !== null) {
            $data['recipeCuisine'] = $cuisine;
        }
        // An image only with cleared rights and an approved ALT text (Г-31).
        if (($image = RecipeImage::for($this)) !== null) {
            $data['image'] = [$image->url];
        }
        if ($a->hasSource()) {
            $data['isBasedOn'] = array_filter([
                '@type' => 'Book',
                'name' => $block['title'],
                'datePublished' => $a->editionYearForDisplay() ? (string) $a->editionYearForDisplay() : null,
                'author' => match (count($authors)) {
                    0 => null, 1 => $authors[0], default => $authors
                },
                'url' => $block['link'],
            ], fn ($v) => $v !== null);
        }
        if ($authors !== []) {
            $data['author'] = count($authors) === 1 ? $authors[0] : $authors;
        }
        if ($this->published_at !== null) {
            $data['datePublished'] = $this->published_at->toDateString();
        }

        return $data;
    }
}
