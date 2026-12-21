<?php

namespace Tests\Feature\E2;

use App\Models\SeoAuditIssue as I;
use App\Models\SeoIntelRun;
use App\Models\SeoRecommendation as R;
use App\Models\SeoRecommendationEvent as E;

/**
 * Stage E2.1: what happens after DONE — a problem that comes back is a
 * regression (P1); a problem that is gone is a verified fix only for a
 * reviewed global code under every condition, and NOT_VERIFIED otherwise.
 */
class IntelVerificationTest extends IntelTestCase
{
    public function test_a_problem_reported_again_after_done_is_a_p1_regression(): void
    {
        $page = $this->issue('description_missing', I::WARNING, 'http://localhost/a');
        $this->analyze($this->auditRun([$page]));
        $done = $this->done($this->rec('description_missing'));

        $this->later();
        $run = $this->auditRun([$page]);
        $intel = $this->analyze($run);

        $this->assertSame([1, 1], [$intel->created_count, $intel->regression_count]);
        $done = $done->fresh();
        $this->assertSame([R::STATUS_DONE, R::VERIFICATION_FAILED, $run->id], [$done->status, $done->verification, $done->verified_audit_run_id]);
        $regression = $this->rec('description_missing', rule: R::RULE_REGRESSION);
        $this->assertSame([R::PRIORITY_P1, R::STATUS_NEW, $done->id], [$regression->priority, $regression->status, $regression->previous_recommendation_id]);
        $this->assertSame($done->id, $regression->evidence['previous_recommendation_id']);
        $this->assertStringContainsString("after recommendation #{$done->id} was marked DONE", $regression->problem);
        $this->assertNotSame($done->dedupe_key, $regression->dedupe_key);
        $this->assertSame($done->issue_key, $regression->issue_key);

        // Seen again later: no second regression, no second recommendation.
        $this->later();
        $this->analyze($this->auditRun([$page]));
        $this->assertSame(2, R::query()->count());
        $this->assertSame(1, E::query()->where('recommendation_id', $regression->id)->where('event', E::SEEN)->count());

        // The regression, once DONE and reported again, gives one more.
        $this->done($regression->fresh());
        $this->later();
        $this->analyze($this->auditRun([$page]));
        $this->assertSame(2, R::query()->where('rule_code', R::RULE_REGRESSION)->count());
        $this->assertSame($regression->id, $this->rec('description_missing', rule: R::RULE_REGRESSION)->previous_recommendation_id);
    }

    public function test_a_run_that_did_not_start_after_done_says_nothing_about_the_fix(): void
    {
        $page = $this->issue('description_missing', I::WARNING, 'http://localhost/a');
        $this->analyze($this->auditRun([$page]));
        $this->later();
        $run = $this->auditRun([$page]);   // audited before the decision below
        $this->later();
        $done = $this->done($this->rec('description_missing'));

        $intel = $this->analyze($run);

        $this->assertSame(0, $intel->created_count);
        $this->assertSame(1, $intel->not_verified['audit_not_after_done']['count']);
        $this->assertNull($done->fresh()->verification);
    }

    public function test_a_page_finding_that_is_gone_is_never_a_verified_fix(): void
    {
        $this->analyze($this->auditRun([$this->issue('title_missing', I::CRITICAL, 'http://localhost/a')]));
        $done = $this->done($this->rec('title_missing'));

        $this->later();
        $intel = $this->analyze($this->auditRun([]));

        $done = $done->fresh();
        $this->assertSame([R::VERIFICATION_NOT_VERIFIED, null], [$done->verification, $done->verified_audit_run_id]);
        $this->assertSame(0, $intel->verified_count);
        $this->assertSame(1, $intel->not_verified['fix_not_verified:page_level_requires_e1_2']['count']);

        // Still not verified in the next run; the event is not repeated.
        $this->later();
        $this->analyze($this->auditRun([]));
        $this->assertSame(1, E::query()->where('recommendation_id', $done->id)->where('event', E::VERIFICATION)->count());
        $this->assertSame(R::VERIFICATION_NOT_VERIFIED, $done->fresh()->verification);
    }

    public function test_a_reviewed_global_code_that_is_gone_is_a_verified_fix(): void
    {
        $this->analyze($this->auditRun([$this->robotsIssue('robots_unavailable')]));
        $done = $this->done($this->rec('robots_unavailable'));

        $this->later();
        $run = $this->auditRun([$this->issue('title_missing', I::CRITICAL, 'http://localhost/a')]);
        $intel = $this->analyze($run);

        $done = $done->fresh();
        $this->assertSame([R::VERIFICATION_CONFIRMED, $run->id], [$done->verification, $done->verified_audit_run_id]);
        $this->assertSame(1, $intel->verified_count);
        $event = E::query()->where('recommendation_id', $done->id)->where('event', E::VERIFICATION)->sole();
        $this->assertSame(['confirmed', 'global_check_passed'], [$event->note, $event->meta['reason']]);

        // A confirmed fix is final; if the problem comes back it is a regression.
        $this->later();
        $this->analyze($this->auditRun([$this->robotsIssue('robots_unavailable')]));
        $this->assertSame(R::VERIFICATION_FAILED, $done->fresh()->verification);
        $this->assertSame(1, R::query()->where('rule_code', R::RULE_REGRESSION)->count());
    }

    public function test_a_global_code_is_not_verified_when_its_check_stopped_early(): void
    {
        $this->analyze($this->auditRun([$this->robotsIssue('robots_blocks_site')]));
        $done = $this->done($this->rec('robots_blocks_site'));

        $this->later();
        $intel = $this->analyze($this->auditRun([$this->robotsIssue('robots_unavailable')]));

        $this->assertSame(R::VERIFICATION_NOT_VERIFIED, $done->fresh()->verification);
        $this->assertSame(1, $intel->not_verified['fix_not_verified:check_did_not_complete:robots_unavailable']['count']);
    }

    public function test_a_global_code_is_not_verified_across_versions_or_beyond_the_limit_or_for_another_subject(): void
    {
        config()->set('seo_ai.intel.compatible_audit_versions', ['e1.1', 'e1.1-test']);

        // Different E1 version.
        $this->analyze($this->auditRun([$this->robotsIssue('robots_content_type', I::WARNING)]));
        $a = $this->done($this->rec('robots_content_type'));
        $this->later();
        $intel = $this->analyze($this->auditRun([], version: 'e1.1-test'));
        $this->assertSame(R::VERIFICATION_NOT_VERIFIED, $a->fresh()->verification);
        $this->assertArrayHasKey('fix_not_verified:version_mismatch', $intel->not_verified);

        // Storage limit reached for the code.
        $this->later();
        $this->analyze($this->auditRun([$this->robotsIssue('robots_sitemap_missing', I::WARNING)], version: 'e1.1-test'));
        $b = $this->done($this->rec('robots_sitemap_missing'));
        $this->later();
        $intel = $this->analyze($this->auditRun([$this->limitSummary('robots_sitemap_missing', I::WARNING, 5, I::GROUP_ROBOTS_SITEMAP)], version: 'e1.1-test'));
        $this->assertSame(R::VERIFICATION_NOT_VERIFIED, $b->fresh()->verification);
        $this->assertArrayHasKey('fix_not_verified:limit_reached', $intel->not_verified);

        // A whitelisted code on a subject that is not robots.txt.
        $this->later();
        $this->analyze($this->auditRun([$this->issue('robots_unavailable', I::CRITICAL, 'http://localhost/other.txt', 'url', I::GROUP_ROBOTS_SITEMAP)], version: 'e1.1-test'));
        $c = $this->done($this->rec('robots_unavailable'));
        $this->later();
        $intel = $this->analyze($this->auditRun([], version: 'e1.1-test'));
        $this->assertSame(R::VERIFICATION_NOT_VERIFIED, $c->fresh()->verification);
        $this->assertArrayHasKey('fix_not_verified:subject_not_the_checked_resource', $intel->not_verified);

        // A global code that is not on the white list.
        $this->later();
        $this->analyze($this->auditRun([$this->issue('site_wide_problem', I::CRITICAL, 'x', 'summary', I::GROUP_INDEXING)], version: 'e1.1-test'));
        $d = $this->done($this->rec('site_wide_problem'));
        $this->later();
        $intel = $this->analyze($this->auditRun([], version: 'e1.1-test'));
        $this->assertSame(R::VERIFICATION_NOT_VERIFIED, $d->fresh()->verification);
        $this->assertArrayHasKey('fix_not_verified:global_code_not_whitelisted', $intel->not_verified);

        // Not verified for good: a (version), c (subject), d (not whitelisted).
        foreach ([$a, $c, $d] as $rec) {
            $this->assertSame(R::VERIFICATION_NOT_VERIFIED, $rec->fresh()->verification);
        }
        // b was only blocked by the limit in one run: a later complete run of the same version verifies it.
        $this->assertSame(R::VERIFICATION_CONFIRMED, $b->fresh()->verification);
        $this->assertSame(1, R::query()->where('verification', R::VERIFICATION_CONFIRMED)->count());
    }

    public function test_a_problem_back_after_done_with_another_severity_is_a_p1_regression(): void
    {
        $this->analyze($this->auditRun([$this->issue('sitemap_empty_listing', I::CRITICAL, 'http://localhost/categories/soups')]));
        $done = $this->done($this->rec('sitemap_empty_listing'));

        $this->later();
        $intel = $this->analyze($this->auditRun([$this->issue('sitemap_empty_listing', I::WARNING, 'http://localhost/categories/soups')]));

        $this->assertSame(1, $intel->regression_count);
        $this->assertSame(R::VERIFICATION_FAILED, $done->fresh()->verification);
        $regression = $this->rec('sitemap_empty_listing', rule: R::RULE_REGRESSION);
        $this->assertSame([R::PRIORITY_P1, I::WARNING, $done->id], [$regression->priority, $regression->severity, $regression->previous_recommendation_id]);
        $this->assertSame(0, R::query()->where('rule_code', R::RULE_WARNING)->count());
        $event = E::query()->where('recommendation_id', $done->id)->where('event', E::VERIFICATION)->sole();
        $this->assertSame('reported_again_with_severity_warning', $event->meta['reason']);
    }

    public function test_an_older_open_recommendation_does_not_hide_a_newer_done_one(): void
    {
        $url = 'http://localhost/categories/soups';
        $this->analyze($this->auditRun([$this->issue('sitemap_empty_listing', I::WARNING, $url)]));
        $warning = $this->rec('sitemap_empty_listing', rule: R::RULE_WARNING);

        $this->later();
        $this->analyze($this->auditRun([$this->issue('sitemap_empty_listing', I::CRITICAL, $url)]));
        $critical = $this->done($this->rec('sitemap_empty_listing', rule: R::RULE_CRITICAL));

        $this->later();
        $run = $this->auditRun([$this->issue('sitemap_empty_listing', I::WARNING, $url)]);
        $intel = $this->analyze($run);

        $this->assertSame(1, $intel->regression_count);
        $this->assertSame(R::VERIFICATION_FAILED, $critical->fresh()->verification);
        $regression = $this->rec('sitemap_empty_listing', rule: R::RULE_REGRESSION);
        $this->assertSame($critical->id, $regression->previous_recommendation_id);
        $this->assertSame(R::STATUS_NEW, $warning->fresh()->status);
        $this->assertSame($run->id, $warning->fresh()->last_seen_audit_run_id);
        $this->assertSame(1, E::query()->where('recommendation_id', $critical->id)->where('event', E::VERIFICATION)->count());
    }

    public function test_a_second_regression_is_not_opened_while_one_with_the_same_key_is_open(): void
    {
        $url = 'http://localhost/categories/soups';
        $this->analyze($this->auditRun([$this->issue('sitemap_empty_listing', I::CRITICAL, $url)]));
        $first = $this->done($this->rec('sitemap_empty_listing', rule: R::RULE_CRITICAL));

        $this->later();
        $this->analyze($this->auditRun([$this->issue('sitemap_empty_listing', I::WARNING, $url)]));
        $regression = $this->rec('sitemap_empty_listing', rule: R::RULE_REGRESSION);
        $this->assertSame($first->id, $regression->previous_recommendation_id);

        $this->later();
        $this->analyze($this->auditRun([$this->issue('sitemap_empty_listing', I::CRITICAL, $url)]));
        $second = $this->done($this->rec('sitemap_empty_listing', rule: R::RULE_CRITICAL));
        $this->assertNotSame($first->id, $second->id);

        $this->later();
        $run = $this->auditRun([$this->issue('sitemap_empty_listing', I::WARNING, $url)]);
        $intel = $this->analyze($run);

        $this->assertSame(SeoIntelRun::STATUS_COMPLETED, $intel->status);
        $this->assertSame(0, $intel->created_count);
        $this->assertSame(1, $intel->skipped_count);
        $this->assertSame(1, R::query()->where('rule_code', R::RULE_REGRESSION)->count());
        $this->assertSame($run->id, $regression->fresh()->last_seen_audit_run_id);
        $this->assertSame(R::VERIFICATION_FAILED, $second->fresh()->verification);
        $event = E::query()->where('recommendation_id', $second->id)->where('event', E::VERIFICATION)->sole();
        $this->assertSame($regression->id, $event->meta['tracked_by_open_recommendation_id']);
        $this->assertSame(1, R::query()->whereNotNull('open_key')->count());
    }

    public function test_a_rejected_regression_does_not_hide_an_older_open_recommendation(): void
    {
        $url = 'http://localhost/categories/soups';
        $this->analyze($this->auditRun([$this->issue('sitemap_empty_listing', I::WARNING, $url)]));
        $warning = $this->rec('sitemap_empty_listing', rule: R::RULE_WARNING);

        $this->later();
        $this->analyze($this->auditRun([$this->issue('sitemap_empty_listing', I::CRITICAL, $url)]));
        $this->done($this->rec('sitemap_empty_listing', rule: R::RULE_CRITICAL));

        $this->later();
        $this->analyze($this->auditRun([$this->issue('sitemap_empty_listing', I::WARNING, $url)]));
        $regression = $this->move($this->rec('sitemap_empty_listing', rule: R::RULE_REGRESSION), 'REJECTED');

        foreach ([['changed' => 1], null] as $details) { // new evidence, then the same evidence again
            $this->later();
            $run = $this->auditRun([$this->issue('sitemap_empty_listing', I::WARNING, $url, details: $details)]);
            $intel = $this->analyze($run);

            $this->assertSame(SeoIntelRun::STATUS_COMPLETED, $intel->status);
            $this->assertSame(0, $intel->created_count);
            $this->assertSame($run->id, $warning->fresh()->last_seen_audit_run_id);
        }
        $this->assertSame(R::STATUS_NEW, $warning->fresh()->status);
        $this->assertSame(R::STATUS_REJECTED, $regression->fresh()->status);
        $this->assertSame(1, R::query()->whereNotNull('open_key')->count());
        $this->assertSame(1, R::query()->where('rule_code', R::RULE_WARNING)->count());
    }

    public function test_two_severities_at_one_place_fail_a_done_recommendation_once(): void
    {
        $url = 'http://localhost/categories/soups';
        $this->analyze($this->auditRun([$this->issue('sitemap_empty_listing', I::CRITICAL, $url)]));
        $done = $this->done($this->rec('sitemap_empty_listing'));

        $this->later();
        $this->analyze($this->auditRun([
            $this->issue('sitemap_empty_listing', I::CRITICAL, $url),
            $this->issue('sitemap_empty_listing', I::WARNING, $url),
        ]));

        $this->assertSame(R::VERIFICATION_FAILED, $done->fresh()->verification);
        $this->assertSame(1, E::query()->where('recommendation_id', $done->id)->where('event', E::VERIFICATION)->count());
    }

    public function test_a_problem_only_reported_as_info_after_done_is_not_a_verified_fix(): void
    {
        $this->analyze($this->auditRun([$this->robotsIssue('robots_content_type', I::WARNING)]));
        $done = $this->done($this->rec('robots_content_type'));

        $this->later();
        $intel = $this->analyze($this->auditRun([$this->robotsIssue('robots_content_type', I::INFO)]));

        $this->assertSame(R::VERIFICATION_NOT_VERIFIED, $done->fresh()->verification);
        $this->assertArrayHasKey('fix_not_verified:reported_with_other_severity', $intel->not_verified);
        $this->assertSame(1, R::query()->count());
    }

    public function test_a_global_code_reported_for_another_subject_is_not_a_verified_fix(): void
    {
        $this->analyze($this->auditRun([$this->robotsIssue('robots_unavailable')]));
        $done = $this->done($this->rec('robots_unavailable'));

        $this->later();
        $intel = $this->analyze($this->auditRun([$this->issue('robots_unavailable', I::CRITICAL, 'http://other.example/robots.txt', 'url', I::GROUP_ROBOTS_SITEMAP)]));

        $this->assertSame(R::VERIFICATION_NOT_VERIFIED, $done->fresh()->verification);
        $this->assertArrayHasKey('fix_not_verified:code_reported_for_another_subject', $intel->not_verified);
    }

    public function test_an_absent_finding_in_a_run_that_did_not_start_after_done_is_not_verified(): void
    {
        $this->analyze($this->auditRun([$this->robotsIssue('robots_unavailable')]));
        $this->later();
        $run = $this->auditRun([]);          // audited before the decision below
        $this->later();
        $done = $this->done($this->rec('robots_unavailable'));

        $intel = $this->analyze($run);

        $this->assertNull($done->fresh()->verification);
        $this->assertSame(1, $intel->not_verified['fix_not_verified:audit_not_after_done']['count']);
        $this->assertSame(0, $intel->verified_count);
    }

    public function test_a_rejected_recommendation_comes_back_only_with_new_evidence(): void
    {
        $page = $this->issue('description_missing', I::WARNING, 'http://localhost/a');
        $this->analyze($this->auditRun([$page]));
        $this->move($this->rec('description_missing'), 'REJECTED');

        $this->later();
        $intel = $this->analyze($this->auditRun([$page]));
        $this->assertSame([0, 1], [$intel->created_count, $intel->skipped_count]);

        $this->later();
        $changed = $this->issue('description_missing', I::WARNING, 'http://localhost/a', description: 'Now also empty on the second visit.');
        $intel = $this->analyze($this->auditRun([$changed]));
        $this->assertSame(1, $intel->created_count);
        $this->assertSame([R::STATUS_REJECTED, R::STATUS_NEW], R::query()->orderBy('id')->pluck('status')->all());
    }
}
