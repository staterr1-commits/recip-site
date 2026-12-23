// Public pages every release must pass. Listing pages work with an empty
// catalogue too (the publication gate decides what is shown, never the tests).
export const PUBLIC_PAGES = [
    { name: 'home', path: '/' },
    { name: 'search', path: '/search?q=bread' },
    { name: 'search-empty', path: '/search' },
    { name: 'historical', path: '/historical-recipes' },
    { name: 'browse', path: '/historical-recipes/browse' },
    { name: 'atlas', path: '/historical-recipes/cuisines' },
    { name: 'atlas-cuisine', path: '/historical-recipes/cuisine/france' },
    // A collection with no record the gate allows answers 404 (by design):
    // the second queue (rights group 2) is not decided yet.
    { name: 'collection-hidden', path: '/historical-recipes/svenska-koket', status: 404 },
    // Published first queue (owner decision 2026-12-23, test database).
    { name: 'collection', path: '/historical-recipes/historic-cookbooks' },
    { name: 'recipe-gutenberg', path: '/historical-recipes/historic-cookbooks/cold-water-bread-ab10a243' },
    { name: 'recipe-archive-shared-title', path: '/historical-recipes/australian-table/a-fish-sauce-without-butter' },
    // A demonstration record (DEC-02) is never shown.
    { name: 'demo-record', path: '/historical-recipes/australian-table/a-la-mode-beef-2', status: 404 },
    { name: 'cuisines', path: '/cuisines' },
    { name: 'categories', path: '/categories' },
    { name: 'about', path: '/about' },
    { name: 'contact', path: '/contact' },
    { name: 'privacy', path: '/privacy-policy' },
    { name: 'not-found', path: '/no-such-page', status: 404 },
];
