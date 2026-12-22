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
    // A collection with no record the gate allows answers 404 (by design).
    { name: 'collection-hidden', path: '/historical-recipes/australian-table', status: 404 },
    { name: 'cuisines', path: '/cuisines' },
    { name: 'categories', path: '/categories' },
    { name: 'about', path: '/about' },
    { name: 'contact', path: '/contact' },
    { name: 'privacy', path: '/privacy-policy' },
    { name: 'not-found', path: '/no-such-page', status: 404 },
];
