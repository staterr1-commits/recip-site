<?php

namespace Tests\Feature\E2;

use App\Models\SeoAuditIssue;
use App\Models\SeoAuditRun;
use App\Models\SeoIntelRun;
use App\Models\SeoRecommendation;
use App\Seo\Intel\IntelAnalyzer;
use App\Seo\Intel\RecommendationWorkflow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\E1\SeoAuditTestCase;

/**
 * Shared fixtures of the Stage E2.1 tests. E1 runs are written directly as
 * rows (as the auditor stores them) so that every situation can be built
 * exactly; one test also uses a real E1 run.
 */
abstract class IntelTestCase extends SeoAuditTestCase
{
    /** seo_ai.intel.enabled as configured, before the tests switch it on. */
    protected mixed $configuredEnabled;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuredEnabled = config('seo_ai.intel.enabled');
        config()->set('seo_ai.intel.enabled', true);
        Carbon::setTestNow('2026-12-23 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function later(int $minutes = 10): void
    {
        Carbon::setTestNow(now()->addMinutes($minutes));
    }

    /**
     * An E1 issue row (without run id).
     *
     * @param  array<string, mixed>|null  $details
     * @return array<string, mixed>
     */
    protected function issue(string $code, string $severity, string $subjectKey, string $subjectType = 'url', string $group = SeoAuditIssue::GROUP_META, ?array $details = null, ?string $description = null): array
    {
        return [
            'check_group' => $group,
            'check_code' => $code,
            'severity' => $severity,
            'subject_type' => $subjectType,
            'subject_key' => $subjectKey,
            'description' => $description ?? "{$code} found.",
            'recommendation' => "Fix {$code}.",
            'details' => $details,
        ];
    }

    protected function robotsIssue(string $code, string $severity = SeoAuditIssue::CRITICAL): array
    {
        return $this->issue($code, $severity, route('robots'), 'url', SeoAuditIssue::GROUP_ROBOTS_SITEMAP);
    }

    /**
     * The summary E1 stores when a code reached max_issues_per_code.
     */
    protected function limitSummary(string $code, string $severity, int $notStored, string $group = SeoAuditIssue::GROUP_META): array
    {
        return $this->issue($code, $severity, $code, 'summary', $group, ['not_stored' => $notStored]);
    }

    /**
     * A finished E1 run with these issues, started now.
     *
     * @param  list<array<string, mixed>>  $issues
     */
    protected function auditRun(array $issues, string $status = SeoAuditRun::STATUS_COMPLETED, string $version = 'e1.1'): SeoAuditRun
    {
        $run = SeoAuditRun::create([
            'status' => $status,
            'algorithm_version' => $version,
            'started_at' => now(),
            'finished_at' => $status === SeoAuditRun::STATUS_RUNNING ? null : now(),
            'error' => $status === SeoAuditRun::STATUS_FAILED ? 'boom' : null,
        ]);
        foreach ($issues as $issue) {
            SeoAuditIssue::query()->insert(array_merge($issue, [
                'seo_audit_run_id' => $run->id,
                'details' => $issue['details'] === null ? null : json_encode($issue['details']),
                'created_at' => now(),
            ]));
        }

        return $run->fresh();
    }

    protected function analyze(SeoAuditRun $run): SeoIntelRun
    {
        return app(IntelAnalyzer::class)->run($run);
    }

    protected function move(SeoRecommendation $rec, string ...$statuses): SeoRecommendation
    {
        foreach ($statuses as $status) {
            $rec = RecommendationWorkflow::transition($rec->id, $status, 'Editor One');
        }

        return $rec;
    }

    protected function done(SeoRecommendation $rec): SeoRecommendation
    {
        return $this->move($rec, 'REVIEWED', 'APPROVED', 'DONE');
    }

    protected function rec(string $code, ?string $subjectKey = null, ?string $rule = null): SeoRecommendation
    {
        return SeoRecommendation::query()->where('check_code', $code)
            ->when($subjectKey !== null, fn ($q) => $q->where('subject_key', $subjectKey))
            ->when($rule !== null, fn ($q) => $q->where('rule_code', $rule))
            ->orderByDesc('id')->firstOrFail();
    }

    /**
     * Every row of the E1 tables, hashed.
     *
     * @return array<string, string>
     */
    protected function e1Fingerprint(): array
    {
        $out = [];
        foreach (['seo_audit_runs', 'seo_audit_issues'] as $table) {
            $rows = DB::table($table)->orderBy('id')->get();
            $out[$table] = $rows->count().':'.hash('sha256', (string) json_encode($rows));
        }

        return $out;
    }

    /**
     * @return array<string, int>
     */
    protected function intelCounts(): array
    {
        return [
            'runs' => DB::table('seo_intel_runs')->count(),
            'recommendations' => DB::table('seo_recommendations')->count(),
            'events' => DB::table('seo_recommendation_events')->count(),
        ];
    }
}
