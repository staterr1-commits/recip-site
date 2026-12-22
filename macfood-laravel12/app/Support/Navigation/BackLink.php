<?php

namespace App\Support\Navigation;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * "Back to results" for recipe pages (GOV.UK / NHS back-link guidance: a
 * real link to the page the visitor came from, in the state they left it).
 *
 * Only a same-site listing page qualifies (search, browse, a cuisine, a
 * collection, a theme...), with its query string (filters, sort, page).
 * Anything else, including other sites, gives no back link: the
 * breadcrumb's parent remains the way up.
 */
class BackLink
{
    /** Listing routes a visitor can come back to, with the link text. */
    public const LISTINGS = [
        'search' => 'Back to search results',
        'archive-recipes.browse' => 'Back to results',
        'archive-recipes.cuisine' => 'Back to the cuisine',
        'archive-recipes.collection' => 'Back to the collection',
        'themes.show' => 'Back to the collection',
        'archive-recipes.index' => 'Back to collections',
        'categories.show' => 'Back to the category',
        'cuisines.show' => 'Back to the cuisine',
        'home' => 'Back to the home page',
    ];

    /**
     * @return array{0: string, 1: string}|null [label, url]
     */
    public static function fromReferrer(?Request $request = null): ?array
    {
        $request ??= request();
        $referrer = $request->headers->get('referer');
        if (! is_string($referrer) || strlen($referrer) > 2000) {
            return null;
        }
        $parts = parse_url($referrer);
        if (! is_array($parts) || ! isset($parts['host'], $parts['scheme'])) {
            return null;
        }
        $origin = strtolower($parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : ''));
        if ($origin !== strtolower($request->getSchemeAndHttpHost())) {
            return null;
        }

        try {
            $route = Route::getRoutes()->match(Request::create($referrer, 'GET'));
        } catch (\Throwable) {
            return null;
        }
        $label = self::LISTINGS[$route->getName()] ?? null;
        if ($label === null) {
            return null;
        }

        // Rebuilt from the parsed parts: no fragment, nothing but path and query.
        $url = $origin.($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');

        return $url === $request->fullUrl() ? null : [$label, $url];
    }
}
