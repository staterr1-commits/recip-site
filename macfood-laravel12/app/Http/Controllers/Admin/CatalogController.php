<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ArchiveRecipe;
use App\Models\PublicationPermission;
use App\Models\RecipeEdition;
use App\Support\Catalog\ArchiveClaims;
use App\Support\Catalog\CatalogFilters;
use App\Support\Publication\PublicationGate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Internal catalog of all historical records (drafts included). Nothing
 * here publishes: publication stays with the gate and its commands.
 */
class CatalogController extends Controller
{
    public function index(Request $request): View
    {
        $filters = CatalogFilters::fromRequest($request, admin: true);
        $recipes = $filters->apply(ArchiveRecipe::query()->select([
            'id', 'collection', 'culture', 'source_slug', 'title', 'title_original', ...ArchiveClaims::LIST_COLUMNS,
            'rights_group', 'content_policy', 'exclusion_reason', 'needs_review', 'status', 'duplicate_of_id',
        ]))->paginate(50)->withQueryString();

        return view('admin.catalog.index', [
            'recipes' => $recipes,
            'filters' => $filters,
            'cultures' => CatalogFilters::facet('culture'),
            'collections' => CatalogFilters::facet('collection'),
            'sources' => CatalogFilters::facet(ArchiveClaims::TITLE_COLUMN),
        ]);
    }

    public function show(ArchiveRecipe $recipe, PublicationGate $gate): View
    {
        $recipe->load(['editions', 'mediaAttachments.asset', 'duplicateOf', 'batch']);

        return view('admin.catalog.show', [
            'recipe' => $recipe,
            'gate' => collect(PublicationPermission::SCOPES)->mapWithKeys(fn ($s) => [$s => $gate->evaluate($recipe, $s)]),
            'twins' => ArchiveRecipe::query()->where('duplicate_of_id', $recipe->id)->get(['id', 'collection', 'title']),
            'related' => ArchiveRecipe::query()->where(ArchiveClaims::TITLE_COLUMN, ArchiveClaims::for($recipe)->book)->where('collection', $recipe->collection)
                ->where('id', '<>', $recipe->id)->orderBy('title')->limit(12)->get(['id', 'title']),
        ]);
    }

    public function storeEdition(Request $request, ArchiveRecipe $recipe): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'ingredients' => ['required', 'string', 'max:20000'],
            'directions' => ['required', 'string', 'max:50000'],
            'editor_notes' => ['nullable', 'string', 'max:5000'],
        ]);
        $lines = fn (string $text) => array_values(array_filter(array_map('trim', preg_split('/\R/u', $text)), fn ($l) => $l !== ''));

        try {
            $edition = RecipeEdition::createFor($recipe, [
                'title' => $data['title'],
                'ingredients' => $lines($data['ingredients']),
                'directions' => $lines($data['directions']),
                'editor_notes' => $data['editor_notes'] ?? null,
            ], $request->user()->id);
        } catch (\DomainException $e) {
            return back()->withErrors(['edition' => $e->getMessage()]);
        }

        return redirect()->route('admin.catalog.show', $recipe)->with('status', "Edition v{$edition->version} saved as a draft. The original is unchanged.");
    }

    public function decideEdition(Request $request, RecipeEdition $edition): RedirectResponse
    {
        $decision = $request->validate(['decision' => ['required', 'in:approved,rejected']])['decision'];
        abort_unless($edition->status === RecipeEdition::STATUS_DRAFT, 409, 'Only a draft edition can be decided.');
        $edition->update([
            'status' => $decision,
            'approved_by' => $decision === RecipeEdition::STATUS_APPROVED ? $request->user()->id : null,
            'approved_at' => $decision === RecipeEdition::STATUS_APPROVED ? now() : null,
        ]);

        return redirect()->route('admin.catalog.show', $edition->archive_recipe_id)
            ->with('status', "Edition v{$edition->version} {$decision}. Nothing was published.");
    }

    public function preview(ArchiveRecipe $recipe): View
    {
        // The public recipe template, for the owner only (noindex, no-store via
        // EnsureAdmin). Nothing is published: the gate is not consulted or changed.
        return view('archive.show', [
            'recipe' => $recipe->load(['editions', 'bibliographicSource']),
            'related' => collect(),
            'preview' => true,
            'textless' => $recipe->isMetadataOnly(),
        ]);
    }
}
