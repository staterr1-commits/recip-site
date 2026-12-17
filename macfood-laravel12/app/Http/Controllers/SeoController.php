<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Cuisine;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use Illuminate\Http\Response;

class SeoController extends Controller
{
    public function sitemap(): Response
    {
        $urls = collect([
            ['loc' => route('home'), 'priority' => '1.0'],
            ['loc' => route('categories.index'), 'priority' => '0.8'],
            ['loc' => route('cuisines.index'), 'priority' => '0.8'],
            ['loc' => route('about'), 'priority' => '0.3'],
            ['loc' => route('contact'), 'priority' => '0.3'],
            ['loc' => route('privacy'), 'priority' => '0.2'],
            ['loc' => route('terms'), 'priority' => '0.2'],
        ]);

        foreach (Category::orderBy('name')->get(['slug', 'updated_at']) as $category) {
            $urls->push(['loc' => route('categories.show', $category), 'lastmod' => $category->updated_at, 'priority' => '0.7']);
        }
        foreach (Cuisine::orderBy('name')->get(['slug', 'updated_at']) as $cuisine) {
            $urls->push(['loc' => route('cuisines.show', $cuisine), 'lastmod' => $cuisine->updated_at, 'priority' => '0.7']);
        }
        // Only recipes the publication gate allows in the sitemap; drafts and
        // anything without a granted permission and cleared rights are never listed.
        Recipe::query()->visibleOnSite(PublicationPermission::SCOPE_SITEMAP)->orderBy('id')->select(['id', 'slug', 'updated_at'])
            ->chunk(1000, function ($recipes) use ($urls) {
                foreach ($recipes as $recipe) {
                    $urls->push(['loc' => route('recipes.show', $recipe), 'lastmod' => $recipe->updated_at, 'priority' => '0.6']);
                }
            });

        return response()
            ->view('seo.sitemap', ['urls' => $urls], 200)
            ->header('Content-Type', 'application/xml; charset=UTF-8');
    }

    public function robots(): Response
    {
        $lines = [
            'User-agent: *',
            'Disallow: /search',
            'Disallow: /contact',
            '',
            'Sitemap: '.route('sitemap'),
        ];

        return response(implode("\n", $lines)."\n", 200)->header('Content-Type', 'text/plain; charset=UTF-8');
    }
}
