<?php

namespace App\Content\Engine\Demand;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google Ads search volume from DataForSEO
 * (/v3/keywords_data/google_ads/search_volume/live), up to 1 000 keywords
 * per call. Paid: needs DATAFORSEO_LOGIN / DATAFORSEO_PASSWORD and
 * --allow-paid. The price per call is from configuration (taken from
 * OpenSEO's source; NOT VERIFIED on dataforseo.com); the cost DataForSEO
 * reports is recorded instead when it is present.
 */
final class DataForSeoDemandProvider implements DemandProvider
{
    public function __construct(private readonly array $serpCfg, private readonly array $price) {}

    public function name(): string
    {
        return 'dataforseo';
    }

    public function paid(): bool
    {
        return true;
    }

    public function volumes(array $keywords): array
    {
        $rows = [];
        $cost = 0.0;
        foreach (array_chunk(array_values(array_unique($keywords)), (int) $this->price['keywords_per_call']) as $chunk) {
            $response = Http::withBasicAuth((string) $this->serpCfg['login'], (string) $this->serpCfg['password'])
                ->timeout(120)->retry(2, 2000)
                ->post('https://api.dataforseo.com/v3/keywords_data/google_ads/search_volume/live', [[
                    'keywords' => $chunk,
                    'location_code' => $this->serpCfg['location_code'],
                    'language_code' => $this->serpCfg['language_code'],
                ]]);
            $task = $response->json('tasks.0');
            if (! $response->successful() || ! is_array($task)) {
                throw new RuntimeException('DataForSEO: HTTP '.$response->status());
            }
            $cost += (float) ($task['cost'] ?? $this->price['usd_per_call']);
            foreach ((array) ($task['result'] ?? []) as $r) {
                $rows[(string) $r['keyword']] = [
                    'volume' => isset($r['search_volume']) ? (int) $r['search_volume'] : null,
                    'competition' => isset($r['competition_index']) ? round($r['competition_index'] / 100, 2) : null,
                    'cpc' => isset($r['cpc']) ? (float) $r['cpc'] : null,
                ];
            }
        }

        return ['rows' => $rows, 'cost_usd' => round($cost, 4), 'label' => 'DATAFORSEO'];
    }

    public function estimate(int $keywords): float
    {
        return round(ceil($keywords / (int) $this->price['keywords_per_call']) * (float) $this->price['usd_per_call'], 4);
    }
}
