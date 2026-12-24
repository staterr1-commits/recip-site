<?php

return [
    /*
     * Public contact e-mail shown on the Contact page (optional).
     */
    'contact_email' => env('MACFOOD_CONTACT_EMAIL'),

    /*
     * Where contact-form messages are sent (owner's mailbox). Empty: messages
     * are only stored and shown in the admin area (Messages).
     */
    'contact_notify_to' => env('MACFOOD_CONTACT_NOTIFY_TO', env('MACFOOD_CONTACT_EMAIL')),

    /*
     * Search engines may index the site only when this is true. Fail-safe:
     * the default is false (staging, tests of a release), and then every page
     * answers "noindex, nofollow" (meta and X-Robots-Tag) and robots.txt
     * disallows everything. Turning it on is a separate owner decision.
     */
    'indexable' => (bool) env('SITE_INDEXABLE', false),

    /*
     * Requests per minute and IP for the database-heavy public pages. A person
     * never comes close; a script that walks every filter combination does.
     */
    'rate_limits' => [
        'search' => (int) env('MACFOOD_RATE_SEARCH', 60),
        'listing' => (int) env('MACFOOD_RATE_LISTING', 120),
    ],

    /*
     * Extra host names the application answers to besides the host of
     * APP_URL (comma separated, e.g. "www.example.org"). Every other Host
     * header is refused, so canonical, sitemap and links always name the
     * real domain.
     */
    'trusted_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_HOSTS', ''))))),

    /*
     * Google AdSense publisher id, e.g. "ca-pub-1234567890123456".
     * The AdSense script is only included when this is set AND adsense_allowed
     * is true. adsense_allowed is deliberately not read from the environment:
     * enabling ads (and the matching Content-Security-Policy sources) needs a
     * separate decision of the owner and a change to this file.
     */
    'adsense_client' => env('ADSENSE_CLIENT'),

    'adsense_allowed' => false,

    /*
     * Messages sent with the contact form are deleted automatically this many
     * days after they were received (model:prune, scheduled daily).
     */
    'contact_retention_days' => 90,

    /*
     * Largest number of URLs in one sitemap file. The sitemap protocol allows
     * 50,000; smaller files are cheaper to build per request.
     */
    'sitemap_urls_per_file' => 10000,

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

    /*
     * Stage 2 — publication gate. A recipe is shown only when, for every
     * jurisdiction listed here, each present rights component of its source
     * has a current "cleared" decision made by a person. Nothing is ever
     * derived from dates. GLOBAL is not a shortcut: it counts only if listed.
     */
    'publication' => [
        'required_jurisdictions' => ['US', 'EU'],

        /*
         * Required rights components per type of source (F1). Every component
         * listed must exist for the source as a present rights component with
         * a current "cleared" decision in every required jurisdiction; one
         * that is missing or marked not present blocks publication.
         *
         *  - archive_print_original:    historical printed book in its original language
         *                               (scan/transcription + open-recipe-archive layer);
         *  - archive_print_translation: the same, when the book is a translation or adaptation;
         *  - legacy_themealdb:          recipes imported into the legacy MacFood
         *                               database from TheMealDB (text, images, data).
         */
        'component_profiles' => [
            'archive_print_original' => [
                'original_text', 'editorial_additions', 'notes', 'illustrations', 'digital_edition', 'metadata',
            ],
            'archive_print_translation' => [
                'original_text', 'translation', 'editorial_additions', 'notes', 'illustrations', 'digital_edition', 'metadata',
            ],
            /*
             * archive_print_text_only: a printed book of which MacFood shows
             * the text only (original wording + the open-recipe-archive
             * restructuring), never scans or illustrations (E3, risk R-8).
             * Defined, not assigned: a source gets it only by a person's
             * decision in source_profiles below.
             */
            'archive_print_text_only' => [
                'original_text', 'editorial_additions', 'digital_edition', 'metadata',
            ],
            'legacy_themealdb' => [
                'original_text', 'editorial_additions', 'illustrations', 'digital_edition', 'metadata',
            ],
        ],

        /*
         * Profile of each source, by bibliographic_sources.slug. A source not
         * listed here has an unknown type and can never be published (F2).
         * Assigning a profile is a person's decision about the source; archive
         * books are deliberately not listed until that decision is made.
         */
        'source_profiles' => [
            'themealdb-via-legacy-macfood' => 'legacy_themealdb',
        ],

        /*
         * Permanent block of the demonstration records (DEC-02, O-6; design:
         * Stage 3 Rev4, 8.5). The list is a file whose SHA-256 is pinned here.
         * Fail-closed: while the file is missing, unreadable, malformed, has
         * another number of entries or another SHA-256 — or while no SHA-256
         * is pinned — EVERY archive record is refused by the publication gate
         * ("demo_blocklist_unavailable"), in PHP and in SQL.
         *
         * The owner approved the list on 2026-12-23 (owner:apply-decisions
         * wrote the file and pinned its hash here). Nothing in the environment
         * can change this; a changed list needs a new owner decision.
         */
        'demo_blocklist' => [
            'path' => database_path('data/publication_blocklist.json'),
            'sha256' => '630d603e2224f26f9b5d65e7b72e1aad06339644f919c6413b9c8130d4c3cfad',
            'expected_entries' => 196,
        ],
    ],
];
