<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ArchiveRecipe;
use App\Models\MediaAsset;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use App\Models\RecipeEdition;
use App\Models\SeoAltText;
use App\Support\Catalog\CatalogFilters;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(): View
    {
        return view('admin.dashboard', [
            'archiveTotal' => ArchiveRecipe::query()->count(),
            'legacyTotal' => Recipe::query()->count(),
            'publicArchive' => ArchiveRecipe::query()->visibleOnSite(PublicationPermission::SCOPE_WEB_PAGE)->count(),
            'publicLegacy' => Recipe::query()->visibleOnSite(PublicationPermission::SCOPE_WEB_PAGE)->count(),
            'byCulture' => CatalogFilters::facet('culture'),
            'byGroup' => CatalogFilters::facet('rights_group'),
            'byPolicy' => CatalogFilters::facet('content_policy'),
            'byExclusion' => CatalogFilters::facet('exclusion_reason'),
            'needsReview' => ArchiveRecipe::query()->where('needs_review', true)->count(),
            'duplicates' => ArchiveRecipe::query()->whereNotNull('duplicate_of_id')->count(),
            'editions' => RecipeEdition::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all(),
            'media' => MediaAsset::query()->selectRaw('permission_status, count(*) as n')->groupBy('permission_status')->pluck('n', 'permission_status')->all(),
            'alts' => SeoAltText::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all(),
        ]);
    }
}
