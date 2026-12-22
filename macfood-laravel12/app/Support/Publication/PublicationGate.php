<?php

namespace App\Support\Publication;

use App\Models\ArchiveRecipe;
use App\Models\BibliographicSource;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use App\Models\RightsAssessment;
use App\Models\RightsComponent;
use App\Support\Archive\CatalogRecord;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use InvalidArgumentException;

/**
 * The server-side rule for showing a recipe. A recipe may be shown only when
 * all four independent states agree:
 *
 *  0. demo block (archive records only, checked first): the record is not one
 *     of the demonstration records of DemoBlocklist, and that list is
 *     available — otherwise every archive record is refused (fail-closed);
 *  1. editorial: status = published (and, for archive records, no open needs_review);
 *  2. integrity: integrity_status = ok;
 *  3. rights: its source has a component profile (macfood.publication.source_profiles;
 *     none = unknown type = refused), every component the profile requires
 *     exists as a present rights component (a missing one, or one marked not
 *     present, is refused — never ignored), and each present component has a
 *     current, effective "cleared" decision for every required jurisdiction
 *     (config macfood.publication.required_jurisdictions);
 *  4. permission: its current publication permission is "granted" and covers
 *     the requested scope.
 *
 * evaluate() checks one record in PHP and explains why it is refused;
 * applyVisibility() adds exactly the same rule to a query, so listings,
 * search and the sitemap can never show what evaluate() would refuse
 * (PublicationGateTest compares the two).
 */
final class PublicationGate
{
    public function evaluate(ArchiveRecipe|Recipe $recipe, string $scope = PublicationPermission::SCOPE_WEB_PAGE, ?CarbonInterface $at = null): GateResult
    {
        self::assertScope($scope);
        $at ??= now();

        // 0. The demo block comes first: no other state can lift it.
        if ($recipe instanceof ArchiveRecipe && ($demo = DemoBlocklist::refusal($recipe)) !== null) {
            return new GateResult(false, [$demo]);
        }

        $reasons = [];

        if ($recipe->status !== $recipe::STATUS_PUBLISHED) {
            $reasons[] = 'editorial_status_not_published';
        }
        if ($recipe instanceof ArchiveRecipe && (bool) $recipe->needs_review) {
            $reasons[] = 'needs_review_open';
        }
        // A record kept as metadata only, or excluded from the catalog
        // (non-food, duplicate), can never be published.
        if ($recipe instanceof ArchiveRecipe && $recipe->content_policy !== CatalogRecord::FULL_TEXT) {
            $reasons[] = 'content_metadata_only';
        }
        if ($recipe instanceof ArchiveRecipe && $recipe->exclusion_reason !== null) {
            $reasons[] = 'catalog_excluded';
        }
        if ($recipe->integrity_status !== 'ok') {
            $reasons[] = 'integrity_not_ok';
        }

        $permission = PublicationPermission::query()
            ->where('publishable_type', Publishable::typeOf($recipe))
            ->where('publishable_id', $recipe->getKey())
            ->orderByDesc('id')
            ->first();
        if ($permission === null) {
            $reasons[] = 'permission_missing';
        } elseif ($permission->status !== PublicationPermission::GRANTED) {
            $reasons[] = 'permission_'.$permission->status;
        } elseif (! $permission->allowsScope($scope)) {
            $reasons[] = 'permission_scope_excludes_'.$scope;
        }

        $reasons = array_merge($reasons, self::rightsProblems($recipe->bibliographic_source_id, $at));

        return new GateResult($reasons === [], $reasons);
    }

    /**
     * Why the rights of a source do not allow publication (empty list: they do).
     *
     * @return list<string>
     */
    public static function rightsProblems(?int $sourceId, ?CarbonInterface $at = null): array
    {
        $at ??= now();
        if ($sourceId === null) {
            return ['source_missing'];
        }

        $problems = [];
        $all = RightsComponent::query()->where('source_id', $sourceId)->orderBy('id')->get();

        $required = ComponentProfiles::requiredFor(BibliographicSource::query()->whereKey($sourceId)->value('slug'));
        if ($required === null) {
            $problems[] = 'component_profile_unknown';
        } else {
            foreach ($required as $name) {
                $row = $all->first(fn (RightsComponent $c) => $c->component === $name);
                if ($row === null) {
                    $problems[] = "required_component_missing:{$name}";
                } elseif (! $row->present) {
                    $problems[] = "required_component_not_present:{$name}";
                }
            }
        }

        $components = $all->filter(fn (RightsComponent $c) => $c->present)->values();
        if ($components->isEmpty()) {
            $problems[] = 'rights_components_missing';

            return $problems;
        }

        foreach ($components as $component) {
            foreach (self::requiredJurisdictions() as $jurisdiction) {
                $current = self::currentAssessment($component->id, $jurisdiction);
                if ($current === null || ! $current->isEffectivelyCleared($at)) {
                    $problems[] = "rights_not_cleared:{$component->component}:{$jurisdiction}";
                }
            }
        }

        return $problems;
    }

    public static function currentAssessment(int $componentId, string $jurisdiction): ?RightsAssessment
    {
        return RightsAssessment::query()
            ->where('component_id', $componentId)
            ->where('jurisdiction', $jurisdiction)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return list<string>
     */
    public static function requiredJurisdictions(): array
    {
        $list = array_values(array_unique((array) config('macfood.publication.required_jurisdictions', ['US', 'EU'])));
        foreach ($list as $j) {
            if (! in_array($j, RightsAssessment::JURISDICTIONS, true)) {
                throw new InvalidArgumentException("Unknown jurisdiction \"{$j}\" in macfood.publication.required_jurisdictions.");
            }
        }
        if ($list === []) {
            throw new InvalidArgumentException('macfood.publication.required_jurisdictions must not be empty.');
        }

        return $list;
    }

    /**
     * Restricts a query of recipes or archive recipes to the records evaluate()
     * would allow for this scope.
     */
    public static function applyVisibility(Builder $query, string $scope, ?CarbonInterface $at = null): Builder
    {
        self::assertScope($scope);
        $at ??= now();
        $model = $query->getModel();
        $type = Publishable::typeOf($model);
        $table = $model->getTable();
        $now = $at->format('Y-m-d H:i:s');

        // 0. The demo block, independent of every other condition.
        if ($model instanceof ArchiveRecipe) {
            DemoBlocklist::constrain($query, $table);
        }

        $query->where("{$table}.status", $model::STATUS_PUBLISHED)
            ->where("{$table}.integrity_status", 'ok')
            ->whereNotNull("{$table}.bibliographic_source_id");
        if ($model instanceof ArchiveRecipe) {
            $query->where("{$table}.needs_review", false)
                ->where("{$table}.content_policy", CatalogRecord::FULL_TEXT)
                ->whereNull("{$table}.exclusion_reason");
        }

        // 4. The newest permission row of the record is "granted" for this scope.
        $query->whereExists(function (QueryBuilder $q) use ($type, $table, $scope) {
            $q->selectRaw('1')->from('publication_permissions as pp')
                ->where('pp.publishable_type', $type)
                ->whereColumn('pp.publishable_id', "{$table}.id")
                ->where('pp.status', PublicationPermission::GRANTED)
                ->where('pp.scope_'.$scope, true)
                ->whereRaw('pp.id = (select max(pp2.id) from publication_permissions as pp2 where pp2.publishable_type = pp.publishable_type and pp2.publishable_id = pp.publishable_id)');
        });

        // 3. The source has a component profile, and every component it
        //    requires exists and is present (unknown type or a missing
        //    required component: refused).
        $byProfile = [];
        foreach (ComponentProfiles::assignments() as $slug => $profile) {
            $byProfile[$profile][] = $slug;
        }
        $query->whereExists(function (QueryBuilder $q) use ($table, $byProfile) {
            $q->selectRaw('1')->from('bibliographic_sources as bs')
                ->whereColumn('bs.id', "{$table}.bibliographic_source_id")
                ->where(function (QueryBuilder $any) use ($byProfile) {
                    if ($byProfile === []) {
                        $any->whereRaw('1 = 0');

                        return;
                    }
                    foreach ($byProfile as $profile => $slugs) {
                        $any->orWhere(function (QueryBuilder $p) use ($profile, $slugs) {
                            $p->whereIn('bs.slug', $slugs);
                            foreach (ComponentProfiles::components($profile) as $name) {
                                $p->whereExists(fn (QueryBuilder $e) => $e->selectRaw('1')->from('rights_components as rq')
                                    ->whereColumn('rq.source_id', 'bs.id')
                                    ->where('rq.component', $name)
                                    ->where('rq.present', true));
                            }
                        });
                    }
                });
        });

        // 3a. The source has at least one present rights component.
        $query->whereExists(function (QueryBuilder $q) use ($table) {
            $q->selectRaw('1')->from('rights_components as rc')
                ->whereColumn('rc.source_id', "{$table}.bibliographic_source_id")
                ->where('rc.present', true);
        });

        // 3b. No present component lacks a current, effective "cleared" decision
        //     in any required jurisdiction.
        $query->whereNotExists(function (QueryBuilder $q) use ($table, $now) {
            $q->selectRaw('1')->from('rights_components as rc')
                ->whereColumn('rc.source_id', "{$table}.bibliographic_source_id")
                ->where('rc.present', true)
                ->where(function (QueryBuilder $any) use ($now) {
                    foreach (self::requiredJurisdictions() as $jurisdiction) {
                        $any->orWhereNotExists(function (QueryBuilder $ok) use ($jurisdiction, $now) {
                            $ok->selectRaw('1')->from('rights_assessments as ra')
                                ->whereColumn('ra.component_id', 'rc.id')
                                ->where('ra.jurisdiction', $jurisdiction)
                                ->where('ra.status', RightsAssessment::CLEARED)
                                ->whereNull('ra.revoked_at')
                                ->where(fn (QueryBuilder $v) => $v->whereNull('ra.valid_from')->orWhere('ra.valid_from', '<=', $now))
                                ->where(fn (QueryBuilder $v) => $v->whereNull('ra.valid_until')->orWhere('ra.valid_until', '>', $now))
                                ->whereRaw('ra.id = (select max(ra2.id) from rights_assessments as ra2 where ra2.component_id = ra.component_id and ra2.jurisdiction = ra.jurisdiction)');
                        });
                    }
                });
        });

        return $query;
    }

    private static function assertScope(string $scope): void
    {
        if (! in_array($scope, PublicationPermission::SCOPES, true)) {
            throw new InvalidArgumentException("Unknown publication scope \"{$scope}\".");
        }
    }
}
