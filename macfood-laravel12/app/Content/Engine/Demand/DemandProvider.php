<?php

namespace App\Content\Engine\Demand;

/** Search demand for keywords. */
interface DemandProvider
{
    public function name(): string;

    /** True when a call costs money (needs --allow-paid). */
    public function paid(): bool;

    /**
     * @param  list<string>  $keywords
     * @return array{rows: array<string, array{volume: ?int, competition: ?float, cpc: ?float}>, cost_usd: float, label: string}
     */
    public function volumes(array $keywords): array;

    /** What volumes() would cost for this many keywords, before calling it. */
    public function estimate(int $keywords): float;
}
