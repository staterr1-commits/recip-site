<?php

namespace App\Support\Http;

use Illuminate\Support\Facades\URL;

/**
 * The site answers only to its own domain (Host header attack, audit P-2):
 * the host of APP_URL plus macfood.trusted_hosts. Every generated URL
 * (canonical, sitemap, robots.txt, links) uses APP_URL, never the request's
 * Host header. Local development and the test suite are not restricted.
 */
final class HostGuard
{
    /** @return list<string> regular expressions for TrustHosts */
    public static function patterns(): array
    {
        $hosts = array_merge([parse_url((string) config('app.url'), PHP_URL_HOST)], (array) config('macfood.trusted_hosts', []));

        return array_values(array_unique(array_map(
            fn (string $host) => '^'.preg_quote(strtolower($host), '/').'$',
            array_filter($hosts, fn ($h) => is_string($h) && $h !== ''),
        )));
    }

    /** Generated URLs always start with APP_URL (scheme and host). */
    public static function pinRootUrl(): void
    {
        $url = rtrim((string) config('app.url'), '/');
        if ($url === '') {
            return;
        }
        URL::forceRootUrl($url);
        if (str_starts_with($url, 'https://')) {
            URL::forceScheme('https');
        }
    }
}
