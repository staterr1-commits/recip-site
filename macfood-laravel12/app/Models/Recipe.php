<?php

namespace App\Models;

use App\Support\Attribution\AttributionPresenter;
use App\Support\Publication\PublicationGate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * "status" is the editorial state only (draft | in_review | published |
 * withdrawn). Being published is not enough to be shown: PublicationGate also
 * requires a granted publication permission, rights cleared by a person and
 * integrity ok (scopeVisibleOnSite / isVisibleOnSite).
 */
class Recipe extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_IN_REVIEW = 'in_review';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const ORIGIN_KINDS = ['modern', 'legacy_macfood', 'historical'];

    protected $fillable = [
        'legacy_id', 'external_id', 'source_name', 'source_url', 'license',
        'title', 'slug', 'category_id', 'cuisine_id', 'ingredients_raw', 'instructions',
        'image_url', 'image_credit', 'image_license', 'status', 'locale', 'legacy_created_at',
    ];

    protected function casts(): array
    {
        return [
            'legacy_created_at' => 'datetime',
            'bibliographic_source_id' => 'integer',
            'integrity_checked_at' => 'datetime',
        ];
    }

    public function bibliographicSource(): BelongsTo
    {
        return $this->belongsTo(BibliographicSource::class, 'bibliographic_source_id');
    }

    public function attribution(): AttributionPresenter
    {
        return AttributionPresenter::for($this);
    }

    /**
     * Recipes that visitors may see in the given scope (see PublicationGate).
     */
    public function scopeVisibleOnSite(Builder $query, string $scope): Builder
    {
        return PublicationGate::applyVisibility($query, $scope);
    }

    public function isVisibleOnSite(string $scope = PublicationPermission::SCOPE_WEB_PAGE): bool
    {
        return app(PublicationGate::class)->evaluate($this, $scope)->allowed;
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function cuisine(): BelongsTo
    {
        return $this->belongsTo(Cuisine::class);
    }

    public function ingredients(): HasMany
    {
        return $this->hasMany(RecipeIngredient::class)->orderBy('position');
    }

    /**
     * Editorial state only. Not enough to be shown: use visibleOnSite().
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('status'), self::STATUS_PUBLISHED);
    }

    /**
     * Recipes that search engines may index: the same set the sitemap lists.
     */
    public function scopeIndexable(Builder $query): Builder
    {
        return $this->scopeVisibleOnSite($query, PublicationPermission::SCOPE_SITEMAP);
    }

    /**
     * Case-insensitive search in titles and ingredient names.
     */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $query;
        }

        $like = '%'.addcslashes($term, '%_\\').'%';

        return $query->where(function (Builder $q) use ($like) {
            $q->where('title', 'like', $like)
                ->orWhereHas('ingredients', fn (Builder $i) => $i->where('name', 'like', $like));
        });
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    public function isIndexable(): bool
    {
        return $this->isVisibleOnSite(PublicationPermission::SCOPE_SITEMAP);
    }

    /**
     * Splits the stored instructions into display paragraphs.
     *
     * Presentation only: the stored text is never modified. Line breaks are
     * normalised, "step N" marker lines and leading step numbers are dropped,
     * and stray checkbox / zero-width characters are removed from the output.
     *
     * @return list<string>
     */
    public function instructionSteps(): array
    {
        $text = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", (string) $this->instructions);
        $text = str_replace(["\u{200B}", "\u{FEFF}", '▢'], '', $text);

        $steps = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim(preg_replace('/\s+/u', ' ', $line));
            if ($line === '' || preg_match('/^(step\s*\d+|\d+)\s*[:.)\-]?$/iu', $line)) {
                continue;
            }
            $line = preg_replace('/^(step\s*\d+\s*[:.)\-]?\s*|\d+\s*[.)]\s+)/iu', '', $line);
            if ($line !== '') {
                $steps[] = $line;
            }
        }

        return $steps;
    }

    public function metaDescription(): string
    {
        $parts = array_filter([$this->category?->name, $this->cuisine?->name ? $this->cuisine->name.' cuisine' : null]);
        $count = $this->ingredients->count();

        return sprintf(
            '%s: step-by-step %s recipe%s.',
            $this->title,
            strtolower(implode(', ', $parts)) ?: 'home-cooking',
            $count ? " with {$count} ingredients" : ''
        );
    }

    /**
     * Basic schema.org/Recipe structured data.
     *
     * @return array<string, mixed>
     */
    public function toSchemaOrg(): array
    {
        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'Recipe',
            'name' => $this->title,
            'url' => route('recipes.show', $this),
            'description' => $this->metaDescription(),
            'recipeCategory' => $this->category?->name,
            'recipeCuisine' => $this->cuisine?->name,
            'recipeIngredient' => $this->ingredients
                ->map(fn (RecipeIngredient $i) => trim(($i->quantity ? $i->quantity.' ' : '').$i->name))
                ->values()->all(),
            'recipeInstructions' => array_map(
                fn (string $step) => ['@type' => 'HowToStep', 'text' => $step],
                $this->instructionSteps()
            ),
            'datePublished' => $this->created_at?->toDateString(),
            'publisher' => ['@type' => 'Organization', 'name' => config('app.name')],
        ];

        return array_filter($data, fn ($v) => $v !== null && $v !== []);
    }
}
