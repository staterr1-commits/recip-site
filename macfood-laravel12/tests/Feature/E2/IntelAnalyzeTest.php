<?php

namespace Tests\Feature\E2;

use App\Models\SeoAuditIssue as I;
use App\Models\SeoAuditRun;
use App\Models\SeoIntelRun;
use App\Models\SeoRecommendation as R;
use App\Models\SeoRecommendationEvent as E;
use App\Seo\Intel\Finding;
use App\Seo\Intel\IntelAnalyzer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Stage E2.1: recommendations from E1 findings — rules, granularity,
 * evidence, deduplication, NOT_VERIFIED and the runs that may be analysed.
 */
class IntelAnalyzeTest extends IntelTestCase
{
    public function test_the_module_is_off_by_default(): void
    {
        $this->assertFalse($this->configuredEnabled);
        config()->set('seo_ai.intel.enabled', false);
        $run = $this->auditRun([$this->issue('title_missing', I::CRITICAL, 'http://localhost/a')]);

        foreach ([['seo:intel:analyze', []], ['seo:intel:compare', ['from' => 1, 'to' => 2]], ['seo:recommendations', []], ['seo:recommendations:transition', ['id' => 1, 'status' => 'REVIEWED', '--by' => 'x']]] as [$command, $args]) {
            $this->artisan($command, $args)->expectsOutputToContain('SEO intelligence is disabled')->assertFailed();
        }
        $this->expectException(RuntimeException::class);
        app(IntelAnalyzer::class)->run($run);
    }

    public function test_critical_gives_p1_warning_gives_p2_and_nothing_else_becomes_a_recommendation(): void
    {
        $run = $this->auditRun([
            $this->issue('title_missing', I::CRITICAL, 'http://localhost/a'),
            $this->issue('description_missing', I::WARNING, 'http://localhost/a'),
            $this->issue('title_length', I::INFO, 'http://localhost/a'),
            $this->issue('html_not_parsed', I::NOT_VERIFIED, 'http://localhost/b', 'url', I::GROUP_INDEXING),
        ]);

        $intel = $this->analyze($run);

        $this->assertSame(SeoIntelRun::STATUS_COMPLETED, $intel->status);
        $this->assertSame(2, R::query()->count());
        $critical = $this->rec('title_missing');
        $this->assertSame([R::RULE_CRITICAL, R::PRIORITY_P1, R::STATUS_NEW, R::CONFIDENCE_CONFIRMED, R::CHANNEL_SEO_AUDIT],
            [$critical->rule_code, $critical->priority, $critical->status, $critical->confidence, $critical->source_channel]);
        $warning = $this->rec('description_missing');
        $this->assertSame([R::RULE_WARNING, R::PRIORITY_P2], [$warning->rule_code, $warning->priority]);
        $this->assertSame(2, $intel->created_count);
        $this->assertSame(1, $intel->not_verified['e1_not_verified']['count']);
        $this->assertStringContainsString('html_not_parsed', $intel->not_verified['e1_not_verified']['examples'][0]);
    }

    public function test_one_recommendation_per_subject_and_one_per_code_for_findings_without_subject(): void
    {
        $run = $this->auditRun([
            $this->issue('title_missing', I::CRITICAL, 'http://localhost/a'),
            $this->issue('title_missing', I::CRITICAL, 'http://localhost/b'),
            // Two issues of one code on one subject are one problem.
            $this->robotsIssue('robots_sitemap_not_local', I::WARNING),
            $this->robotsIssue('robots_sitemap_not_local', I::WARNING),
            // A finding that names no page or record (no such critical summary exists in e1.1; built here).
            $this->issue('site_wide_problem', I::CRITICAL, 'some_label', 'summary', I::GROUP_INDEXING),
            $this->issue('site_wide_problem', I::CRITICAL, 'other_label', 'summary', I::GROUP_INDEXING),
        ]);

        $this->analyze($run);

        $this->assertSame(2, R::query()->where('check_code', 'title_missing')->count());
        $notLocal = R::query()->where('check_code', 'robots_sitemap_not_local')->sole();
        $this->assertCount(2, $notLocal->evidence['source']['issue_ids']);
        $global = R::query()->where('check_code', 'site_wide_problem')->sole();
        $this->assertSame([R::SUBJECT_CHECK_CODE, 'site_wide_problem'], [$global->subject_type, $global->subject_key]);
        $this->assertStringContainsString('the whole site', $global->problem);
    }

    public function test_the_evidence_points_to_the_e1_rows_and_its_hash_ignores_run_and_row_ids(): void
    {
        $issue = $this->issue('title_missing', I::CRITICAL, 'http://localhost/a', details: ['url' => 'http://localhost/a', 'status' => 200]);
        $first = $this->auditRun([$issue]);
        $this->analyze($first);
        $rec = $this->rec('title_missing');

        $ids = I::query()->where('seo_audit_run_id', $first->id)->pluck('id')->all();
        $this->assertSame($ids, $rec->evidence['source']['issue_ids']);
        $this->assertSame([$first->id, 'seo_audit_issues', 'e1.1', R::CHANNEL_SEO_AUDIT],
            [$rec->evidence['source']['audit_run_id'], $rec->evidence['source']['table'], $rec->evidence['source']['algorithm_version'], $rec->evidence['source_channel']]);
        $this->assertSame('title_missing found.', $rec->evidence['finding']['entries'][0]['description']);
        $this->assertFalse($rec->evidence['limit_reached']);
        $this->assertSame(Finding::keyOf(I::GROUP_META, 'title_missing', I::CRITICAL, 'url', 'http://localhost/a'), $rec->issue_key);

        // The same problem in a later run: same hash, although row and run ids differ.
        $this->later();
        $second = $this->auditRun([$issue]);
        $this->analyze($second);
        $this->assertSame(1, R::query()->count());
        $fresh = $rec->fresh();
        $this->assertSame($rec->evidence, $fresh->evidence);
        $this->assertSame($rec->evidence_hash, $fresh->evidence_hash);
        $this->assertSame($first->id, $fresh->first_audit_run_id);
        $this->assertSame($second->id, $fresh->last_seen_audit_run_id);
    }

    public function test_an_open_recommendation_is_not_created_again_and_a_rerun_is_idempotent(): void
    {
        $run = $this->auditRun([$this->issue('title_missing', I::CRITICAL, 'http://localhost/a')]);
        $this->analyze($run);
        $this->analyze($run);
        $this->assertSame(1, R::query()->count());
        $this->assertSame(1, E::query()->count(), 'Analysing the same run again adds nothing.');

        $this->later();
        $next = $this->auditRun([$this->issue('title_missing', I::CRITICAL, 'http://localhost/a')]);
        $intel = $this->analyze($next);
        $this->assertSame([0, 1], [$intel->created_count, $intel->seen_count]);
        $this->assertSame([E::CREATED, E::SEEN], E::query()->orderBy('id')->pluck('event')->all());

        // The status stays as the person left it; the analysis never changes it.
        $this->move($this->rec('title_missing'), 'REVIEWED');
        $this->later();
        $this->analyze($this->auditRun([]));
        $this->assertSame(R::STATUS_REVIEWED, $this->rec('title_missing')->status);
    }

    public function test_the_database_refuses_a_second_open_recommendation_with_the_same_key(): void
    {
        $this->analyze($this->auditRun([$this->issue('title_missing', I::CRITICAL, 'http://localhost/a')]));
        $row = (array) DB::table('seo_recommendations')->first();
        unset($row['id']);

        $this->expectException(QueryException::class);
        DB::table('seo_recommendations')->insert($row);
    }

    public function test_codes_that_reached_the_storage_limit_are_not_verified_beyond_the_stored_examples(): void
    {
        $run = $this->auditRun([
            $this->issue('description_missing', I::WARNING, 'http://localhost/a'),
            $this->limitSummary('description_missing', I::WARNING, 37),
        ]);

        $intel = $this->analyze($run);

        $rec = R::query()->sole();
        $this->assertSame('http://localhost/a', $rec->subject_key);
        $this->assertTrue($rec->evidence['limit_reached']);
        $this->assertSame(1, $intel->not_verified['limit_reached']['count']);
        $this->assertStringContainsString('37 findings counted by E1 but not stored', $intel->not_verified['limit_reached']['examples'][0]);
    }

    public function test_only_completed_compatible_runs_are_analysed(): void
    {
        foreach ([SeoAuditRun::STATUS_FAILED, SeoAuditRun::STATUS_RUNNING] as $status) {
            $run = $this->auditRun([$this->issue('title_missing', I::CRITICAL, 'http://localhost/a')], $status);
            $this->artisan('seo:intel:analyze', ['--audit' => $run->id])->expectsOutputToContain('is not completed')->assertFailed();
        }
        $unknown = $this->auditRun([$this->issue('title_missing', I::CRITICAL, 'http://localhost/a')], version: 'e9.9');
        $this->artisan('seo:intel:analyze', ['--audit' => $unknown->id])->expectsOutputToContain('which E2 does not support')->assertFailed();
        $this->artisan('seo:intel:analyze', ['--audit' => 999])->expectsOutputToContain('audit run not found')->assertFailed();
        $this->assertSame(['runs' => 0, 'recommendations' => 0, 'events' => 0], $this->intelCounts());

        // A run older than one already analysed is refused.
        $old = $this->auditRun([$this->issue('title_missing', I::CRITICAL, 'http://localhost/a')]);
        $this->later();
        $new = $this->auditRun([]);
        $this->analyze($new);
        $this->artisan('seo:intel:analyze', ['--audit' => $old->id])->expectsOutputToContain('older than audit run')->assertFailed();
        $this->assertSame(0, R::query()->count());
    }

    public function test_the_latest_completed_run_is_the_default_and_a_dry_run_writes_nothing(): void
    {
        $this->auditRun([$this->issue('title_missing', I::CRITICAL, 'http://localhost/old')]);
        $this->later();
        $latest = $this->auditRun([
            $this->issue('title_missing', I::CRITICAL, 'http://localhost/a'),
            $this->issue('html_not_parsed', I::NOT_VERIFIED, 'http://localhost/b', 'url', I::GROUP_INDEXING),
        ]);
        $this->auditRun([], SeoAuditRun::STATUS_FAILED);
        $before = $this->e1Fingerprint();

        $this->artisan('seo:intel:analyze', ['--dry-run' => true])
            ->expectsOutputToContain("Analysis plan for audit run #{$latest->id}")
            ->expectsOutputToContain('create (e1_critical)')
            ->expectsOutputToContain('e1_not_verified')
            ->expectsOutputToContain('Dry run: nothing was written.')
            ->assertSuccessful();
        $this->assertSame(['runs' => 0, 'recommendations' => 0, 'events' => 0], $this->intelCounts());

        $this->artisan('seo:intel:analyze')
            ->expectsOutputToContain("over audit run #{$latest->id} completed")
            ->expectsOutputToContain('NOT_VERIFIED')
            ->assertSuccessful();
        $this->assertSame('http://localhost/a', R::query()->sole()->subject_key);
        $this->assertSame($before, $this->e1Fingerprint());
    }
}
