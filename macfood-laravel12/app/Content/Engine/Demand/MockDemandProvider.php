<?php

namespace App\Content\Engine\Demand;

/**
 * Deterministic placeholder numbers, labelled MOCK everywhere they appear.
 * They exist only so the ranking, waves and reports can be run and tested
 * without paid data; they say nothing about real demand.
 */
final class MockDemandProvider implements DemandProvider
{
    public function name(): string
    {
        return 'mock';
    }

    public function paid(): bool
    {
        return false;
    }

    public function volumes(array $keywords): array
    {
        $rows = [];
        foreach ($keywords as $k) {
            $h = hexdec(substr(hash('sha256', 'demand|'.$k), 0, 8));
            $rows[$k] = ['volume' => (int) (10 * 10 ** (($h % 1000) / 333)), 'competition' => round(($h >> 10) % 100 / 100, 2), 'cpc' => null];
        }

        return ['rows' => $rows, 'cost_usd' => 0.0, 'label' => 'MOCK'];
    }

    public function estimate(int $keywords): float
    {
        return 0.0;
    }
}
