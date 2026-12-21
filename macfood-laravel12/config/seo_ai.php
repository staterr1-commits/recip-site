<?php

/*
 * Stage E1 — local technical SEO auditor ($0 mode).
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
        'algorithm_version' => 'e1.1',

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
    ],
];
