<?php

/*
|--------------------------------------------------------------------------
| Full open-recipe-archive catalog (all 54,843 records, drafts only)
|--------------------------------------------------------------------------
|
| Everything in the archive is imported into archive_recipes as a draft so
| that the catalog, search and admin work on the whole corpus. Importing is
| not publishing: nothing here makes a record visible; only the publication
| gate (status, integrity, rights assessments, permission) can.
|
| "sources" is the rights grouping of the final rights report of 2026-12-12
| (docs/memory/history/root/open-recipe-archive-final-report.md, table
| "file -> group"). It is an audit classification, NOT a rights decision:
|   1 = English original, US and EU public domain on the archive data;
|   2 = translation / bilingual edition or EU status not established;
|   3 = do not use without permission (Wannée, 1910 edition not confirmed).
|
| Storage: the archive is published under the Unlicense, which allows
| copying. For group 3 the rights of the underlying book are in doubt, so
| only metadata is kept (no body, ingredients or directions).
|
*/

return [

    'source_repository' => 'AdamBouhmad/open-recipe-archive',
    'source_commit' => 'ae3bd2c009a8899dfe63b9166fa98ae3fa8041a8',
    'expected_sha256' => env('ARCHIVE_CATALOG_SHA256', 'b172129ea0a6ffbecee2b9a6ed51e65c42414232441eb5667e321f699ef58311'),
    'selection_version' => '2026-12-21-full-catalog',
    'editor_credit' => 'open-recipe-archive (Unlicense)',
    'expected_total' => 54843,

    // Rights groups whose full text is not stored.
    'metadata_only_groups' => [3],

    'rights_basis' => [
        1 => ['us' => 'NOT A DECISION: audit 2026-12-12 group 1 (US pre-1931 on archive data)', 'eu' => 'NOT A DECISION: audit 2026-12-12 group 1', 'layer' => 'English original; restructured by open-recipe-archive'],
        2 => ['us' => 'NOT A DECISION: audit 2026-12-12 group 2 (US pre-1931 on archive data)', 'eu' => 'NOT A DECISION: audit 2026-12-12 group 2 (EU status not established)', 'layer' => 'translation or bilingual edition; translator not stated (audit group 2)'],
        3 => ['us' => 'NOT A DECISION: audit 2026-12-12 group 3 (edition not confirmed)', 'eu' => 'NOT A DECISION: audit 2026-12-12 group 3', 'layer' => 'metadata only: full text not stored (rights group 3)'],
    ],

    // Collections of the archive (index/collections.json).
    'collections' => [
        'australian-table' => ['name' => 'The Australian Table', 'culture' => 'australia', 'records' => 1010],
        'canadian-kitchen' => ['name' => 'The Canadian Kitchen', 'culture' => 'canada', 'records' => 3201],
        'ceska-kuchyne' => ['name' => 'Česká Kuchyně', 'culture' => 'czechia', 'records' => 3076],
        'chinese-kitchen' => ['name' => 'The Chinese Kitchen', 'culture' => 'china', 'records' => 181],
        'cocina-argentina' => ['name' => 'La Cocina Argentina', 'culture' => 'argentina', 'records' => 251],
        'cocina-chilena' => ['name' => 'La Cocina Chilena', 'culture' => 'chile', 'records' => 689],
        'cocina-espanola' => ['name' => 'La Cocina Española', 'culture' => 'spain', 'records' => 928],
        'cocina-guatemalteca' => ['name' => 'La Cocina Guatemalteca', 'culture' => 'guatemala', 'records' => 1111],
        'cocina-mexicana' => ['name' => 'La Cocina Mexicana', 'culture' => 'mexico', 'records' => 6476],
        'cozinha-brasileira' => ['name' => 'A Cozinha Brasileira', 'culture' => 'brazil', 'records' => 1792],
        'cozinha-portuguesa' => ['name' => 'A Cozinha Portuguesa', 'culture' => 'portugal', 'records' => 1152],
        'cucina-italiana' => ['name' => 'La Cucina Italiana', 'culture' => 'italy', 'records' => 829],
        'cuisine-francaise' => ['name' => 'La Cuisine Française', 'culture' => 'france', 'records' => 1559],
        'danske-kokken' => ['name' => 'Det Danske Køkken', 'culture' => 'denmark', 'records' => 2613],
        'filipino-kitchen' => ['name' => 'The Filipino Kitchen', 'culture' => 'philippines', 'records' => 511],
        'german-kitchen' => ['name' => 'Die Deutsche Küche', 'culture' => 'germany', 'records' => 1134],
        'hollandse-keuken' => ['name' => 'De Hollandse Keuken', 'culture' => 'netherlands', 'records' => 1705],
        'indian-kitchen' => ['name' => 'The Indian Kitchen', 'culture' => 'india', 'records' => 1359],
        'japanese-kitchen' => ['name' => 'The Japanese Kitchen', 'culture' => 'japan', 'records' => 109],
        'jewish-kitchen' => ['name' => 'The Jewish Kitchen', 'culture' => 'jewish-diaspora', 'records' => 2382],
        'kuchnia-polska' => ['name' => 'Kuchnia Polska', 'culture' => 'poland', 'records' => 990],
        'louisiana-creole' => ['name' => 'Louisiana Creole Kitchen', 'culture' => 'us-louisiana', 'records' => 3258],
        'magyar-konyha' => ['name' => 'A Magyar Konyha', 'culture' => 'hungary', 'records' => 1240],
        'norske-kjokken' => ['name' => 'Det Norske Kjøkken', 'culture' => 'norway', 'records' => 322],
        'ottoman-turkish' => ['name' => 'The Ottoman Turkish Kitchen', 'culture' => 'turkey', 'records' => 442],
        'suomen-keittio' => ['name' => 'Suomen Keittiö', 'culture' => 'finland', 'records' => 2109],
        'svenska-koket' => ['name' => 'Svenska Köket', 'culture' => 'sweden', 'records' => 4304],
        'victorian-britain' => ['name' => 'The Victorian British Kitchen', 'culture' => 'united-kingdom', 'records' => 1382],
        'west-indies' => ['name' => 'The West Indies Kitchen', 'culture' => 'west-indies', 'records' => 51],
        'wiener-kueche' => ['name' => 'Die Wiener Küche', 'culture' => 'austria', 'records' => 3072],
        'ye-old-american' => ['name' => 'Ye Old American Recipe Book', 'culture' => 'american-historical', 'records' => 5605],
    ],

    // Source -> audit rights group ("<collection>|<source_title>").
    'sources' => [
        'australian-table|The Art of Living in Australia' => ['group' => 1, 'records' => 297],
        'australian-table|The English and Australian Cookery Book' => ['group' => 1, 'records' => 713],
        'canadian-kitchen|Canadian Farm Cook Book' => ['group' => 2, 'records' => 2055],
        'canadian-kitchen|The Canadian Family Cook Book' => ['group' => 2, 'records' => 1146],
        'ceska-kuchyne|Nová domácí kuchařka pro česko-americké hospodyně' => ['group' => 2, 'records' => 152],
        'ceska-kuchyne|Národní domácí kuchařka česko-americká' => ['group' => 2, 'records' => 1048],
        'ceska-kuchyne|Česká kuchařka' => ['group' => 2, 'records' => 1876],
        'chinese-kitchen|Chinese Cookery in the Home Kitchen' => ['group' => 2, 'records' => 36],
        'chinese-kitchen|The Chinese Cook Book' => ['group' => 2, 'records' => 145],
        'cocina-argentina|Cocina Ecléctica' => ['group' => 2, 'records' => 251],
        'cocina-chilena|Novísimo manual del cocinero práctico chileno' => ['group' => 2, 'records' => 689],
        'cocina-espanola|El Practicón: tratado completo de cocina' => ['group' => 2, 'records' => 926],
        'cocina-espanola|La mesa moderna' => ['group' => 2, 'records' => 2],
        'cocina-guatemalteca|Consejos prácticos sobre cocina, pastelería y repostería al estilo del país' => ['group' => 2, 'records' => 1111],
        'cocina-mexicana|Diccionario de cocina, ó El nuevo cocinero mexicano' => ['group' => 2, 'records' => 4347],
        'cocina-mexicana|La cocinera poblana' => ['group' => 2, 'records' => 2129],
        'cozinha-brasileira|Cozinheiro Nacional' => ['group' => 2, 'records' => 1792],
        'cozinha-portuguesa|Arte de cozinha' => ['group' => 2, 'records' => 363],
        'cozinha-portuguesa|Cozinheiro moderno, ou nova arte de cozinha' => ['group' => 2, 'records' => 789],
        'cucina-italiana|La scienza in cucina e l\'arte di mangiar bene' => ['group' => 2, 'records' => 829],
        'cuisine-francaise|La Cuisinière bourgeoise' => ['group' => 2, 'records' => 752],
        'cuisine-francaise|Le Cuisinier impérial' => ['group' => 2, 'records' => 807],
        'danske-kokken|Frøken Jensens kogebog' => ['group' => 2, 'records' => 1372],
        'danske-kokken|Illustreret kogebog for by og land' => ['group' => 2, 'records' => 614],
        'danske-kokken|Skandinavisk illustreret kogebog' => ['group' => 2, 'records' => 627],
        'filipino-kitchen|The Manila Cook Book' => ['group' => 2, 'records' => 511],
        'german-kitchen|Neuestes Süddeutsches Kochbuch' => ['group' => 2, 'records' => 885],
        'german-kitchen|Volks-Kochbuch' => ['group' => 2, 'records' => 249],
        'hollandse-keuken|Betje de goedkoope keukenmeid' => ['group' => 2, 'records' => 638],
        'hollandse-keuken|Kookboek van de Amsterdamse Huishoudschool' => ['group' => 3, 'records' => 1067],
        'indian-kitchen|Culinary Jottings for Madras' => ['group' => 1, 'records' => 501],
        'indian-kitchen|Indian Cookery and Confectionery' => ['group' => 2, 'records' => 447],
        'indian-kitchen|The Indian Cookery Book' => ['group' => 1, 'records' => 411],
        'japanese-kitchen|Chinese-Japanese Cook Book' => ['group' => 2, 'records' => 109],
        'jewish-kitchen|An Easy and Economical Book of Jewish Cookery' => ['group' => 1, 'records' => 481],
        'jewish-kitchen|The International Jewish Cook Book' => ['group' => 2, 'records' => 1492],
        'jewish-kitchen|The Jewish Manual' => ['group' => 1, 'records' => 409],
        'kuchnia-polska|Kuchnia polsko-amerykańska' => ['group' => 2, 'records' => 990],
        'louisiana-creole|La Cuisine Creole' => ['group' => 1, 'records' => 712],
        'louisiana-creole|The Creole Cookery Book' => ['group' => 2, 'records' => 847],
        'louisiana-creole|The Picayune\'s Creole Cook Book' => ['group' => 2, 'records' => 1699],
        'magyar-konyha|Képes budapesti szakácskönyv' => ['group' => 2, 'records' => 1240],
        'norske-kjokken|Skandinavisk-amerikansk kogebog' => ['group' => 2, 'records' => 322],
        'ottoman-turkish|A Turkish Cookery Book' => ['group' => 1, 'records' => 442],
        'suomen-keittio|Keittokirja = Cook Book' => ['group' => 2, 'records' => 1098],
        'suomen-keittio|Suomalais-amerikalainen keittokirja' => ['group' => 2, 'records' => 1011],
        'svenska-koket|Hemmets kokbok' => ['group' => 2, 'records' => 1486],
        'svenska-koket|Iduns kokbok' => ['group' => 2, 'records' => 2818],
        'victorian-britain|The Book of Household Management' => ['group' => 1, 'records' => 1382],
        'west-indies|The Nabob\'s Cookery Book' => ['group' => 2, 'records' => 51],
        'wiener-kueche|Allgemeines österreichisches oder neuestes Wiener Kochbuch' => ['group' => 2, 'records' => 850],
        'wiener-kueche|Neues Wiener Menu- und Kochbuch' => ['group' => 2, 'records' => 500],
        'wiener-kueche|Wiener Kochbuch' => ['group' => 2, 'records' => 1722],
        'ye-old-american|American Cookery' => ['group' => 1, 'records' => 122],
        'ye-old-american|Common Sense in the Household' => ['group' => 1, 'records' => 928],
        'ye-old-american|Miss Leslie\'s Complete Cookery' => ['group' => 1, 'records' => 835],
        'ye-old-american|The Boston Cooking-School Cook Book' => ['group' => 1, 'records' => 1776],
        'ye-old-american|The Virginia Housewife; Or, Methodical Cook' => ['group' => 1, 'records' => 445],
        'ye-old-american|The Whitehouse Cookbook' => ['group' => 1, 'records' => 1499],
    ],

    // Readable culture names for the "world cuisines" navigation.
    'cultures' => [
        'american-historical' => 'American',
        'argentina' => 'Argentine',
        'australia' => 'Australian',
        'austria' => 'Austrian',
        'brazil' => 'Brazilian',
        'canada' => 'Canadian',
        'chile' => 'Chilean',
        'china' => 'Chinese',
        'czechia' => 'Czech',
        'denmark' => 'Danish',
        'finland' => 'Finnish',
        'france' => 'French',
        'germany' => 'German',
        'guatemala' => 'Guatemalan',
        'hungary' => 'Hungarian',
        'india' => 'Indian',
        'italy' => 'Italian',
        'japan' => 'Japanese',
        'jewish-diaspora' => 'Jewish',
        'mexico' => 'Mexican',
        'netherlands' => 'Dutch',
        'norway' => 'Norwegian',
        'philippines' => 'Filipino',
        'poland' => 'Polish',
        'portugal' => 'Portuguese',
        'spain' => 'Spanish',
        'sweden' => 'Swedish',
        'turkey' => 'Turkish',
        'united-kingdom' => 'British',
        'us-louisiana' => 'Louisiana Creole',
        'west-indies' => 'West Indian',
    ],
    /*
     | Other culture codes in the data that mean the same cuisine as a code
     | above (the Gutenberg import uses plain names). Display and navigation
     | only: the records keep their code. Each alias has no page of its own;
     | its URL redirects to the cuisine it belongs to.
     */
    'culture_aliases' => [
        'american' => 'american-historical',
        'british' => 'united-kingdom',
        'italian' => 'italy',
    ],
    /*
     | Regions for the "Cuisines of the world" navigation (display grouping
     | only; not a property of the data).
     */
    'regions' => [
        'Europe — West' => ['united-kingdom', 'france', 'netherlands', 'germany', 'austria', 'italy', 'spain', 'portugal'],
        'Europe — North' => ['sweden', 'denmark', 'norway', 'finland'],
        'Europe — Centre & East' => ['czechia', 'hungary', 'poland', 'turkey', 'jewish-diaspora'],
        'Americas' => ['american-historical', 'us-louisiana', 'canada', 'mexico', 'guatemala', 'brazil', 'argentina', 'chile', 'west-indies'],
        'Asia & Pacific' => ['china', 'japan', 'india', 'philippines', 'australia'],
    ],
];
