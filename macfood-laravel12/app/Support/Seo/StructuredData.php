<?php

namespace App\Support\Seo;

/**
 * Schema.org JSON-LD that describes the site itself, not recipe content
 * (recipe JSON-LD stays with the models and the publication gate).
 *
 * - breadcrumbs(): BreadcrumbList built from the same items as the visible
 *   breadcrumb (x-breadcrumbs), so the two can never differ.
 * - site(): WebSite with the site search, and the publishing Organization.
 */
class StructuredData
{
    /**
     * @param  list<array{0: string, 1?: ?string}>  $items  [label, url]; the last item is the current page
     */
    public static function breadcrumbs(array $items, string $currentUrl): array
    {
        $elements = [];
        foreach (array_values($items) as $i => $item) {
            $url = $item[1] ?? null;
            $elements[] = [
                '@type' => 'ListItem',
                'position' => $i + 1,
                'name' => $item[0],
                'item' => $url ?? $currentUrl,
            ];
        }

        return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $elements];
    }

    public static function site(): array
    {
        $home = route('home');
        $name = (string) config('app.name');

        return [
            '@context' => 'https://schema.org',
            '@graph' => [
                [
                    '@type' => 'WebSite',
                    '@id' => $home.'#website',
                    'url' => $home,
                    'name' => $name,
                    'inLanguage' => str_replace('_', '-', app()->getLocale()),
                    'publisher' => ['@id' => $home.'#organization'],
                    'potentialAction' => [
                        '@type' => 'SearchAction',
                        'target' => ['@type' => 'EntryPoint', 'urlTemplate' => route('search').'?q={search_term_string}'],
                        'query-input' => 'required name=search_term_string',
                    ],
                ],
                [
                    '@type' => 'Organization',
                    '@id' => $home.'#organization',
                    'name' => $name,
                    'url' => $home,
                ],
            ],
        ];
    }

    /**
     * JSON for a <script type="application/ld+json"> block: no "</script>" or
     * other HTML can break out of it.
     */
    public static function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
    }
}
