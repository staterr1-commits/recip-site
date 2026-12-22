<?php

namespace App\Content\Pipeline;

/**
 * Cost from token counts and the price table in config/content_pipeline.php.
 * Mock runs cost nothing; their token counts drive the projection.
 */
final class CostEstimator
{
    /** Actual cost of one item (0 for the mock provider). */
    public static function item(string $provider, array $cfg, array $tokens): float
    {
        if ($provider === 'mock') {
            return 0.0;
        }

        return self::tokens($cfg, $tokens, false);
    }

    public static function tokens(array $cfg, array $tokens, bool $batch, ?array $models = null): float
    {
        $models ??= ['writer' => $cfg['roles']['writer']['model'], 'reviewer' => $cfg['roles']['reviewer']['model']];
        $usd = 0.0;
        foreach (['writer', 'reviewer'] as $role) {
            $p = $cfg['prices'][$models[$role]] ?? null;
            if ($p === null) {
                continue;
            }
            $usd += (($tokens[$role.'_in'] ?? 0) * $p['input'] + ($tokens[$role.'_out'] ?? 0) * $p['output']) / 1_000_000;
        }

        return round($batch ? $usd * $cfg['prices']['batch_discount'] : $usd, 6);
    }

    /**
     * Projection for N materials from measured average tokens per item.
     *
     * @param  array{writer_in: float, writer_out: float, reviewer_in: float, reviewer_out: float}  $avg
     * @param  array{writer: string, reviewer: string}  $models
     */
    public static function project(array $cfg, array $avg, int $n, array $models, bool $batch, float $thinkingFactor, string $serp): array
    {
        $tok = [];
        foreach ($avg as $k => $v) {
            $tok[$k] = $v * $n * (str_ends_with($k, '_out') ? $thinkingFactor : 1.0);
        }
        $ai = self::tokens($cfg, $tok, $batch, $models);
        $serpUsd = match ($serp) {
            'standard' => $n * $cfg['prices']['dataforseo_serp_standard'],
            'live' => $n * $cfg['prices']['dataforseo_serp_live'],
            default => 0.0,
        };

        return ['ai_usd' => round($ai, 2), 'serp_usd' => round($serpUsd, 2), 'total_usd' => round($ai + $serpUsd, 2)];
    }
}
