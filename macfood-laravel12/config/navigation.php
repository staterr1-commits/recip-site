<?php

/*
 * One navigation for the whole public site: the header, the phone menu and
 * the footer are all built from these lists, so a section can never be
 * reachable in one place and missing in another.
 *
 * route:  the route name the link points to (fragment: optional #anchor)
 * active: route name patterns for which the link is the current section
 */
return [
    // Header and the top of the phone menu.
    'primary' => [
        ['label' => 'Recipes', 'route' => 'archive-recipes.browse', 'active' => ['archive-recipes.browse', 'archive-recipes.show']],
        ['label' => 'Cuisines', 'route' => 'archive-recipes.cuisines', 'active' => ['archive-recipes.cuisines', 'archive-recipes.cuisine']],
        ['label' => 'Collections', 'route' => 'archive-recipes.index', 'active' => ['archive-recipes.index', 'archive-recipes.collection', 'themes.*']],
        ['label' => 'About', 'route' => 'about', 'active' => ['about']],
    ],

    // Phone menu (below the main sections) and the footer "Explore" column.
    'explore' => [
        ['label' => 'Historical recipes', 'route' => 'archive-recipes.browse', 'active' => ['archive-recipes.browse']],
        ['label' => 'Cuisines of the world', 'route' => 'archive-recipes.cuisines', 'active' => ['archive-recipes.cuisines', 'archive-recipes.cuisine']],
        ['label' => 'Collections', 'route' => 'archive-recipes.index', 'active' => ['archive-recipes.index', 'archive-recipes.collection', 'themes.*']],
        ['label' => 'Modern recipes', 'route' => 'home', 'fragment' => 'modern-recipes', 'active' => ['recipes.show']],
        ['label' => 'Categories', 'route' => 'categories.index', 'active' => ['categories.*']],
        ['label' => 'Search', 'route' => 'search', 'active' => ['search']],
    ],

    // Phone menu (last group) and the footer "About & legal" column.
    'legal' => [
        ['label' => 'About', 'route' => 'about', 'active' => ['about']],
        ['label' => 'Contact', 'route' => 'contact', 'active' => ['contact']],
        ['label' => 'Privacy Policy', 'route' => 'privacy', 'active' => ['privacy']],
        ['label' => 'Terms of Use', 'route' => 'terms', 'active' => ['terms']],
    ],
];
