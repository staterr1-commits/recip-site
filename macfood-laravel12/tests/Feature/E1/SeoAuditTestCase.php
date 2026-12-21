<?php

namespace Tests\Feature\E1;

use App\Models\ArchiveRecipe;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use App\Models\RecipeIngredient;
use App\Models\SeoAuditIssue;
use App\Models\SeoAuditRun;
use App\Seo\Audit\SeoAuditor;
use App\Support\Publication\PublicationGate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * Shared fixtures of the Stage E1 tests (local SEO auditor).
 */
abstract class SeoAuditTestCase extends TestCase
{
    use GrantsPublication;
    use MakesArchiveRecords;
    use ResetsDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('seo_ai.audit.enabled', true);
    }

    /**
     * A recipe; visible with the given scopes (all when null), or a draft.
     *
     * @param  list<string>|null  $scopes
     * @param  list<string>  $ingredients
     */
    protected function recipe(string $slug, bool $visible = true, ?array $scopes = null, ?string $instructions = null, array $ingredients = ['2 eggs', '1 cup flour']): Recipe
    {
        $recipe = Recipe::create([
            'title' => ucwords(str_replace('-', ' ', $slug)),
            'slug' => $slug,
            'instructions' => $instructions ?? "Mix the {$slug}.\nBake the {$slug} for twenty minutes.",
            'locale' => 'en',
        ]);
        foreach ($ingredients as $i => $line) {
            [$quantity, $name] = array_pad(explode(' ', $line, 2), 2, null);
            RecipeIngredient::create(['recipe_id' => $recipe->id, 'position' => $i + 1, 'raw' => $line, 'quantity' => $name === null ? null : $quantity, 'name' => $name ?? $quantity]);
        }
        if ($visible) {
            $this->setPublishedStatus(PublicationPermission::TYPE_RECIPE, $recipe->id);
            $this->grantPublication(PublicationPermission::TYPE_RECIPE, $recipe->id, $this->defaultSource(), $scopes);
        }

        return $recipe->fresh();
    }

    /**
     * @param  list<string>|null  $scopes
     */
    protected function archive(string $slug, bool $visible = true, ?array $scopes = null, array $overrides = []): int
    {
        $id = $this->insertArchive(array_merge(['source_slug' => $slug, 'record_sha256' => hash('sha256', $slug)], $overrides));
        if ($visible) {
            $this->grantPublication(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id, $this->defaultSource(), $scopes);
        }

        return $id;
    }

    protected function audit(array $options = []): SeoAuditRun
    {
        return app(SeoAuditor::class)->run($options);
    }

    /**
     * @return Collection<int, SeoAuditIssue>
     */
    protected function issues(SeoAuditRun $run, ?string $code = null): Collection
    {
        return $run->issues()->when($code, fn ($q) => $q->where('check_code', $code))->orderBy('id')->get();
    }

    /**
     * Every row of every table except the auditor's own, hashed per table.
     *
     * @return array<string, string>
     */
    protected function dataFingerprint(): array
    {
        $out = [];
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (str_starts_with($table, 'seo_')) {
                continue;
            }
            $rows = DB::table($table)->get()->map(fn ($row) => (array) $row)
                ->sortBy(fn (array $row) => json_encode($row))->values()->all();
            $out[$table] = count($rows).':'.hash('sha256', (string) json_encode($rows));
        }
        ksort($out);

        return $out;
    }

    /**
     * The gate's decision (PHP and SQL) for every record and scope.
     *
     * @return array<string, bool|string>
     */
    protected function gateFingerprint(): array
    {
        $gate = app(PublicationGate::class);
        $out = [];
        foreach (PublicationPermission::SCOPES as $scope) {
            foreach (Recipe::query()->orderBy('id')->get() as $r) {
                $out["recipe:{$r->id}:{$scope}"] = $gate->evaluate($r, $scope)->allowed;
            }
            foreach (ArchiveRecipe::query()->orderBy('id')->get() as $a) {
                $out["archive:{$a->id}:{$scope}"] = $gate->evaluate($a, $scope)->allowed;
            }
            $out["sql:recipe:{$scope}"] = Recipe::query()->visibleOnSite($scope)->orderBy('recipes.id')->pluck('recipes.id')->implode(',');
            $out["sql:archive:{$scope}"] = ArchiveRecipe::query()->visibleOnSite($scope)->orderBy('archive_recipes.id')->pluck('archive_recipes.id')->implode(',');
        }

        return $out;
    }
}
