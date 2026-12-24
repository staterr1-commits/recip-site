<?php

namespace App\Console\Commands;

use App\Models\ContentCluster;
use App\Seo\Search\SearchOpportunities;
use Illuminate\Console\Command;

class SeoOpportunities extends Command
{
    protected $signature = 'seo:opportunities {--limit=20 : Rows per list} {--json= : Also write the result to this new file}';

    protected $description = 'What to work on next: striking-distance queries, low-CTR pages and content gaps (imported search data), and topic clusters by opportunity (read-only)';

    public function handle(): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $result = (new SearchOpportunities((array) config('seo_ai.search')))->build($limit);

        if ($result['period'] === null) {
            $this->warn('No search data imported yet: export Performance from Google Search Console and run seo:search:import.');
        } else {
            $this->info("Search data {$result['period']['from']} – {$result['period']['to']}: ".json_encode($result['totals']));
            $this->table(['striking distance query', 'impr.', 'pos.', 'intent', 'action'],
                array_map(fn ($r) => [$r['query'], $r['impressions'], $r['position'], $r['intent'], $r['action']], $result['striking']));
            $this->table(['low-CTR page', 'impr.', 'CTR', 'expected', 'pos.'],
                array_map(fn ($r) => [$r['page'], $r['impressions'], $r['ctr'], $r['expected_ctr'], $r['position']], $result['low_ctr']));
            $this->table(['content gap query', 'impr.', 'intent', 'action'],
                array_map(fn ($r) => [$r['query'], $r['impressions'], $r['intent'], $r['action']], $result['gaps']));
        }

        $clusters = ContentCluster::query()->orderByDesc('opportunity_score')->limit($limit)->get();
        $this->table(['topic cluster', 'records', 'demand', 'source', 'score', 'wave'], $clusters->map(fn ($c) => [
            $c->label ?: $c->cluster_key, $c->size, $c->demand['volume'] ?? '—', $c->demand['label'] ?? '—', round((float) $c->opportunity_score, 1), $c->wave ?? '—',
        ])->all());
        if (($clusters->first()?->demand['label'] ?? null) === 'MOCK') {
            $this->warn('Cluster demand is MOCK (made-up numbers). Run: php artisan content:engine --demand=wikipedia (free) for a real interest signal.');
        }

        if ($path = $this->option('json')) {
            if (file_exists($path)) {
                $this->error("Refused: {$path} exists.");

                return self::FAILURE;
            }
            file_put_contents($path, json_encode(['search' => $result, 'clusters' => $clusters->toArray()], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        return self::SUCCESS;
    }
}
