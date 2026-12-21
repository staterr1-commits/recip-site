<?php

namespace App\Seo\Intel;

use App\Models\SeoAuditIssue;
use App\Models\SeoAuditRun;
use App\Models\SeoIntelRun;
use App\Models\SeoRecommendation as R;
use App\Models\SeoRecommendationEvent as E;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Stage E2.1 — turns the findings of one completed E1 run into
 * recommendations, with three rules: critical → P1, warning → P2, and a
 * problem that comes back after DONE → P1 (regression). It also verifies the
 * fixes of DONE recommendations, fail-closed (FixVerifier).
 *
 * It never renders a page or repeats an E1 check: it reads seo_audit_* only.
 * It writes only to its three tables, under IntelWriteGuard, and nothing at
 * all in a dry run. It never approves or applies a recommendation.
 */
final class IntelAnalyzer
{
    public const RULE_VERSION = 'e2.1';

    public function __construct(private readonly Application $app) {}

    public static function enabled(): bool
    {
        return config('seo_ai.intel.enabled') === true;
    }

    /**
     * The E1 run analysed by default: the latest completed one.
     */
    public static function latestAuditRun(): ?SeoAuditRun
    {
        return SeoAuditRun::query()->where('status', SeoAuditRun::STATUS_COMPLETED)->orderByDesc('id')->first();
    }

    /**
     * Why this run may not be analysed now, or null.
     */
    public static function refusal(?SeoAuditRun $run): ?string
    {
        $reason = AuditRunView::unusable($run);
        if ($reason !== null) {
            return $reason;
        }
        $last = SeoIntelRun::query()->where('status', SeoIntelRun::STATUS_COMPLETED)->max('audit_run_id');
        if ($last !== null && (int) $last > (int) $run->id) {
            return "audit run #{$run->id} is older than audit run #{$last}, which was already analysed";
        }

        return null;
    }

    /**
     * Plans the analysis of one run without writing anything.
     */
    public function plan(SeoAuditRun $run): IntelPlan
    {
        $this->ensureEnabled();

        return $this->guarded(fn () => $this->buildPlan($run), readOnly: true);
    }

    /**
     * Analyses one run and stores the result.
     */
    public function run(SeoAuditRun $run): SeoIntelRun
    {
        $this->ensureEnabled();

        return $this->guarded(function () use ($run) {
            $plan = $this->buildPlan($run);
            $intel = SeoIntelRun::create([
                'status' => SeoIntelRun::STATUS_RUNNING,
                'algorithm_version' => (string) config('seo_ai.intel.algorithm_version', self::RULE_VERSION),
                'source_channel' => R::CHANNEL_SEO_AUDIT,
                'audit_run_id' => $run->id,
                'started_at' => now(),
            ]);
            try {
                DB::transaction(fn () => $this->apply($plan, $intel));
            } catch (Throwable $e) {
                $this->markFailed($intel, $e);

                throw $e;
            }

            return $intel->fresh();
        }, readOnly: false);
    }

    private function ensureEnabled(): void
    {
        if (! self::enabled()) {
            throw new RuntimeException('SEO intelligence is disabled (seo_ai.intel.enabled is false).');
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function guarded(callable $callback, bool $readOnly)
    {
        IntelWriteGuard::watch(DB::connection());
        $http = $this->app->make(HttpFactory::class);
        $strayWasPrevented = $http->preventingStrayRequests();
        $http->preventStrayRequests();
        try {
            return IntelWriteGuard::run($callback, $readOnly);
        } finally {
            $http->preventStrayRequests($strayWasPrevented);
        }
    }

    private function buildPlan(SeoAuditRun $run): IntelPlan
    {
        $reason = self::refusal($run);
        if ($reason !== null) {
            throw new RuntimeException($reason);
        }
        $view = AuditRunView::load($run);
        $plan = new IntelPlan($view, (int) config('seo_ai.intel.max_examples', 20));

        foreach ($view->e1NotVerified as $code => $count) {
            $plan->notVerified('e1_not_verified', "{$code} ({$count})");
        }
        foreach ($view->limited as $code => $count) {
            $plan->notVerified('limit_reached', "{$code}: {$count} findings counted by E1 but not stored; no recommendation for them");
        }

        $sameKey = $this->latestByIssueKey(array_keys($view->findings));
        $byPlace = $this->latestByPlace(array_values(array_unique(array_map(fn (Finding $f) => $f->code, $view->findings))));
        foreach ($view->findings as $key => $finding) {
            $this->planFinding($plan, $finding, $sameKey[$key] ?? null, $byPlace[$finding->place()] ?? null);
        }
        $this->planVerifications($plan, $view);

        return $plan;
    }

    /**
     * @param  R|null  $sameKey  newest recommendation for this exact problem (same severity)
     * @param  R|null  $lastAtPlace  newest recommendation for this check and subject, any severity
     */
    private function planFinding(IntelPlan $plan, Finding $finding, ?R $sameKey, ?R $lastAtPlace): void
    {
        $base = $finding->severity === SeoAuditIssue::CRITICAL ? R::RULE_CRITICAL : R::RULE_WARNING;

        if ($sameKey !== null && $sameKey->isOpen() && $plan->view->id() > $sameKey->last_seen_audit_run_id) {
            $plan->seen($sameKey, $finding);
        }

        // The problem is reported again after DONE, with the same or another severity.
        // Checked before the open recommendation of the same severity: the newest
        // recommendation at the place is DONE, so an older open one must not hide it.
        if ($lastAtPlace !== null && $lastAtPlace->status === R::STATUS_DONE) {
            if (! $this->startedAfterDone($plan->view, $lastAtPlace)) {
                $plan->notVerified('audit_not_after_done', "#{$lastAtPlace->id}: audit run #{$plan->view->id()} did not start after DONE");

                return;
            }
            // An open regression with the same key already tracks this problem: never a second one.
            $open = R::query()->where('open_key', self::dedupeKey($finding, R::RULE_REGRESSION))->first();
            if ($lastAtPlace->verification !== R::VERIFICATION_FAILED) {
                $plan->verify($lastAtPlace, R::VERIFICATION_FAILED, $lastAtPlace->severity === $finding->severity ? 'reported_again' : 'reported_again_with_severity_'.$finding->severity,
                    $open !== null ? ['tracked_by_open_recommendation_id' => $open->id] : []);
            }
            if ($open !== null) {
                $this->seenIfHidden($plan, $finding, $open, $sameKey);
                $plan->skip('regression_already_open');

                return;
            }
            $plan->create($finding, R::RULE_REGRESSION, $lastAtPlace);

            return;
        }

        if ($sameKey !== null && $sameKey->isOpen()) {
            return;
        }
        // A newer closed recommendation with the same issue key can hide an older open one
        // that holds the key this finding would get: never a second open recommendation.
        $open = R::query()->where('open_key', self::dedupeKey($finding, $base))->first();
        if ($open !== null) {
            $this->seenIfHidden($plan, $finding, $open, $sameKey);
            $plan->skip('already_open');

            return;
        }
        if ($sameKey !== null && $sameKey->status === R::STATUS_REJECTED && $sameKey->evidence_hash === $finding->evidenceHash()) {
            $plan->skip('rejected_unchanged');

            return;
        }
        $plan->create($finding, $base);
    }

    /**
     * Marks an open recommendation that was not the newest for its issue key as seen.
     */
    private function seenIfHidden(IntelPlan $plan, Finding $finding, R $open, ?R $sameKey): void
    {
        if ($open->id !== $sameKey?->id && $plan->view->id() > $open->last_seen_audit_run_id) {
            $plan->seen($open, $finding);
        }
    }

    /**
     * DONE recommendations whose problem the run no longer reports as
     * critical or warning.
     */
    private function planVerifications(IntelPlan $plan, AuditRunView $view): void
    {
        $candidates = R::query()
            ->where('status', R::STATUS_DONE)
            ->where('source_channel', R::CHANNEL_SEO_AUDIT)
            ->where(fn ($q) => $q->whereNull('verification')->orWhere('verification', R::VERIFICATION_NOT_VERIFIED))
            ->orderBy('id')
            ->get();
        if ($candidates->isEmpty()) {
            return;
        }
        $latest = $this->latestByPlace($candidates->pluck('check_code')->unique()->values()->all());
        $reported = [];
        foreach ($view->findings as $finding) {
            $reported[$finding->place()] = true;
        }
        $versions = SeoAuditRun::query()->whereIn('id', $candidates->pluck('last_seen_audit_run_id')->unique()->all())->pluck('algorithm_version', 'id');

        foreach ($candidates as $rec) {
            $place = Finding::placeOf($rec->check_group, $rec->check_code, $rec->subject_type, $rec->subject_key);
            if (($latest[$place] ?? null)?->id !== $rec->id || isset($reported[$place])) {
                continue; // a newer recommendation exists, or the problem is reported (regression, above)
            }
            if (! $this->startedAfterDone($view, $rec)) {
                $plan->notVerified('fix_not_verified:audit_not_after_done', "#{$rec->id} {$rec->check_code} {$rec->subject_key}");

                continue;
            }
            $result = FixVerifier::absence($rec->check_group, $rec->check_code, $rec->subject_type, $rec->subject_key,
                (string) ($versions[$rec->last_seen_audit_run_id] ?? ''), $view);
            if ($result['verified']) {
                $plan->verify($rec, R::VERIFICATION_CONFIRMED, $result['reason']);
            } else {
                $plan->notVerified('fix_not_verified:'.$result['reason'], "#{$rec->id} {$rec->check_code} {$rec->subject_key}");
                if ($rec->verification !== R::VERIFICATION_NOT_VERIFIED) {
                    $plan->verify($rec, R::VERIFICATION_NOT_VERIFIED, $result['reason']);
                }
            }
        }
    }

    private function startedAfterDone(AuditRunView $view, R $rec): bool
    {
        return $rec->done_at !== null && $view->run->started_at !== null && $view->run->started_at->greaterThan($rec->done_at);
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, R> the newest recommendation per issue key
     */
    private function latestByIssueKey(array $keys): array
    {
        $latest = [];
        foreach (array_chunk($keys, 500) as $chunk) {
            foreach (R::query()->whereIn('issue_key', $chunk)->orderBy('id')->get() as $rec) {
                $latest[$rec->issue_key] = $rec;
            }
        }

        return $latest;
    }

    /**
     * @param  list<string>  $codes
     * @return array<string, R> the newest recommendation per place (check and subject, any severity)
     */
    private function latestByPlace(array $codes): array
    {
        $latest = [];
        foreach (array_chunk($codes, 500) as $chunk) {
            foreach (R::query()->whereIn('check_code', $chunk)->orderBy('id')->get() as $rec) {
                $latest[Finding::placeOf($rec->check_group, $rec->check_code, $rec->subject_type, $rec->subject_key)] = $rec;
            }
        }

        return $latest;
    }

    private function apply(IntelPlan $plan, SeoIntelRun $intel): void
    {
        $view = $plan->view;
        $now = now();
        // Checked again inside the transaction: another analysis may have finished meanwhile.
        $reason = self::refusal($view->run);
        if ($reason !== null) {
            throw new RuntimeException($reason);
        }

        foreach ($plan->verifications as [$rec, $result, $reason, $meta]) {
            $rec->verification = $result;
            if ($result !== R::VERIFICATION_NOT_VERIFIED) {
                $rec->verified_audit_run_id = $view->id();
            }
            $rec->save();
            E::create(['recommendation_id' => $rec->id, 'event' => E::VERIFICATION, 'actor' => 'system',
                'audit_run_id' => $view->id(), 'intel_run_id' => $intel->id, 'note' => $result, 'meta' => ['reason' => $reason] + $meta]);
        }

        $seen = 0;
        foreach ($plan->seen as [$rec, $finding]) {
            $rec = R::query()->lockForUpdate()->find($rec->id);
            if ($rec === null || ! $rec->isOpen() || $view->id() <= $rec->last_seen_audit_run_id) {
                continue; // closed since the plan was built, or would move backwards
            }
            $seen++;
            $rec->last_seen_audit_run_id = $view->id();
            $rec->save();
            E::create(['recommendation_id' => $rec->id, 'event' => E::SEEN, 'actor' => 'system',
                'audit_run_id' => $view->id(), 'intel_run_id' => $intel->id, 'meta' => ['issue_ids' => $finding->issueIds]]);
        }

        foreach ($plan->creations as [$finding, $rule, $previous]) {
            $rec = R::create($this->attributes($finding, $rule, $previous, $view, $intel) + ['status' => R::STATUS_NEW]);
            E::create(['recommendation_id' => $rec->id, 'event' => E::CREATED, 'to_status' => R::STATUS_NEW, 'actor' => 'system',
                'audit_run_id' => $view->id(), 'intel_run_id' => $intel->id, 'meta' => ['rule' => $rule]]);
        }

        $intel->update([
            'status' => SeoIntelRun::STATUS_COMPLETED,
            'finished_at' => $now,
            'created_count' => count($plan->creations),
            'seen_count' => $seen,
            'regression_count' => $plan->regressionCount(),
            'verified_count' => $plan->confirmedCount(),
            'skipped_count' => array_sum($plan->skipped),
            'not_verified' => $plan->notVerifiedSummary(),
        ]);
    }

    private static function dedupeKey(Finding $f, string $rule): string
    {
        return hash('sha256', implode("\x1F", [$rule, $f->group, $f->code, $f->severity, $f->subjectType, $f->subjectKey]));
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(Finding $f, string $rule, ?R $previous, AuditRunView $view, SeoIntelRun $intel): array
    {
        $priority = $rule === R::RULE_WARNING ? R::PRIORITY_P2 : R::PRIORITY_P1;
        $dedupe = self::dedupeKey($f, $rule);
        $subject = $f->subjectType === R::SUBJECT_CHECK_CODE ? 'the whole site' : $f->subjectKey;
        $description = $f->entries[0]['description'];
        $advice = $f->entries[0]['recommendation'];

        if ($rule === R::RULE_REGRESSION) {
            $problem = "Regression: E1 reports {$f->code} ({$f->severity}) for {$subject} again after recommendation #{$previous?->id} was marked DONE. E1: {$description}";
            $action = "Find out why the fix did not hold, then fix it again. E1 suggests: {$advice}";
        } else {
            $problem = "E1 {$f->severity}: {$f->code} for {$subject}. {$description}";
            $action = "Review and decide; nothing is changed automatically. E1 suggests: {$advice}";
        }

        return [
            'source_channel' => R::CHANNEL_SEO_AUDIT,
            'rule_code' => $rule,
            'rule_version' => self::RULE_VERSION,
            'priority' => $priority,
            'confidence' => R::CONFIDENCE_CONFIRMED,
            'check_group' => $f->group,
            'check_code' => $f->code,
            'severity' => $f->severity,
            'subject_type' => $f->subjectType,
            'subject_key' => $f->subjectKey,
            'issue_key' => $f->key(),
            'dedupe_key' => $dedupe,
            'open_key' => $dedupe,
            'evidence' => [
                'source_channel' => R::CHANNEL_SEO_AUDIT,
                'source' => [
                    'table' => 'seo_audit_issues',
                    'audit_run_id' => $view->id(),
                    'issue_ids' => $f->issueIds,
                    'algorithm_version' => $view->version(),
                    'audit_finished_at' => $view->run->finished_at?->toIso8601String(),
                ],
                'finding' => [
                    'check_group' => $f->group,
                    'check_code' => $f->code,
                    'severity' => $f->severity,
                    'subject_type' => $f->subjectType,
                    'subject_key' => $f->subjectKey,
                    'entries' => $f->entries,
                ],
                'limit_reached' => $view->isLimited($f->group, $f->code),
                'previous_recommendation_id' => $previous?->id,
            ],
            'evidence_hash' => $f->evidenceHash(),
            'problem' => mb_substr($problem, 0, 4000),
            'proposed_action' => mb_substr($action, 0, 4000),
            'first_audit_run_id' => $view->id(),
            'last_seen_audit_run_id' => $view->id(),
            'intel_run_id' => $intel->id,
            'previous_recommendation_id' => $previous?->id,
        ];
    }

    private function markFailed(SeoIntelRun $intel, Throwable $e): void
    {
        try {
            $intel->update(['status' => SeoIntelRun::STATUS_FAILED, 'finished_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 2000)]);
        } catch (Throwable) {
            // The run stays "running"; the command reports the original error.
        }
    }
}
