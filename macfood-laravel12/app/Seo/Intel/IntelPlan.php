<?php

namespace App\Seo\Intel;

use App\Models\SeoRecommendation as R;

/**
 * What one analysis would do: recommendations to create, open ones seen
 * again, verification results, skipped findings and every NOT_VERIFIED
 * reason. Built without writing; applied (or only shown, in a dry run) by
 * IntelAnalyzer.
 */
final class IntelPlan
{
    /** @var list<array{0: Finding, 1: string, 2: R|null}> finding, rule, previous DONE recommendation */
    public array $creations = [];

    /** @var list<array{0: R, 1: Finding}> */
    public array $seen = [];

    /** @var array<int, array{0: R, 1: string, 2: string, 3: array<string, mixed>}> recommendation id => recommendation, result, reason, event meta */
    public array $verifications = [];

    /** @var array<string, int> reason => count */
    public array $skipped = [];

    /** @var array<string, array{count: int, examples: list<string>}> */
    public array $notVerified = [];

    public function __construct(public readonly AuditRunView $view, private readonly int $maxExamples) {}

    public function create(Finding $finding, string $rule, ?R $previous = null): void
    {
        $this->creations[] = [$finding, $rule, $previous];
    }

    public function seen(R $recommendation, Finding $finding): void
    {
        $this->seen[] = [$recommendation, $finding];
    }

    /**
     * @param  array<string, mixed>  $meta  extra event metadata
     */
    public function verify(R $recommendation, string $result, string $reason, array $meta = []): void
    {
        // One verification per recommendation: a second finding at the same place adds nothing.
        $this->verifications[$recommendation->id] ??= [$recommendation, $result, $reason, $meta];
    }

    public function skip(string $reason): void
    {
        $this->skipped[$reason] = ($this->skipped[$reason] ?? 0) + 1;
    }

    public function notVerified(string $reason, string $example): void
    {
        $this->notVerified[$reason] ??= ['count' => 0, 'examples' => []];
        $this->notVerified[$reason]['count']++;
        if (count($this->notVerified[$reason]['examples']) < max(0, $this->maxExamples)) {
            $this->notVerified[$reason]['examples'][] = $example;
        }
    }

    /**
     * @return array<string, array{count: int, examples: list<string>}>|null
     */
    public function notVerifiedSummary(): ?array
    {
        if ($this->notVerified === []) {
            return null;
        }
        $summary = $this->notVerified;
        ksort($summary);

        return $summary;
    }

    public function regressionCount(): int
    {
        return count(array_filter($this->creations, fn (array $c) => $c[1] === R::RULE_REGRESSION));
    }

    public function confirmedCount(): int
    {
        return count(array_filter($this->verifications, fn (array $v) => $v[1] === R::VERIFICATION_CONFIRMED));
    }

    /**
     * @return array<string, int> rule => recommendations to create
     */
    public function creationsByRule(): array
    {
        $counts = [];
        foreach ($this->creations as [, $rule]) {
            $counts[$rule] = ($counts[$rule] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    }
}
