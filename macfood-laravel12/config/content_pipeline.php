<?php

/*
 * Content pipeline (E8): from a rights-cleared archive record to a draft
 * edition that waits for a person. Off by default. It never publishes,
 * never grants a publication permission and never changes an original
 * record: its only outputs are rows in content_pipeline_runs/items, a draft
 * RecipeEdition and a preview HTML file under storage/app/content-pipeline.
 *
 * Paid services are used only when a key is configured AND the command is
 * started with --allow-paid. Without both, "mock" adapters run offline.
 */
return [
    'enabled' => filter_var(env('CONTENT_PIPELINE_ENABLED', false), FILTER_VALIDATE_BOOL),

    'algorithm_version' => 'e8.1',

    // Never run against these database names (the working database).
    'forbidden_databases' => ['macfood'],

    /*
     * Public wave (content:wave). Selects records only; publishing is a
     * person's decision (owner decision files + publication:apply-wave).
     * Quality grade B (score 70–84) is allowed since 2026-12-23 (owner).
     */
    // Short book names for title suffixes (content:title-suffixes); others
    // are shortened automatically (TitleSuffixer::shortTitle).
    'titles' => [
        'short_names' => [
            'An Easy and Economical Book of Jewish Cookery' => 'Jewish Cookery',
            'The Virginia Housewife; Or, Methodical Cook' => 'The Virginia Housewife',
            'The Book of Household Management' => 'Household Management',
        ],
    ],

    /*
     * Review sheet triage (content:review-sheet --triage): flags that mark a
     * format or metadata nuance, not a defect of the text. A record whose
     * every flag is in this list may be approved by the owner's rule
     * (2026-12-23); any other flag (incomplete, no_method, ocr_*, very_long,
     * short, unsafe_historic_practice, similar_review, markers) waits for a person.
     */
    /*
     * content:rewrite-folk: new neutral methods from free facts only (dish +
     * ingredients) for folk recipes and translations of unknown origin. A
     * method whose word 5-grams occur in the source text above
     * max_containment, or that shares a run of more than max_common_run
     * consecutive words with it, is refused.
     */
    'folk_rewrite' => [
        'max_containment' => 0.05,
        'max_common_run' => 7,
        'model' => ['model' => env('CONTENT_FOLK_REWRITE_MODEL', 'claude-opus-5-6'), 'effort' => 'low', 'max_tokens' => 1500],
    ],

    'review' => [
        'minor_flags' => ['r4_review', 'ingredients_from_prose', 'depends_on_other_recipe'],
    ],

    'wave' => [
        'min_quality_grade' => 'B',
        'rights_groups' => [1, 4],
    ],

    // Most records one run may take.
    'max_items' => 50000,

    /*
     * Stage 1: which archive records are suitable sources. Only rights group 1
     * (public domain in the US and the EU per the rights audit), full text,
     * reviewed, not excluded, not a duplicate, with ingredients and steps, and
     * without any edition yet (approved, draft or rejected).
     */
    'source' => [
        // 1: open-recipe-archive category A; 4: Project Gutenberg books whose
        // authors died by 1927 (imported by content:gutenberg-import).
        'rights_groups' => [1, 4],
        'min_ingredients' => 2,
        'min_steps' => 1,
        'max_chars' => 12000,
    ],

    /*
     * AI roles. "mock" runs offline and deterministically. "anthropic" calls
     * the Claude API through the official SDK (anthropic-ai/sdk) and needs
     * ANTHROPIC_API_KEY (or an `ant auth login` profile) and --allow-paid.
     */
    'provider' => env('CONTENT_PIPELINE_PROVIDER', 'mock'),
    'roles' => [
        // Rewrites the transcription for reading; must not add facts.
        'writer' => ['model' => env('CONTENT_PIPELINE_WRITER_MODEL', 'claude-opus-5-6'), 'effort' => 'medium', 'max_tokens' => 4000],
        // Independent second reading: lists claims the draft makes that the source does not.
        'reviewer' => ['model' => env('CONTENT_PIPELINE_REVIEWER_MODEL', 'claude-opus-5-6'), 'effort' => 'low', 'max_tokens' => 2000],
    ],

    // SERP data for the SEO stage: "none", "mock" (offline fixture) or "dataforseo".
    'serp' => [
        'provider' => env('CONTENT_PIPELINE_SERP', 'mock'),
        'dataforseo' => [
            'login' => env('DATAFORSEO_LOGIN'),
            'password' => env('DATAFORSEO_PASSWORD'),
            'location_code' => 2840, // United States
            'language_code' => 'en',
            'depth' => 10,
        ],
        // Our title is too close to a ranking page above this similarity.
        'max_title_similarity' => 0.85,
    ],

    'seo' => [
        'title_length' => ['min' => 10, 'max' => 65],
        'description_length' => ['min' => 50, 'max' => 160],
        // A draft whose ingredient set matches another record this much is a duplicate.
        'max_ingredient_similarity' => 0.9,
    ],

    /*
     * Prices for estimates only (USD per 1M tokens / per request). Claude:
     * Anthropic first-party list prices, cached 2026-12-10 in the claude-api
     * reference; Message Batches are 50% off every token. DataForSEO: per
     * SERP page, taken from OpenSEO's source (2026-12-21), not from
     * dataforseo.com. Re-check both before any paid run.
     */
    'prices' => [
        'claude-opus-5-6' => ['input' => 4.00, 'output' => 20.00, 'cache_read' => 0.20],
        'claude-sonnet-5-6' => ['input' => 2.00, 'output' => 10.00, 'cache_read' => 0.10],
        'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50, 'cache_read' => null],
        'batch_discount' => 0.5,
        'dataforseo_serp_standard' => 0.0006,
        'dataforseo_serp_live' => 0.002,
    ],

    /*
     * E8.2 content engine over the whole corpus. Sources are read only; the
     * Gutenberg candidates (R3/R4 parse of 52 frozen books) are read from the
     * files below and never imported into the catalogue (R6 needs its own
     * permission and decision D-1). A source whose file is missing is
     * reported as "unavailable", never skipped silently.
     */
    'engine' => [
        'algorithm_version' => 'e8.3',
        'gutenberg' => [
            'decisions' => env('CONTENT_GUTENBERG_DECISIONS'),   // r4/decisions.jsonl
            'manifest' => env('CONTENT_GUTENBERG_MANIFEST'),     // r1_frozen/MANIFEST.json
        ],
        // DEC-02 / DEC-17: the 196 demonstration records, as a registry label only.
        'demo_keys' => [
            'path' => env('CONTENT_DEMO_KEYS'),
            'sha256' => '5a930acf382044c338eea5f3d39f04c82d1237a1c6954599819cdcf24ab7b5b2', // history/INDEX.md
            'expected' => 196,
        ],
        // Near-duplicate detection (MinHash over word 3-grams of ingredients + steps).
        'near_duplicate' => ['hashes' => 64, 'bands' => 16, 'duplicate' => 0.9, 'variant' => 0.7],
        'batch_size' => 500,
        // Waves of the next content: clusters ranked by opportunity.
        'waves' => ['count' => 5, 'size' => 1000],
        // Demand data: "mock" (supply-based proxy, labelled MOCK) or "dataforseo" (paid, Labs keyword overview).
        'demand' => env('CONTENT_ENGINE_DEMAND', 'mock'),
        // Free interest signal (official MediaWiki API, no key): page views of the
        // matching English Wikipedia article. Not search volume; labelled so.
        'wikipedia' => ['days' => 60, 'timeout' => 20, 'pause_ms' => 1000, 'max_searches' => 100, 'user_agent' => env('SEO_HTTP_USER_AGENT', 'MacFoodSEO/1.0 (content planning)')],
        // Google Ads search volume (live), up to 1 000 keywords per call; price from
        // OpenSEO's source (shared/billing.ts, 2026-12-21), NOT VERIFIED on dataforseo.com.
        'dataforseo_search_volume' => ['usd_per_call' => 0.09, 'keywords_per_call' => 1000],
    ],
];
