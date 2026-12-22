<?php

namespace App\Http\Controllers;

use App\Support\Search\SearchSuggestions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * JSON suggestions for the search boxes (progressive enhancement: every
 * search form also works as a plain GET form without JavaScript).
 */
class SearchSuggestController extends Controller
{
    public function __invoke(Request $request, SearchSuggestions $suggestions): JsonResponse
    {
        $q = $request->query('q');

        return response()->json(['items' => $suggestions->for(is_string($q) ? $q : null)])
            ->header('X-Robots-Tag', 'noindex')
            ->header('Cache-Control', 'private, max-age=60');
    }
}
