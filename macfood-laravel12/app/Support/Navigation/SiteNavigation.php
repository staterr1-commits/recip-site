<?php

namespace App\Support\Navigation;

/**
 * Resolves config/navigation.php for the current request: URLs and the
 * "current section" flag used for aria-current.
 */
class SiteNavigation
{
    /**
     * @return list<array{label: string, url: string, current: bool}>
     */
    public static function items(string $group): array
    {
        $request = request();

        return array_map(fn (array $item) => [
            'label' => $item['label'],
            'url' => route($item['route']).(isset($item['fragment']) ? '#'.$item['fragment'] : ''),
            'current' => $request->routeIs(...$item['active']),
        ], (array) config('navigation.'.$group, []));
    }
}
