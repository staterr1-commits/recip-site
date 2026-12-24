<?php

namespace App\Support\Catalog;

use App\Models\ArchiveRecipe;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Filters, search and sorting of the historical catalog. Used by the admin
 * catalog (all records) and by the public catalog (on top of the
 * publication gate, which always applies there).
 */
final class CatalogFilters
{
    public const SORTS = [
        'title' => ['title', 'asc'],
        '-title' => ['title', 'desc'],
        'year' => [ArchiveClaims::YEAR_COLUMN, 'asc'],
        '-year' => [ArchiveClaims::YEAR_COLUMN, 'desc'],
        'newest' => ['id', 'desc'],
        'oldest' => ['id', 'asc'],
    ];

    /**
     * Filters the public catalog may use. Book, decade and year sorting rely on
     * unverified archive claims, so they are admin-only until verified edition
     * years exist (AttributionPresenter).
     */
    public const PUBLIC_KEYS = ['q', 'culture', 'collection', 'theme', 'sort'];

    public const PUBLIC_SORTS = ['title', '-title'];

    public const ADMIN_KEYS = ['source', 'decade', 'group', 'policy', 'excluded', 'review', 'status', 'duplicates'];

    public function __construct(public readonly array $values) {}

    public static function fromRequest(Request $request, bool $admin): self
    {
        $keys = $admin ? array_merge(self::PUBLIC_KEYS, self::ADMIN_KEYS) : self::PUBLIC_KEYS;
        $values = [];
        foreach ($keys as $key) {
            $v = $request->query($key);
            if (is_string($v) && trim($v) !== '') {
                $values[$key] = mb_substr(trim($v), 0, 200);
            }
        }
        if (isset($values['sort']) && (! isset(self::SORTS[$values['sort']]) || (! $admin && ! in_array($values['sort'], self::PUBLIC_SORTS, true)))) {
            unset($values['sort']);
        }
        if (isset($values['decade']) && preg_match('/^\d{3}0$/', $values['decade']) !== 1) {
            unset($values['decade']);
        }

        return new self($values);
    }

    public function apply(Builder $query): Builder
    {
        $v = $this->values;
        $t = $query->getModel()->getTable();

        if (isset($v['q'])) {
            $term = $v['q'];
            $driver = $query->getConnection()->getDriverName();
            if (in_array($driver, ['mysql', 'mariadb'], true) && mb_strlen($term) >= 3) {
                $query->whereFullText(["{$t}.title", "{$t}.title_original", "{$t}.body_markdown"], $term);
            } else {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $query->where(fn (Builder $q) => $q->where("{$t}.title", 'like', $like)->orWhere("{$t}.title_original", 'like', $like));
            }
        }
        foreach (['culture' => 'culture', 'collection' => 'collection', 'source' => ArchiveClaims::TITLE_COLUMN, 'status' => 'status', 'policy' => 'content_policy'] as $key => $column) {
            if (isset($v[$key])) {
                // A cuisine filter also matches its alias codes (archive_catalog.culture_aliases).
                $key === 'culture'
                    ? $query->whereIn("{$t}.{$column}", CatalogDirectory::members(CatalogDirectory::canonical((string) $v[$key])))
                    : $query->where("{$t}.{$column}", $v[$key]);
            }
        }
        if (isset($v['theme'])) {
            // Public and admin: published themes only (a draft theme is not a filter).
            $query->whereIn("{$t}.id", fn ($sub) => $sub->select('catalog_theme_items.archive_recipe_id')
                ->from('catalog_theme_items')
                ->join('catalog_themes', 'catalog_themes.id', '=', 'catalog_theme_items.catalog_theme_id')
                ->where('catalog_themes.slug', $v['theme'])
                ->where('catalog_themes.status', 'published'));
        }
        if (isset($v['decade'])) {
            $query->whereBetween("{$t}.".ArchiveClaims::YEAR_COLUMN, [(int) $v['decade'], (int) $v['decade'] + 9]);
        }
        if (isset($v['group']) && ctype_digit($v['group'])) {
            $query->where("{$t}.rights_group", (int) $v['group']);
        }
        if (isset($v['excluded'])) {
            match ($v['excluded']) {
                'none' => $query->whereNull("{$t}.exclusion_reason"),
                'any' => $query->whereNotNull("{$t}.exclusion_reason"),
                default => $query->where("{$t}.exclusion_reason", $v['excluded']),
            };
        }
        if (isset($v['review'])) {
            $query->where("{$t}.needs_review", $v['review'] === 'yes');
        }
        if (($v['duplicates'] ?? null) === 'yes') {
            $query->whereNotNull("{$t}.duplicate_of_id");
        }

        [$column, $direction] = self::SORTS[$v['sort'] ?? 'title'];
        $query->orderBy("{$t}.{$column}", $direction)->orderBy("{$t}.id");

        return $query;
    }

    public function has(string $key): bool
    {
        return isset($this->values[$key]);
    }

    public function isFiltered(): bool
    {
        return array_diff_key($this->values, ['sort' => true]) !== [];
    }

    /** Facet lists (value => count) for the admin sidebar. */
    public static function facet(string $column): array
    {
        return ArchiveRecipe::query()->selectRaw("{$column} as v, count(*) as n")->groupBy($column)
            ->orderBy($column)->toBase()->get()->filter(fn ($r) => $r->v !== null)
            ->mapWithKeys(fn ($r) => [(string) $r->v => (int) $r->n])->all();
    }
}
