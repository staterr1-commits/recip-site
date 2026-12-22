<?php

namespace App\Content\Analysis;

/**
 * Rule-based topic classification (no AI): category, main ingredient and
 * technique from keywords in the title first and the text second, in
 * English and the main languages of the archive. Each result names the
 * keyword it matched, so it can be checked; "other" when nothing matched.
 */
final class TopicClassifier
{
    public const VERSION = 'topics-4';

    /** Staples that are in most doughs and batters: a main ingredient only when the title names them. */
    private const STAPLES = ['egg', 'flour_dough'];

    /** Order matters for titles: the first category whose keyword the title contains wins. */
    private const CATEGORIES = [
        'preserves' => ['jam', 'jelly', 'marmalade', 'preserve', 'pickle', 'pickled', 'chutney', 'ketchup', 'catsup', 'relish', 'conserve', 'mermelada', 'confiture', 'marmelade', 'sylt', 'hillo', 'zavařen', 'encurtid', 'compota', 'kompot'],
        'sauce' => ['sauce', 'gravy', 'dressing', 'mayonnaise', 'salsa', 'mole', 'molho', 'soße', 'sauce', 'sås', 'kastike', 'omáčk', 'mártás', 'sos'],
        'soup' => ['soup', 'broth', 'chowder', 'bisque', 'consommé', 'consomme', 'potage', 'sopa', 'caldo', 'suppe', 'soppa', 'keitto', 'polévk', 'leves', 'zupa', 'minestra', 'zuppa', 'soupe', 'gumbo', 'pozole'],
        'salad' => ['salad', 'slaw', 'ensalada', 'salada', 'salat', 'sallad', 'salaatti', 'salát', 'saláta', 'sałat', 'insalata', 'salade'],
        'beverage' => ['wine', 'punch', 'cordial', 'lemonade', 'coffee', 'cocoa', 'beer', 'liqueur', 'shrub', 'syrup', 'drink', 'bebida', 'licor', 'refresco', 'atole', 'saft', 'mehu', 'bowle', 'likör'],
        'fish_seafood' => ['fish', 'salmon', 'cod', 'herring', 'oyster', 'oysters', 'lobster', 'crab', 'shrimp', 'prawn', 'clam', 'clams', 'mackerel', 'trout', 'eel', 'sole', 'haddock', 'halibut', 'turtle', 'pescado', 'bacalao', 'peixe', 'bacalhau', 'fisch', 'fisk', 'kala', 'ryb', 'hal', 'ryba', 'pesce', 'poisson', 'sild', 'sill', 'camarón', 'camarão', 'mariscos'],
        'poultry' => ['chicken', 'fowl', 'turkey', 'duck', 'goose', 'pigeon', 'squab', 'pollo', 'gallina', 'frango', 'galinha', 'huhn', 'hähnchen', 'kyckling', 'kana', 'kuře', 'csirke', 'kurczak', 'poulet', 'pato', 'pavo', 'ente', 'gans', 'kachn'],
        'meat' => ['beef', 'veal', 'mutton', 'lamb', 'pork', 'ham', 'bacon', 'sausage', 'steak', 'cutlet', 'chops', 'tongue', 'kidney', 'liver', 'venison', 'rabbit', 'hare', 'meat', 'carne', 'cerdo', 'puerco', 'ternera', 'cordero', 'porco', 'fleisch', 'rind', 'schwein', 'kalb', 'kött', 'liha', 'maso', 'hús', 'mięso', 'manzo', 'viande', 'boeuf', 'kød', 'gulyás', 'guláš', 'chorizo', 'chuleta', 'schnitzel', 'frikadell'],
        'cake_dessert' => ['cake', 'pudding', 'pie', 'tart', 'cookie', 'cookies', 'jumble', 'gingerbread', 'custard', 'sherbet', 'blanc-mange', 'blancmange', 'trifle', 'meringue', 'candy', 'fudge', 'taffy', 'doughnut', 'souffle', 'soufflé', 'torta', 'pastel', 'bolo', 'kuchen', 'torte', 'kaka', 'tårta', 'kakku', 'piirakka', 'koláč', 'dort', 'buchty', 'torta', 'sütemény', 'ciasto', 'dolce', 'gâteau', 'gateau', 'flan', 'dulce', 'doce', 'postre', 'kage', 'strudel', 'strudl', 'knedlík', 'buñuelo', 'galleta', 'biscoito', 'pudim', 'mazamorra', 'kringle', 'ice cream', 'ice-cream', 'whipped cream', 'cream pie'],
        'bread' => ['bread', 'loaf', 'bun', 'buns', 'biscuit', 'muffin', 'scone', 'rusk', 'pão', 'brot', 'bröd', 'leipä', 'chléb', 'kenyér', 'chleb', 'pain', 'tortilla', 'brød', 'rohlík', 'brioche', 'waffle', 'pancake', 'fritter', 'crumpet'],
        'egg_dish' => ['omelet', 'omelette', 'eggs', 'egg', 'tortilla de', 'huevos', 'ovos', 'eier', 'ägg', 'muna', 'vejce', 'tojás', 'jajka', 'uova', 'oeufs', 'æg'],
        'vegetable' => ['potato', 'potatoes', 'cabbage', 'carrot', 'beans', 'peas', 'tomato', 'tomatoes', 'onion', 'onions', 'spinach', 'turnip', 'beet', 'celery', 'asparagus', 'mushroom', 'mushrooms', 'corn', 'squash', 'pumpkin', 'cauliflower', 'eggplant', 'cucumber', 'lettuce', 'vegetable', 'papas', 'patatas', 'frijoles', 'batata', 'feijão', 'kartoffel', 'kohl', 'potatis', 'peruna', 'brambor', 'krumpli', 'ziemniak', 'verdura', 'légume', 'kartofler', 'chiles', 'chile', 'elote', 'nopal', 'calabaza'],
        'grain_pasta' => ['rice', 'macaroni', 'noodle', 'noodles', 'spaghetti', 'pasta', 'porridge', 'gruel', 'oatmeal', 'polenta', 'dumpling', 'dumplings', 'arroz', 'fideos', 'tamal', 'tamales', 'reis', 'nudeln', 'gryn', 'puuro', 'rýže', 'rizs', 'ryż', 'risotto', 'riz', 'grød', 'kasha', 'pierogi', 'gnocchi'],
    ];

    private const INGREDIENTS = [
        'beef' => ['beef', 'res', 'rind', 'boeuf', 'manzo', 'oksekød', 'nötkött'], 'pork' => ['pork', 'ham', 'bacon', 'cerdo', 'puerco', 'porco', 'schwein', 'fläsk', 'vepř', 'sertés', 'wieprz', 'flæsk'],
        'veal' => ['veal', 'ternera', 'kalb', 'kalv', 'telec', 'borjú'], 'lamb_mutton' => ['lamb', 'mutton', 'cordero', 'carnero', 'lamm', 'jehně', 'bárány'],
        'chicken' => ['chicken', 'fowl', 'pollo', 'gallina', 'frango', 'galinha', 'huhn', 'kyckling', 'kana', 'kuře', 'csirke', 'kurczak', 'poulet', 'kylling'],
        'fish' => ['fish', 'salmon', 'cod', 'herring', 'mackerel', 'trout', 'pescado', 'bacalao', 'peixe', 'fisch', 'fisk', 'kala', 'ryb', 'sild', 'sill'],
        'shellfish' => ['oyster', 'lobster', 'crab', 'shrimp', 'prawn', 'clam', 'camarón', 'camarão', 'ostra'],
        'egg' => ['egg', 'eggs', 'huevo', 'huevos', 'ovo', 'ovos', 'ei', 'eier', 'ägg', 'muna', 'vejce', 'tojás', 'jaj', 'uova', 'æg'],
        'potato' => ['potato', 'potatoes', 'papa', 'papas', 'patata', 'batata', 'kartoffel', 'potatis', 'peruna', 'brambor', 'krumpli', 'ziemniak', 'kartofler'],
        'apple' => ['apple', 'apples', 'manzana', 'maçã', 'apfel', 'äpple', 'omena', 'jablk', 'alma', 'jabłk', 'æble'],
        'chocolate' => ['chocolate', 'cocoa', 'schokolade', 'choklad', 'suklaa', 'čokolád', 'csokolád', 'czekolad', 'cioccolat'],
        'corn' => ['corn', 'maize', 'maíz', 'elote', 'milho', 'mais', 'masa'], 'rice' => ['rice', 'arroz', 'reis', 'ris', 'riisi', 'rýže', 'rizs', 'ryż', 'riso', 'riz'],
        'beans' => ['beans', 'frijoles', 'feijão', 'bohnen', 'bönor', 'papu', 'fazol', 'bab', 'fasol', 'lentils'],
        'cabbage' => ['cabbage', 'col', 'repollo', 'couve', 'kohl', 'kraut', 'kål', 'kaali', 'zelí', 'káposzta', 'kapust'],
        'tomato' => ['tomato', 'tomatoes', 'tomate', 'jitomate', 'tomat', 'rajč', 'paradicsom', 'pomidor', 'pomodor'],
        'chile' => ['chile', 'chiles', 'chili', 'pepper', 'pimiento', 'ají', 'paprika'],
        'cheese' => ['cheese', 'queso', 'queijo', 'käse', 'ost', 'juusto', 'sýr', 'sajt', 'ser', 'formaggio', 'fromage'],
        'lemon_orange' => ['lemon', 'orange', 'limón', 'naranja', 'limão', 'laranja', 'zitrone', 'orange', 'citron', 'sitruuna', 'citrón', 'citrom', 'cytryn'],
        'berries' => ['strawberry', 'raspberry', 'currant', 'currants', 'gooseberry', 'cranberry', 'blueberry', 'cherry', 'cherries', 'fresa', 'morango', 'erdbeer', 'jordgubb', 'mansikka', 'jahod', 'eper', 'truskawk', 'kirsch', 'körsbär', 'kirsikka'],
        'flour_dough' => ['flour', 'harina', 'farinha', 'mehl', 'mjöl', 'jauho', 'mouk', 'liszt', 'mąk', 'farina', 'farine', 'mel'],
    ];

    private const TECHNIQUES = [
        'baked' => ['bake', 'baked', 'oven', 'horno', 'forno', 'backen', 'ofen', 'ugn', 'uuni', 'trouba', 'sütő', 'piekarnik', 'four'],
        'fried' => ['fry', 'fried', 'frying', 'freír', 'frito', 'fritar', 'braten', 'stek', 'paista', 'smaž', 'süt', 'smaż', 'friggere', 'frire'],
        'boiled' => ['boil', 'boiled', 'hervir', 'cocer', 'ferver', 'kochen', 'koka', 'keittä', 'vař', 'főz', 'gotow', 'bollire', 'bouillir'],
        'stewed' => ['stew', 'stewed', 'simmer', 'braise', 'guisar', 'guisado', 'estofado', 'ensopado', 'schmoren', 'dünsten', 'dus', 'haudu', 'dus', 'pörkölt'],
        'roasted' => ['roast', 'roasted', 'asar', 'asado', 'assar', 'rösten', 'stek', 'pečen', 'rotir'],
        'raw_cold' => ['salad', 'chill', 'cold', 'freeze', 'frozen', 'enfriar', 'frío', 'gelar', 'kalt', 'kall', 'kylmä'],
        'preserved' => ['bottle', 'jar', 'jars', 'seal', 'pickle', 'brine', 'frascos', 'conservar', 'einkochen', 'einmachen', 'sylta', 'säilö'],
    ];

    public function classify(string $title, array $ingredients, array $steps): array
    {
        $t = ' '.$this->norm($title).' ';
        // Crumbs and toast used as a coating do not make a dish bread.
        $coat = fn (string $x) => preg_replace('/\b(bread[\s-]?crumbs?|cracker crumbs|pan rallado|semmelbr\p{L}*|toast(ed)? bread|slices? of toast)\b/u', ' ', $x);
        $ing = ' '.$coat($this->norm(implode(' ', $ingredients))).' ';
        $body = ' '.$coat($this->norm(implode(' ', $steps))).' ';

        // Title first: the keyword nearest the end wins (the head noun of
        // "Coffee Cake", of "Rabbit in Escabeche" and of an English
        // translation in brackets); otherwise the category the text
        // mentions most often.
        [$category, $catWhy] = $this->last(self::CATEGORIES, $t) ?? $this->mostFrequent(self::CATEGORIES, $ing.$body, 2) ?? ['other', null];
        [$main, $mainWhy] = $this->first(self::INGREDIENTS, [$t])
            ?? $this->mostFrequent(array_diff_key(self::INGREDIENTS, array_flip(self::STAPLES)), $ing)
            ?? ['other', null];
        [$technique, $techWhy] = $this->mostFrequent(self::TECHNIQUES, $t.$body) ?? ['unspecified', null];

        return [
            'version' => self::VERSION,
            'category' => $category, 'main_ingredient' => $main, 'technique' => $technique,
            'evidence' => array_filter(['category' => $catWhy, 'main_ingredient' => $mainWhy, 'technique' => $techWhy]),
            'method' => 'keyword rules (no AI)',
        ];
    }

    public static function clusterKey(array $c): string
    {
        return $c['category'].'/'.$c['main_ingredient'];
    }

    private function norm(string $s): string
    {
        return preg_replace('/[^\p{L}\p{N}\- ]+/u', ' ', mb_strtolower($s));
    }

    private function last(array $map, string $text): ?array
    {
        $best = null;
        $pos = -1;
        foreach ($map as $key => $words) {
            foreach ($words as $w) {
                if (preg_match_all($this->pattern($w), $text, $m, PREG_OFFSET_CAPTURE)) {
                    $at = end($m[0])[1];
                    if ($at > $pos) {
                        [$best, $pos] = [[$key, 'title:'.trim($w)], $at];
                    }
                }
            }
        }

        return $best;
    }

    private function first(array $map, array $texts, bool $weak = false): ?array
    {
        foreach ($map as $key => $words) {
            foreach ($words as $w) {
                foreach ($texts as $text) {
                    if ($this->has($text, $w)) {
                        return [$key, ($weak ? 'text:' : 'title:').trim($w)];
                    }
                }
            }
        }

        return null;
    }

    /** The key with most keyword hits, when it has at least $min. */
    private function mostFrequent(array $map, string $text, int $min = 1): ?array
    {
        $best = null;
        $bestN = 0;
        foreach ($map as $key => $words) {
            $n = 0;
            $hit = null;
            foreach ($words as $w) {
                $c = $this->count($text, $w);
                if ($c > 0) {
                    $n += $c;
                    $hit ??= $w;
                }
            }
            if ($n > $bestN) {
                [$best, $bestN] = [[$key, 'text:'.trim($hit).'×'.$n], $n];
            }
        }

        return $bestN >= $min ? $best : null;
    }

    private function has(string $text, string $w): bool
    {
        return $this->count($text, $w, 1) > 0;
    }

    private function count(string $text, string $w, int $max = 0): int
    {
        return (int) preg_match_all($this->pattern($w), $text);
    }

    /** Whole word (plural allowed) for short keywords; prefix match for stems of 5+ letters. */
    private function pattern(string $w): string
    {
        $w = trim($w);

        return mb_strlen($w) >= 5 ? '/(?<![\p{L}])'.preg_quote($w, '/').'/u' : '/(?<![\p{L}])'.preg_quote($w, '/').'(?:e?s)?(?![\p{L}])/u';
    }
}
