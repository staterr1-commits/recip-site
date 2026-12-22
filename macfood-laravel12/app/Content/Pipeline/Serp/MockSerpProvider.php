<?php

namespace App\Content\Pipeline\Serp;

/**
 * Offline stand-in in the DataForSEO response shape. Results are invented
 * placeholders on example.org (never shown to readers, never stored as fact):
 * they exist only so the similarity check runs end to end. A test can add
 * fixed results for a query to prove a too-close title is caught.
 */
final class MockSerpProvider implements SerpProvider
{
    /** @param  array<string, list<array{title: string, url: string}>>  $fixtures */
    public function __construct(private readonly array $fixtures = []) {}

    public function search(string $query): array
    {
        $items = $this->fixtures[mb_strtolower($query)] ?? [
            ['title' => 'Easy '.ucwords($query).' Recipe | Example Kitchen', 'url' => 'https://example.org/a'],
            ['title' => 'Best Ever '.ucwords($query), 'url' => 'https://example.org/b'],
            ['title' => 'How to make '.$query.' at home', 'url' => 'https://example.org/c'],
        ];

        return [
            'results' => array_values(array_map(fn ($r, $i) => ['position' => $i + 1] + $r, $items, array_keys($items))),
            'cost_usd' => 0.0,
            'source' => 'mock',
        ];
    }

    public function name(): string
    {
        return 'mock';
    }
}
