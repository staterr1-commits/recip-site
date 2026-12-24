<?php

/*
 * Stage E1 — local technical SEO auditor ($0 mode). Stage E2.1 below.
 *
 * The auditor is off by default and runs only when a person starts it with
 * "php artisan seo:audit" while it is enabled. It never sends a request to
 * another host: pages, robots.txt and sitemaps are rendered inside this
 * application through the HTTP kernel. It never calls an AI service. It writes
 * only to the seo_audit_runs and seo_audit_issues tables.
 */
return [
    'audit' => [
        // Off unless SEO_AI_AUDIT_ENABLED=true (or this file) says otherwise.
        'enabled' => filter_var(env('SEO_AI_AUDIT_ENABLED', false), FILTER_VALIDATE_BOOL),

        // Version of the rules; stored with every run so results stay comparable.
        'algorithm_version' => 'e1.2',

        // Most pages rendered in one run. Pages beyond the limit are reported
        // as not_verified, never as passed.
        'max_pages' => 5000,

        // Records the gate refuses whose page is requested to confirm a 404.
        'hidden_probe_limit' => 50,

        // Individual issues stored per check code; the rest are counted in one
        // summary issue.
        'max_issues_per_code' => 200,

        // Length guidelines (characters) for the HTML title and meta description.
        'title_length' => ['min' => 10, 'max' => 65],
        'description_length' => ['min' => 50, 'max' => 160],

        // Internal links (e1.2): pages reached by following links from the
        // rendered pages (pagination, filters, anything not in the inventory)
        // are requested in-process up to this many; beyond it orphans and click
        // depth are reported as not_verified.
        'link_probe_limit' => 6000,
        // Click depth from the home page above which a page counts as deep.
        'deep_click_depth' => 4,
        // Visible words inside <main> below which an indexable recipe page is thin.
        'thin_words' => 150,
    ],

    /*
     * Stage E2.1 — SEO Intelligence Core ($0 mode). Off by default. It reads
     * completed runs of the E1 auditor, keeps evidence-based recommendations
     * for people to decide on, and writes only to seo_intel_runs,
     * seo_recommendations and seo_recommendation_events. No request leaves
     * the application, no AI service is called, no public content changes.
     */
    'intel' => [
        'enabled' => filter_var(env('SEO_AI_INTEL_ENABLED', false), FILTER_VALIDATE_BOOL),

        'algorithm_version' => 'e2.1',

        // E1 rule versions whose runs may be analysed. A fix is only verified
        // between two runs of the same version (same set of checks).
        'compatible_audit_versions' => ['e1.1', 'e1.2'],

        /*
         * Global E1 codes whose disappearance after DONE may count as a
         * verified fix. A code is listed only after reading its check: it must
         * be global and depend neither on the sample of pages nor on the
         * publication gate. Reviewed for e1.1 (RobotsSitemapCheck::robots and
         * SeoController::robots): robots.txt is requested first in every
         * completed run, independently of the gate. A code is confirmed only
         * when its subject is the robots.txt URL and none of the codes in
         * requires_absent (signs that the check stopped early) is present.
         *
         * Not listed on purpose: sitemap_* (the set of sitemap files depends
         * on the records the gate allows) and every page or record code.
         */
        'confirmable_global_codes' => [
            'robots_unavailable' => ['group' => 'robots_sitemap', 'subject_route' => 'robots', 'requires_absent' => []],
            'robots_blocks_site' => ['group' => 'robots_sitemap', 'subject_route' => 'robots', 'requires_absent' => ['robots_unavailable']],
            'robots_content_type' => ['group' => 'robots_sitemap', 'subject_route' => 'robots', 'requires_absent' => ['robots_unavailable']],
            'robots_sitemap_missing' => ['group' => 'robots_sitemap', 'subject_route' => 'robots', 'requires_absent' => ['robots_unavailable']],
            'robots_sitemap_not_local' => ['group' => 'robots_sitemap', 'subject_route' => 'robots', 'requires_absent' => ['robots_unavailable']],
        ],

        // Examples kept per NOT_VERIFIED reason in seo_intel_runs.not_verified.
        'max_examples' => 20,
    ],

    /*
    |----------------------------------------------------------------------
    | SEO Alt AI (ALT texts of images)
    |----------------------------------------------------------------------
    | provider: "none" (default) never describes anything. A real vision
    | provider needs the owner's decision (API key, cost) and is added as an
    | AltVisionProvider implementation. Proposals are never auto-approved.
    */
    'alt' => [
        'provider' => env('SEO_ALT_PROVIDER', 'none'),
        'min_words' => 3,
        'max_chars' => 125,
        'batch_limit' => 200,
    ],

    /*
     * Search performance (Google Search Console / Bing Webmaster exports,
     * imported with seo:search:import) and the opportunities built from it.
     */
    'search' => [
        // A query needs this many impressions in the period to be considered.
        'min_impressions' => 10,
        // A page needs this many impressions before a low CTR means anything.
        'low_ctr_min_impressions' => 50,
    ],
];
