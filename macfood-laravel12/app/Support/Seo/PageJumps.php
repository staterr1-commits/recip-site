<?php

namespace App\Support\Seo;

/**
 * Shortcuts into long lists. With only "previous / next / nearby pages", page
 * 200 of a collection is 200 clicks from its first page, and so are the
 * recipes it lists: crawlers rarely go that deep. Each page therefore also
 * links to every "big step" page (at most about 20 of them) and to the
 * pages in steps of 10 around it and 3 pages either side, which keeps every
 * page of a list within about five clicks of the first.
 */
final class PageJumps
{
    public const MAX_BIG_STEPS = 20;

    /** @return list<int> */
    public static function for(int $current, int $last, int $window = 1): array
    {
        if ($last <= 10) {
            return [];
        }
        $big = max(10, (int) ceil($last / self::MAX_BIG_STEPS / 10) * 10);
        $pages = [$current - 3, $current + 3];
        for ($p = $big; $p <= $last; $p += $big) {
            $pages[] = $p;
        }
        for ($p = max(10, intdiv($current - $big, 10) * 10); $p <= min($last, $current + $big); $p += 10) {
            $pages[] = $p;
        }
        $pages = array_unique($pages);
        $pages = array_filter($pages, fn (int $p) => $p > 1 && $p < $last && abs($p - $current) > $window);
        sort($pages);

        return array_values($pages);
    }
}
