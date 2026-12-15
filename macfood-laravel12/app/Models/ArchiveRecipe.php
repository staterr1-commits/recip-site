<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A recipe from the open-recipe-archive pilot. Records are imported as
 * drafts and drafts are never shown on the site. The model cannot publish:
 * every save forces "draft" (see booted()). A page exists only for records
 * whose status is "published".
 */
class ArchiveRecipe extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    /**
     * Language of every archive record (the source books are in English).
     */
    public const LOCALE = 'en';

    /**
     * Columns a listing card needs; the large text/JSON columns are left out.
     */
    public const LISTING_COLUMNS = [
        'id', 'collection', 'source_slug', 'title', 'title_original',
        'source_title', 'source_author', 'source_year', 'status',
    ];

    protected $fillable = [
        'batch_id', 'collection', 'source_slug', 'md_path', 'jsonl_line', 'record_sha256',
        'title', 'title_original', 'body_markdown', 'ingredients', 'directions',
        'duplicate_group', 'similar_to', 'quality_flags', 'incomplete_reasons', 'needs_review',
        'source_author', 'source_title', 'source_year', 'source_url',
        'license_claimed', 'rights_group', 'rights_basis_us', 'rights_basis_eu', 'text_layer', 'editor_credit',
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
        ];
    }

    protected static function booted(): void
    {
        // Whatever is passed in, a pilot record is always a draft.
        static::saving(function (ArchiveRecipe $recipe): void {
            $recipe->status = self::STATUS_DRAFT;
        });
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ArchiveImportBatch::class, 'batch_id');
    }

    /**
     * Records that visitors may see.
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('status'), self::STATUS_PUBLISHED);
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
        return (string) ($this->title_original ?: $this->title);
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
            ?? ucwords(str_replace('-', ' ', $collection));
    }

    public function collectionUrl(): string
    {
        return route('archive-recipes.collection', ['collection' => $this->collection]);
    }

    public function url(): string
    {
        return route('archive-recipes.show', ['collection' => $this->collection, 'slug' => $this->source_slug]);
    }

    /**
     * Link to the scanned/transcribed source, only if it is a plain https URL.
     */
    public function sourceLink(): ?string
    {
        $url = (string) $this->source_url;

        return preg_match('#^https://[^\s"<>]+$#i', $url) ? $url : null;
    }

    public function sourceSiteName(): ?string
    {
        $host = strtolower((string) parse_url((string) $this->sourceLink(), PHP_URL_HOST));

        return match (true) {
            $host === '' => null,
            str_ends_with($host, 'gutenberg.org') => 'Project Gutenberg',
            str_ends_with($host, 'archive.org') => 'Internet Archive',
            default => $host,
        };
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

    public function metaDescription(): string
    {
        return sprintf(
            '%s: a historical recipe from %s (%s)%s, with %d ingredients and %d steps.',
            $this->displayTitle(),
            $this->source_title,
            $this->source_year,
            $this->source_author ? ' by '.$this->source_author : '',
            count($this->ingredientLines()),
            count($this->directionSteps())
        );
    }

    /**
     * schema.org/Recipe structured data, crediting the original book.
     *
     * @return array<string, mixed>
     */
    public function toSchemaOrg(): array
    {
        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'Recipe',
            'name' => $this->displayTitle(),
            'url' => $this->url(),
            'description' => $this->metaDescription(),
            'recipeCuisine' => $this->collectionLabel(),
            'recipeIngredient' => $this->ingredientLines(),
            'recipeInstructions' => array_map(
                fn (string $step) => ['@type' => 'HowToStep', 'text' => $step],
                $this->directionSteps()
            ),
            'isBasedOn' => array_filter([
                '@type' => 'Book',
                'name' => $this->source_title,
                'datePublished' => $this->source_year,
                'author' => $this->source_author ? ['@type' => 'Person', 'name' => $this->source_author] : null,
                'url' => $this->sourceLink(),
            ]),
        ];
        if ($this->source_author) {
            $data['author'] = ['@type' => 'Person', 'name' => $this->source_author];
        }

        return $data;
    }
}
