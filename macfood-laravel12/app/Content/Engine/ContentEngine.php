<?php

namespace App\Content\Engine;

use App\Content\Engine\Demand\DemandProvider;
use App\Content\Pipeline\Checks\Text;
use App\Content\Pipeline\Serp\SerpProvider;
use App\Models\ContentCluster;
use App\Models\ContentRegistryEntry as E;
use App\Models\SeoAuditRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AI SEO content engine over the registry:
 *
 *   topic clusters (category × main ingredient, from the rule classifier)
 *   → search demand per cluster keyword (DemandProvider: MOCK or DataForSEO)
 *   → competition (SerpProvider: MOCK or DataForSEO; how many ranking titles
 *     already target the keyword)
 *   → signals from E1 (open audit issues of the cluster's records) and E2.1
 *     (open recommendations for them)
 *   → opportunity score per cluster (formula below, every factor stored)
 *   → next content waves: materials ordered by prerequisite, cluster score
 *     and quality, cut into waves; each wave lists what must happen first
 *   → analytics of what the pipeline produced so far
 *
 * Writes only content_clusters and content_registry.wave. Proposals are
 * AI_PROPOSAL; numbers from MOCK providers are labelled MOCK.
 */
final class ContentEngine
{
    private const PREREQUISITE = [
        E::READY => 'none: rights cleared; the pipeline can draft it now',
        E::NEEDS_REVIEW => 'editorial review of the source record (or of the refused draft) first',
        E::RIGHTS_UNRESOLVED => 'rights decision first (EU status / edition / import permission)',
    ];

    /** Dish word per category; empty where the main ingredient already says it. */
    private const DISH = [
        'soup' => 'soup', 'sauce' => 'sauce', 'cake_dessert' => 'cake and dessert', 'bread' => 'bread', 'salad' => 'salad',
        'preserves' => 'preserve', 'beverage' => 'drink', 'egg_dish' => 'egg dish',
        'meat' => '', 'poultry' => '', 'fish_seafood' => '', 'grain_pasta' => '', 'vegetable' => '', 'other' => '',
    ];

    private const ALONE = ['meat' => 'meat', 'poultry' => 'poultry', 'fish_seafood' => 'fish and seafood', 'grain_pasta' => 'rice and grain', 'vegetable' => 'vegetable', 'other' => ''];

    private const INGREDIENT = ['lemon_orange' => 'citrus', 'flour_dough' => 'flour', 'lamb_mutton' => 'lamb and mutton', 'chile' => 'chili', 'berries' => 'berry'];

    public function __construct(
        private readonly array $cfg,
        private readonly DemandProvider $demand,
        private readonly SerpProvider $serp,
        private readonly int $serpTop = 50,
    ) {}

    public static function keyword(string $category, string $main): string
    {
        $ing = $main === 'other' ? '' : (self::INGREDIENT[$main] ?? str_replace('_', ' ', $main));
        $dish = $ing === '' ? (self::DISH[$category] ?: (self::ALONE[$category] ?? str_replace('_', ' ', $category))) : (self::DISH[$category] ?? '');
        if ($category === 'egg_dish' && $ing === 'egg') {
            $dish = 'dish';
        }

        return trim(preg_replace('/\s+/', ' ', "historical {$ing} {$dish} recipes"));
    }

    public function run(): array
    {
        $t0 = microtime(true);
        $version = $this->cfg['engine']['algorithm_version'];

        // 1. Clusters from the registry.
        $clusters = [];
        E::query()->toBase()->select(['id', 'archive_recipe_id', 'cluster_key', 'status', 'collection', 'quality', 'classification'])
            ->orderBy('id')->chunkById(5000, function ($rows) use (&$clusters) {
                foreach ($rows as $r) {
                    $key = $r->cluster_key ?: 'other/other';
                    $c = &$clusters[$key];
                    if ($c === null) {
                        $cls = (array) json_decode((string) $r->classification, true);
                        $c = ['key' => $key, 'category' => $cls['category'] ?? explode('/', $key)[0], 'main' => $cls['main_ingredient'] ?? (explode('/', $key)[1] ?? 'other'),
                            'size' => 0, 'by_status' => [], 'by_cuisine' => [], 'quality_sum' => 0, 'quality_n' => 0, 'archive_ids' => []];
                    }
                    $c['size']++;
                    $c['by_status'][$r->status] = ($c['by_status'][$r->status] ?? 0) + 1;
                    if ($r->collection) {
                        $c['by_cuisine'][$r->collection] = ($c['by_cuisine'][$r->collection] ?? 0) + 1;
                    }
                    $q = json_decode((string) $r->quality, true);
                    if (isset($q['score']) && ! in_array($r->status, [E::DUPLICATE, E::REJECTED], true)) {
                        $c['quality_sum'] += $q['score'];
                        $c['quality_n']++;
                    }
                    if ($r->archive_recipe_id) {
                        $c['archive_ids'][] = (int) $r->archive_recipe_id;
                    }
                    unset($c);
                }
            });

        // 2. Demand.
        $keywords = [];
        foreach ($clusters as $k => $c) {
            $clusters[$k]['keyword'] = self::keyword($c['category'], $c['main']);
            $keywords[] = $clusters[$k]['keyword'];
        }
        $demand = $this->demand->volumes(array_values(array_unique($keywords)));

        // 3. E1 and E2.1 signals for the cluster's archive records.
        [$e1, $e1Run] = $this->e1Issues();
        $e21 = $this->e21Open();

        // 4. Score. Usable supply = what is or can become draftable.
        $maxVolume = max([1, ...array_values(array_map(fn ($r) => (int) ($r['volume'] ?? 0), $demand['rows']))]);
        $maxSupply = 1;
        foreach ($clusters as $c) {
            $maxSupply = max($maxSupply, $this->supply($c));
        }
        foreach ($clusters as $k => $c) {
            $d = $demand['rows'][$c['keyword']] ?? ['volume' => null, 'competition' => null];
            $quality = $c['quality_n'] ? $c['quality_sum'] / $c['quality_n'] : 0;
            $processed = $c['by_status'][E::PROCESSED] ?? 0;
            $supply = $this->supply($c);
            $f = [
                'demand' => $d['volume'] !== null ? log10(1 + $d['volume']) / log10(1 + $maxVolume) : 0.0,
                'competition' => (float) ($d['competition'] ?? 0.5),
                'quality' => $quality / 100,
                'coverage_gap' => $c['size'] ? 1 - $processed / max(1, $supply + $processed) : 0,
                'supply' => log10(1 + $supply) / log10(1 + $maxSupply),
            ];
            $score = 100 * ($f['demand'] ** 0.5) * (1 - 0.6 * $f['competition']) * $f['quality'] * (0.5 + 0.5 * $f['coverage_gap']) * (0.4 + 0.6 * $f['supply']);
            $issues = array_sum(array_map(fn ($id) => $e1[$id] ?? 0, $c['archive_ids']));
            $open = array_sum(array_map(fn ($id) => $e21[$id] ?? 0, $c['archive_ids']));
            $clusters[$k] += [
                'avg_quality' => round($quality, 1), 'processed' => $processed, 'ready' => $c['by_status'][E::READY] ?? 0,
                'supply' => $supply, 'factors' => array_map(fn ($v) => round($v, 3), $f), 'score' => round($score, 3),
                'demand_row' => $d, 'signals' => ['e1_issues' => $issues, 'e1_run' => $e1Run, 'e21_open_recommendations' => $open],
            ];
        }
        uasort($clusters, fn ($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($a['key'], $b['key']));

        // 5. Competition for the top clusters (SERP calls cost money with DataForSEO).
        $serpCost = 0.0;
        $i = 0;
        foreach ($clusters as $k => $c) {
            if ($i++ >= $this->serpTop || $c['category'] === 'other') {
                $clusters[$k]['competition'] = null;

                continue;
            }
            $res = $this->serp->search($c['keyword']);
            $serpCost += (float) $res['cost_usd'];
            $titles = array_column($res['results'], 'title');
            $kw = Text::words($c['keyword']);
            $targeting = count(array_filter($titles, fn ($t) => Text::jaccard($kw, Text::words($t)) >= 0.3));
            $clusters[$k]['competition'] = ['source' => strtoupper($res['source']), 'results' => count($titles), 'titles_targeting_keyword' => $targeting, 'top_titles' => array_slice($titles, 0, 3)];
        }

        // 6. Store clusters (stale keys removed).
        DB::transaction(function () use ($clusters, $version, $demand) {
            $rank = 0;
            foreach ($clusters as $c) {
                $rank++;
                ContentCluster::query()->updateOrCreate(['cluster_key' => $c['key']], [
                    'label' => $c['keyword'], 'category' => $c['category'], 'main_ingredient' => $c['main'], 'size' => $c['size'],
                    'by_status' => $c['by_status'], 'by_cuisine' => $this->top($c['by_cuisine'], 8), 'ready' => $c['ready'], 'processed' => $c['processed'],
                    'avg_quality' => $c['avg_quality'],
                    'demand' => ['label' => $demand['label'], 'keyword' => $c['keyword']] + $c['demand_row'],
                    'competition' => $c['competition'], 'signals' => $c['signals'] + ['factors' => $c['factors'], 'rank' => $rank, 'supply' => $c['supply']],
                    'opportunity_score' => $c['score'], 'wave' => null, 'algorithm_version' => $version,
                ]);
            }
            ContentCluster::query()->whereNotIn('cluster_key', array_keys($clusters))->delete();
        });

        // 7. Waves.
        $waves = $this->waves(array_keys($clusters));

        return [
            'clusters' => count($clusters),
            'demand' => ['provider' => $this->demand->name(), 'label' => $demand['label'], 'keywords' => count($keywords), 'cost_usd' => $demand['cost_usd']],
            'serp' => ['provider' => $this->serp->name(), 'queries' => min($this->serpTop, count($clusters)), 'cost_usd' => round($serpCost, 4)],
            'e1' => ['run' => $e1Run, 'records_with_issues' => count($e1)],
            'e21' => ['records_with_open_recommendations' => count($e21), 'table' => Schema::hasTable('seo_recommendations')],
            'top' => array_map(fn ($c) => [
                'cluster' => $c['key'], 'keyword' => $c['keyword'], 'score' => $c['score'], 'size' => $c['size'], 'supply' => $c['supply'],
                'processed' => $c['processed'], 'avg_quality' => $c['avg_quality'], 'volume_'.strtolower($demand['label']) => $c['demand_row']['volume'] ?? null,
                'e1_issues' => $c['signals']['e1_issues'],
            ], array_slice(array_values($clusters), 0, 15)),
            'waves' => $waves,
            'seconds' => round(microtime(true) - $t0, 2),
        ];
    }

    private function supply(array $c): int
    {
        return ($c['by_status'][E::READY] ?? 0) + ($c['by_status'][E::NEEDS_REVIEW] ?? 0) + ($c['by_status'][E::RIGHTS_UNRESOLVED] ?? 0);
    }

    private function top(array $counts, int $n): array
    {
        arsort($counts);

        return array_slice($counts, 0, $n, true);
    }

    /** @return array{0: array<int, int>, 1: ?int} archive record id => open issues in the latest E1 run */
    private function e1Issues(): array
    {
        $run = SeoAuditRun::query()->where('status', 'completed')->latest('id')->first();
        if ($run === null) {
            return [[], null];
        }
        $out = [];
        foreach (DB::table('seo_audit_issues')->where('seo_audit_run_id', $run->id)->where('subject_key', 'like', 'archive_recipe:%')
            ->selectRaw('subject_key, count(*) n')->groupBy('subject_key')->get() as $r) {
            $out[(int) substr($r->subject_key, 15)] = (int) $r->n;
        }

        return [$out, $run->id];
    }

    /** @return array<int, int> archive record id => open E2.1 recommendations */
    private function e21Open(): array
    {
        if (! Schema::hasTable('seo_recommendations')) {
            return [];
        }
        $out = [];
        foreach (DB::table('seo_recommendations')->whereNotNull('open_key')->where('subject_key', 'like', 'archive_recipe:%')
            ->selectRaw('subject_key, count(*) n')->groupBy('subject_key')->get() as $r) {
            $out[(int) substr($r->subject_key, 15)] = (int) $r->n;
        }

        return $out;
    }

    /**
     * Next waves over everything not yet drafted that could become a page:
     * ordered by prerequisite (draftable now, then review, then rights),
     * cluster rank and quality, cut into waves of the configured size.
     */
    private function waves(array $rankedKeys): array
    {
        $rank = array_flip($rankedKeys);
        $order = [E::READY => 0, E::NEEDS_REVIEW => 1, E::RIGHTS_UNRESOLVED => 2];
        $items = [];
        E::query()->toBase()->whereIn('status', array_keys($order))->select(['id', 'status', 'cluster_key', 'quality'])
            ->orderBy('id')->chunkById(5000, function ($rows) use (&$items, $rank, $order) {
                foreach ($rows as $r) {
                    $q = json_decode((string) $r->quality, true);
                    $items[] = [(int) $r->id, $order[$r->status], $rank[$r->cluster_key ?: 'other/other'] ?? PHP_INT_MAX, -(int) ($q['score'] ?? 0), $r->status, $r->cluster_key];
                }
            });
        usort($items, fn ($a, $b) => [$a[1], $a[2], $a[3], $a[0]] <=> [$b[1], $b[2], $b[3], $b[0]]);

        $size = (int) $this->cfg['engine']['waves']['size'];
        $count = (int) $this->cfg['engine']['waves']['count'];
        E::query()->whereNotNull('wave')->update(['wave' => null]);
        $out = [];
        foreach (array_slice(array_chunk($items, $size), 0, $count) as $w => $chunk) {
            $wave = $w + 1;
            foreach (array_chunk(array_column($chunk, 0), 1000) as $ids) {
                E::query()->whereKey($ids)->update(['wave' => $wave]);
            }
            $status = array_count_values(array_column($chunk, 4));
            $clusters = array_count_values(array_map('strval', array_column($chunk, 5)));
            arsort($clusters);
            $out[] = [
                'wave' => $wave, 'materials' => count($chunk), 'by_status' => $status,
                'prerequisites' => array_intersect_key(self::PREREQUISITE, $status),
                'top_clusters' => array_slice($clusters, 0, 5, true),
            ];
        }
        ContentCluster::query()->update(['wave' => null]);
        foreach ($out as $w) {
            ContentCluster::query()->whereIn('cluster_key', array_keys($w['top_clusters']))->whereNull('wave')->update(['wave' => $w['wave']]);
        }

        return ['size' => $size, 'planned' => $out, 'backlog_after_waves' => max(0, count($items) - $size * $count), 'eligible_total' => count($items)];
    }
}
