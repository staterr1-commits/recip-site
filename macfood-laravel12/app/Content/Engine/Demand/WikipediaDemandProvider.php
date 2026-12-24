<?php

namespace App\Content\Engine\Demand;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Free demand signal: how often people read the English Wikipedia article
 * on a dish or ingredient (official MediaWiki API, no key, no cost).
 *
 * It is a measure of INTEREST in a topic, not of Google search volume: the
 * label WIKIPEDIA_PAGEVIEWS says so wherever the number is stored, and
 * "volume" is the sum of daily page views over the last `days` days.
 * Competition and CPC are unknown (null).
 *
 * For each keyword ("historical potato soup recipes") the topic words
 * ("potato soup") are first read as an article title, 50 per request; only
 * topics without such an article go through the API's search (at most
 * max_searches). Requests are paced (pause_ms) and a 429 stops the run with
 * the rest left unknown (null), never guessed.
 */
final class WikipediaDemandProvider implements DemandProvider
{
    private const API = 'https://en.wikipedia.org/w/api.php';

    /** Words of the cluster keyword that are not the topic. */
    private const NOISE = ['historical', 'recipes', 'recipe', 'old', 'traditional'];

    public function __construct(private readonly array $config = []) {}

    public function name(): string
    {
        return 'wikipedia';
    }

    public function paid(): bool
    {
        return false;
    }

    public function estimate(int $keywords): float
    {
        return 0.0;
    }

    public static function topic(string $keyword): string
    {
        $words = array_filter(preg_split('/\s+/', mb_strtolower(trim($keyword))) ?: [], fn ($w) => ! in_array($w, self::NOISE, true));

        return trim(implode(' ', $words));
    }

    /** Requests made by the last volumes() call, and whether the API asked us to slow down. */
    public int $requests = 0;

    public bool $rateLimited = false;

    public function volumes(array $keywords): array
    {
        $days = max(1, min(60, (int) ($this->config['days'] ?? 60)));
        $maxSearches = max(0, (int) ($this->config['max_searches'] ?? 100));
        $this->requests = 0;
        $this->rateLimited = false;

        // 1. The topic itself as an article title ("Potato soup"), 50 per request.
        $topics = [];
        foreach ($keywords as $keyword) {
            $topic = self::topic($keyword);
            $topics[$keyword] = $topic === '' ? null : mb_strtoupper(mb_substr($topic, 0, 1)).mb_substr($topic, 1);
        }
        $views = $this->views(array_values(array_unique(array_filter($topics))), $days);

        // 2. Topics without an article of that name: the search's best match (few, paced).
        $titles = [];
        $searches = 0;
        foreach ($topics as $keyword => $title) {
            if ($title === null || array_key_exists($title, $views)) {
                $titles[$keyword] = $title;

                continue;
            }
            $titles[$keyword] = null;
            if ($searches < $maxSearches && ! $this->rateLimited) {
                $searches++;
                $titles[$keyword] = $this->bestTitle(mb_strtolower($title));
            }
        }
        $views += $this->views(array_values(array_diff(array_unique(array_filter($titles)), array_keys($views))), $days);

        $rows = [];
        foreach ($keywords as $keyword) {
            $title = $titles[$keyword] ?? null;
            $rows[$keyword] = ['volume' => $title !== null ? ($views[$title] ?? null) : null, 'competition' => null, 'cpc' => null, 'article' => $title];
        }

        return ['rows' => $rows, 'cost_usd' => 0.0, 'label' => 'WIKIPEDIA_PAGEVIEWS'];
    }

    /**
     * @param  list<string>  $titles
     * @return array<string, int>
     */
    private function views(array $titles, int $days): array
    {
        $out = [];
        foreach (array_chunk($titles, 50) as $chunk) {
            if ($this->rateLimited) {
                break;
            }
            $out += $this->pageviews($chunk, $days);
        }

        return $out;
    }

    private function request(array $query): ?array
    {
        if ($this->rateLimited) {
            return null;
        }
        // Polite pacing (Wikimedia API etiquette): one request at a time, a pause between.
        $pause = (int) ($this->config['pause_ms'] ?? 1000);
        if ($this->requests > 0 && $pause > 0) {
            usleep($pause * 1000);
        }
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->requests++;
            try {
                $response = Http::withHeaders(['User-Agent' => (string) ($this->config['user_agent'] ?? 'MacFoodSEO/1.0')])
                    ->timeout((int) ($this->config['timeout'] ?? 20))
                    ->get(self::API, $query + ['format' => 'json', 'formatversion' => 2, 'maxlag' => 5]);
            } catch (Throwable) {
                return null;
            }
            if ($response->status() === 429 || $response->status() === 503) {
                $wait = min(60, max(1, (int) $response->header('Retry-After')));
                if ($attempt === 0 && $pause > 0) {
                    sleep($wait);

                    continue;
                }
                $this->rateLimited = true;

                return null;
            }

            return $response->successful() ? $response->json() : null;
        }

        return null;
    }

    private function bestTitle(string $topic): ?string
    {
        $data = $this->request(['action' => 'query', 'list' => 'search', 'srsearch' => $topic, 'srlimit' => 1, 'srnamespace' => 0]);
        $title = $data['query']['search'][0]['title'] ?? null;

        return is_string($title) ? $title : null;
    }

    /**
     * @param  list<string>  $titles
     * @return array<string, int> title => views
     */
    private function pageviews(array $titles, int $days): array
    {
        $data = $this->request(['action' => 'query', 'prop' => 'pageviews', 'pvipdays' => $days, 'titles' => implode('|', $titles), 'redirects' => 1]);
        $redirects = [];
        foreach (array_merge($data['query']['normalized'] ?? [], $data['query']['redirects'] ?? []) as $r) {
            $redirects[$r['to']][] = $r['from'];
        }
        $out = [];
        foreach ($data['query']['pages'] ?? [] as $page) {
            if (! isset($page['pageviews']) || ! empty($page['missing'])) {
                continue;
            }
            $sum = (int) array_sum(array_map('intval', array_filter((array) $page['pageviews'], fn ($v) => $v !== null)));
            $out[$page['title']] = $sum;
            foreach ($redirects[$page['title']] ?? [] as $from) {
                $out[$from] = $sum;
            }
        }

        return $out;
    }
}
