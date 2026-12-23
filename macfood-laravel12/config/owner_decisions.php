<?php

/*
 * Facts for the owner decision files (owner:decision-files). Each fact is a
 * statement of the rights audit of 13.12.2026 (VIAF, library catalogues),
 * shown to the owner for review. None of them is a decision.
 */
return [
    'profile_proposed' => 'archive_print_text_only',

    // Decisions a row may carry (empty = not decided, nothing applied).
    'decisions' => ['cleared', 'restricted', 'rejected'],

    // Open-recipe-archive category A: source_title => [author shown, life, death year].
    'archive_books' => [
        'The Art of Living in Australia' => ['Philip E. Muskett', '1857–1909', 1909],
        'The English and Australian Cookery Book' => ['Edward Abbott', '1801–1869', 1869],
        'Culinary Jottings for Madras' => ['A. R. Kenney-Herbert ("Wyvern")', '1840–1916', 1916],
        'The Indian Cookery Book' => ['anonymous', '—', null],
        'An Easy and Economical Book of Jewish Cookery' => ['Estella Atrutel', 'not found', null],
        'The Jewish Manual' => ['Judith Cohen Montefiore (attributed)', '†1862', 1862],
        'La Cuisine Creole' => ['Lafcadio Hearn', '1850–1904', 1904],
        'A Turkish Cookery Book' => ['Turabi Efendi', 'not found', null],
        'The Book of Household Management' => ['Isabella Beeton', '1836–1865', 1865],
        'American Cookery' => ['Amelia Simmons', 'active 1796', null],
        'Common Sense in the Household' => ['Marion Harland', '1830–1922', 1922],
        "Miss Leslie's Complete Cookery" => ['Eliza Leslie', '1787–1858', 1858],
        'The Boston Cooking-School Cook Book' => ['Fannie Merritt Farmer', '1857–1915', 1915],
        'The Virginia Housewife; Or, Methodical Cook' => ['Mary Randolph', '1762–1828', 1828],
        'The Whitehouse Cookbook' => ['F. L. Gillette (1828–1926); co-author Hugo Ziemann (death year not found)', '1828–1926', 1926],
    ],
];
