// Lighthouse CI: performance, accessibility, best-practice and SEO budgets for
// the key public pages. Runs against an already running instance; reports stay
// on this machine (filesystem target only, never a public upload).
// MF_BASE_URL  the instance to test (default http://127.0.0.1:8099)
// CHROME_PATH  optional path to an existing Chrome/Chromium
const base = process.env.MF_BASE_URL || 'http://127.0.0.1:8099';
const pages = ['/', '/search?q=bread', '/historical-recipes', '/historical-recipes/browse', '/historical-recipes/cuisines', '/cuisines', '/about'];

module.exports = {
    ci: {
        collect: {
            url: pages.map((p) => base + p),
            numberOfRuns: 1,
            settings: {
                // Throttled mobile emulation (Lighthouse default): the hardest case.
                chromeFlags: '--headless=new --no-sandbox',
                // Local HTTP instance: HTTPS and HTTP/2 are a production server matter.
                skipAudits: ['is-on-https', 'redirects-http', 'uses-http2'],
            },
        },
        assert: {
            assertMatrix: [
                {
                    // Every page: speed, accessibility, good practice, page weight.
                    matchingUrlPattern: '.*',
                    assertions: {
                        'categories:performance': ['error', { minScore: 0.9 }],
                        'categories:accessibility': ['error', { minScore: 1 }],
                        'categories:best-practices': ['error', { minScore: 0.95 }],
                        'largest-contentful-paint': ['error', { maxNumericValue: 2500 }],
                        'cumulative-layout-shift': ['error', { maxNumericValue: 0.1 }],
                        'total-blocking-time': ['error', { maxNumericValue: 200 }],
                        // Uncompressed (the local PHP server sends no gzip; about 12 kB gzipped).
                        'resource-summary:script:size': ['error', { maxNumericValue: 20000 }],
                        'resource-summary:stylesheet:size': ['error', { maxNumericValue: 65000 }],
                        // SEO checks that hold for every page, indexed or not.
                        'document-title': 'error',
                        'meta-description': 'error',
                        'http-status-code': 'error',
                        'link-text': 'error',
                        'crawlable-anchors': 'error',
                        'hreflang': 'error',
                        'canonical': 'error',
                    },
                },
                {
                    // Pages meant for search results must be crawlable. Search
                    // results, and listings while the catalogue is still empty,
                    // are noindex by design and are left out here.
                    matchingUrlPattern: '^https?://[^/]+/(cuisines|about)?$',
                    assertions: { 'categories:seo': ['error', { minScore: 1 }], 'is-crawlable': 'error' },
                },
            ],
        },
        upload: { target: 'filesystem', outputDir: './storage/lighthouse' },
    },
};
