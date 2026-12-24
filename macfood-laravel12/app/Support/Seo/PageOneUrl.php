<?php

namespace App\Support\Seo;

/**
 * The first page of a list has one address: without "page=1". Links to it
 * from the pagination use that address, so crawlers never see a duplicate.
 */
final class PageOneUrl
{
    public static function strip(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }
        $parts = parse_url($url);
        if (! isset($parts['query'])) {
            return $url;
        }
        parse_str($parts['query'], $query);
        if ((string) ($query['page'] ?? '') !== '1') {
            return $url;
        }
        unset($query['page']);
        $base = strtok($url, '?');

        return $query === [] ? $base : $base.'?'.http_build_query($query);
    }
}
