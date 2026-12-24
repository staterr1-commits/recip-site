<?php

namespace App\Console\Commands;

use App\Content\Engine\ContentEngine;
use App\Content\Engine\Demand\DataForSeoDemandProvider;
use App\Content\Engine\Demand\MockDemandProvider;
use App\Content\Engine\Demand\WikipediaDemandProvider;
use App\Content\Pipeline\Serp\DataForSeoSerpProvider;
use App\Content\Pipeline\Serp\MockSerpProvider;
use App\Content\Pipeline\Serp\NullSerpProvider;
use App\Models\ContentCluster;
use Illuminate\Console\Command;

/**
 * AI SEO content engine: clusters, demand, competition, E1/E2.1 signals,
 * opportunity scores and the next content waves, over the registry.
 *
 *   php artisan content:engine                          (MOCK demand and SERP, free)
 *   php artisan content:engine --estimate --demand=dataforseo --serp=dataforseo
 *   php artisan content:engine --demand=dataforseo --serp=dataforseo --allow-paid
 */
class ContentEngineCommand extends Command
{
    protected $signature = 'content:engine
        {--demand= : mock, wikipedia (free interest signal) or dataforseo (paid search volume); default from config}
        {--serp=mock : none, mock or dataforseo}
        {--serp-top=50 : SERP queries for the top clusters}
        {--allow-paid : Allow calls that cost money}
        {--estimate : Only print what a paid run would cost}
        {--json= : Write the result as JSON to this path}';

    protected $description = 'Topic clusters, demand, competition, opportunity and next content waves (no publication)';

    public function handle(): int
    {
        $cfg = config('content_pipeline');
        $connection = config('database.default');
        $database = (string) config("database.connections.{$connection}.database");
        if (in_array(basename($database), $cfg['forbidden_databases'], true)) {
            $this->error("Refused: database \"{$database}\" is on the forbidden list.");

            return self::FAILURE;
        }
        $demandName = $this->option('demand') ?: $cfg['engine']['demand'];
        $serpName = (string) $this->option('serp');
        $top = max(0, (int) $this->option('serp-top'));
        $clusters = max(ContentCluster::query()->count(), 1);

        $dfs = $cfg['serp']['dataforseo'];
        $creds = ! empty($dfs['login']) && ! empty($dfs['password']);
        if ($this->option('estimate')) {
            $demandUsd = $demandName === 'dataforseo' ? (new DataForSeoDemandProvider($dfs, $cfg['engine']['dataforseo_search_volume']))->estimate($clusters) : 0.0;
            $serpUsd = $serpName === 'dataforseo' ? min($top, $clusters) * $cfg['prices']['dataforseo_serp_live'] : 0.0;
            $this->table(['item', 'calls', 'USD (prices NOT VERIFIED on dataforseo.com)'], [
                ['search volume ('.$demandName.')', $demandName === 'dataforseo' ? (int) ceil($clusters / $cfg['engine']['dataforseo_search_volume']['keywords_per_call']) : 0, $demandUsd],
                ['SERP live ('.$serpName.')', $serpName === 'dataforseo' ? min($top, $clusters) : 0, round($serpUsd, 4)],
                ['total', '', round($demandUsd + $serpUsd, 4)],
            ]);

            return self::SUCCESS;
        }
        if (($demandName === 'dataforseo' || $serpName === 'dataforseo') && ! $this->option('allow-paid')) {
            $this->error('Refused: DataForSEO costs money. Add --allow-paid to confirm (see --estimate).');

            return self::FAILURE;
        }
        if (($demandName === 'dataforseo' || $serpName === 'dataforseo') && ! $creds) {
            $this->error('Refused: DATAFORSEO_LOGIN / DATAFORSEO_PASSWORD are not set.');

            return self::FAILURE;
        }
        $demand = match ($demandName) {
            'mock' => new MockDemandProvider,
            'wikipedia' => new WikipediaDemandProvider((array) ($cfg['engine']['wikipedia'] ?? [])),
            'dataforseo' => new DataForSeoDemandProvider($dfs, $cfg['engine']['dataforseo_search_volume']),
            default => null,
        };
        $serp = match ($serpName) {
            'none' => new NullSerpProvider, 'mock' => new MockSerpProvider, 'dataforseo' => new DataForSeoSerpProvider($dfs), default => null,
        };
        if ($demand === null || $serp === null) {
            $this->error("Refused: unknown demand \"{$demandName}\" or SERP \"{$serpName}\".");

            return self::FAILURE;
        }

        $result = (new ContentEngine($cfg, $demand, $serp, $top))->run();
        $this->line(sprintf('clusters %d · demand %s (%s, $%s) · SERP %s (%d queries, $%s) · E1 run %s · %.1f s',
            $result['clusters'], $result['demand']['provider'], $result['demand']['label'], $result['demand']['cost_usd'],
            $result['serp']['provider'], $result['serp']['queries'], $result['serp']['cost_usd'], $result['e1']['run'] ?? '—', $result['seconds']));
        $this->table(array_keys($result['top'][0] ?? []), array_map(fn ($r) => array_values($r), $result['top']));
        foreach ($result['waves']['planned'] as $w) {
            $this->line(sprintf('wave %d: %d materials — %s', $w['wave'], $w['materials'], json_encode($w['by_status'])));
        }
        $this->line('backlog after the planned waves: '.$result['waves']['backlog_after_waves']);
        if ($path = $this->option('json')) {
            file_put_contents($path, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->line("JSON: {$path}");
        }

        return self::SUCCESS;
    }
}
