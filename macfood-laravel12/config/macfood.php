<?php

return [
    /*
     * Public contact e-mail shown on the Contact page (optional).
     */
    'contact_email' => env('MACFOOD_CONTACT_EMAIL'),

    /*
     * Google AdSense publisher id, e.g. "ca-pub-1234567890123456".
     * The AdSense script is only included when this is set.
     */
    'adsense_client' => env('ADSENSE_CLIENT'),

    /*
     * Recipes with status "draft" are never shown to visitors: no page, no
     * listing, no search result, no sitemap entry. All imported recipes are
     * drafts until their content rights are confirmed.
     */

    'per_page' => 24,

    /*
     * Display names for open-recipe-archive collections (historical recipes).
     */
    'archive_collections' => [
        'australian-table' => 'Colonial Australian',
        'indian-kitchen' => 'Anglo-Indian',
        'jewish-kitchen' => 'Jewish',
        'louisiana-creole' => 'Louisiana Creole',
        'ottoman-turkish' => 'Ottoman Turkish',
        'victorian-britain' => 'Victorian British',
        'ye-old-american' => 'Early American',
    ],

    /*
     * Cuisine (slug) that a historical collection belongs to, used by the
     * cuisine filter of the search. A collection without an entry here
     * (jewish-kitchen, indian-kitchen, louisiana-creole) has no cuisine and
     * is never matched by it. Only collections whose origin is confirmed
     * get an entry.
     */
    'archive_collection_cuisines' => [
        'australian-table' => 'australian',
        'ottoman-turkish' => 'turkish',
        'victorian-britain' => 'british',
        'ye-old-american' => 'united-states',
    ],
];
