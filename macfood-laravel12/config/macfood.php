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
     * Recipes with status "draft" are rendered but marked noindex and left
     * out of the sitemap, unless this is switched on. All imported legacy
     * recipes are drafts until their content rights are confirmed.
     */
    'index_drafts' => (bool) env('MACFOOD_INDEX_DRAFTS', false),

    'per_page' => 24,
];
