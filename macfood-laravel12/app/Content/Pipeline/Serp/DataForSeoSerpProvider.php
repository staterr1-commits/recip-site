<?php

namespace App\Content\Pipeline\Serp;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google organic results from DataForSEO (/v3/serp/google/organic/live/advanced),
 * the provider OpenSEO uses. Paid per request; needs DATAFORSEO_LOGIN and
 * DATAFORSEO_PASSWORD and the --allow-paid flag. The reported task cost is
 * recorded per item.
 */
final class DataForSeoSerpProvider implements SerpProvider
{
    public function __construct(private readonly array $cfg) {}

    public function name(): string
    {
        return 'dataforseo';
    }

    public function search(string $query): array
    {
        $response = Http::withBasicAuth((string) $this->cfg['login'], (string) $this->cfg['password'])
            ->timeout(60)->retry(2, 1000)
            ->post('https://api.dataforseo.com/v3/serp/google/organic/live/advanced', [[
                'keyword' => $query,
                'location_code' => $this->cfg['location_code'],
                'language_code' => $this->cfg['language_code'],
                'depth' => $this->cfg['depth'],
                'device' => 'desktop',
            ]]);
        $task = $response->json('tasks.0');
        if (! $response->successful() || ! is_array($task)) {
            throw new RuntimeException('DataForSEO: HTTP '.$response->status());
        }
        $results = [];
        foreach ((array) data_get($task, 'result.0.items', []) as $item) {
            if (($item['type'] ?? null) === 'organic') {
                $results[] = ['position' => (int) ($item['rank_absolute'] ?? 0), 'title' => (string) ($item['title'] ?? ''), 'url' => (string) ($item['url'] ?? '')];
            }
        }

        return ['results' => $results, 'cost_usd' => (float) ($task['cost'] ?? 0), 'source' => 'dataforseo'];
    }
}
