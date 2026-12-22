<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ArchiveRecipe;
use App\Models\CatalogTheme;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Themed collections ("Christmas baking", "Soups of the North"…). A theme is
 * only a list of recipes: publishing a theme publishes no recipe. On the site a
 * theme appears only when it is published AND at least one of its recipes is
 * visible through the PublicationGate; its recipe list is gated the same way.
 */
class ThemeController extends Controller
{
    public function index(): View
    {
        return view('admin.themes.index', [
            'themes' => CatalogTheme::query()->withCount('recipes')->orderBy('position')->orderBy('title')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $theme = new CatalogTheme($data);
        $theme->status = CatalogTheme::STATUS_DRAFT;
        $theme->created_by = $request->user()->id;
        $theme->save();

        return redirect()->route('admin.themes.show', $theme->id)->with('status', 'Theme created as a draft.');
    }

    public function show(int $theme): View
    {
        $theme = CatalogTheme::query()->findOrFail($theme);

        return view('admin.themes.show', [
            'theme' => $theme,
            'items' => $theme->recipes()->select(['archive_recipes.id', 'archive_recipes.title', 'archive_recipes.status', 'archive_recipes.collection'])->get(),
            'visible' => $theme->visibleRecipes()->count(),
        ]);
    }

    public function update(Request $request, int $theme): RedirectResponse
    {
        $theme = CatalogTheme::query()->findOrFail($theme);
        $theme->fill($this->validated($request, $theme))->save();

        return back()->with('status', 'Theme saved.');
    }

    /** Add recipes by catalog ID (one per line, comma or space separated). */
    public function addRecipes(Request $request, int $theme): RedirectResponse
    {
        $theme = CatalogTheme::query()->findOrFail($theme);
        $request->validate(['ids' => ['required', 'string', 'max:20000']]);
        $ids = array_values(array_unique(array_map('intval', preg_split('/[\s,;]+/', $request->string('ids'), -1, PREG_SPLIT_NO_EMPTY))));
        $ids = array_values(array_filter($ids, fn (int $id) => $id > 0));
        abort_if(count($ids) > 2000, 422, 'At most 2,000 recipes at a time.');

        $found = ArchiveRecipe::query()->whereIn('id', $ids)->pluck('id')->all();
        $next = (int) DB::table('catalog_theme_items')->where('catalog_theme_id', $theme->id)->max('position');
        $attach = [];
        foreach ($found as $id) {
            $attach[$id] = ['position' => ++$next];
        }
        $theme->recipes()->syncWithoutDetaching($attach);
        $missing = count($ids) - count($found);

        return back()->with('status', count($found).' recipe(s) added.'.($missing ? " {$missing} ID(s) not found." : ''));
    }

    public function removeRecipe(int $theme, int $recipe): RedirectResponse
    {
        $theme = CatalogTheme::query()->findOrFail($theme);
        $theme->recipes()->detach($recipe);

        return back()->with('status', 'Recipe removed from the theme.');
    }

    /** Publish or unpublish the theme itself (never its recipes). */
    public function status(Request $request, int $theme): RedirectResponse
    {
        $theme = CatalogTheme::query()->findOrFail($theme);
        $request->validate(['status' => ['required', Rule::in([CatalogTheme::STATUS_DRAFT, CatalogTheme::STATUS_PUBLISHED])]]);
        $theme->status = $request->string('status')->toString();
        $theme->published_at = $theme->status === CatalogTheme::STATUS_PUBLISHED ? now() : null;
        $theme->save();

        return back()->with('status', $theme->isPublished()
            ? 'Theme published. It appears on the site only while at least one of its recipes is published.'
            : 'Theme returned to draft.');
    }

    public function destroy(int $theme): RedirectResponse
    {
        CatalogTheme::query()->findOrFail($theme)->delete();

        return redirect()->route('admin.themes.index')->with('status', 'Theme deleted. No recipe was changed.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?CatalogTheme $theme = null): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'slug' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('catalog_themes', 'slug')->ignore($theme?->id)],
            'summary' => ['nullable', 'string', 'max:300'],
            'intro' => ['nullable', 'string', 'max:5000'],
            'position' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]) + ['position' => 0];
    }
}
