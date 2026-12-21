<?php

namespace Tests\Feature\E2;

use App\Models\SeoAuditIssue as I;
use App\Models\SeoRecommendation as R;
use App\Seo\Audit\ReadOnlyViolation;
use App\Seo\Intel\IntelWriteGuard;
use App\Seo\Intel\RecommendationWorkflow;
use App\Seo\Intel\RunComparator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Stage E2.1 safety: E1 history, site data and the publication gate stay
 * untouched; writes outside the E2 tables are refused; the E1 runs that
 * recommendations rely on cannot be deleted; no E1 check is repeated.
 */
class IntelSafetyTest extends IntelTestCase
{
    public function test_a_real_e1_run_is_analysed_without_changing_e1_the_site_data_or_the_gate(): void
    {
        $this->recipe('good-soup');
        $this->recipe('draft-soup', visible: false);
        $this->archive('old-pudding');
        $this->later();
        $run = $this->audit();
        Http::fake();

        $e1 = $this->e1Fingerprint();
        $data = $this->dataFingerprint();
        $gate = $this->gateFingerprint();

        $this->artisan('seo:intel:analyze', ['--dry-run' => true])->assertSuccessful();
        $intel = $this->analyze($run);
        $this->assertSame('completed', $intel->status);
        foreach (R::query()->get() as $rec) {
            $this->assertContains($rec->severity, [I::CRITICAL, I::WARNING]);
            $this->assertNotEmpty($rec->evidence['source']['issue_ids']);
            $this->assertSame($run->id, $rec->evidence['source']['audit_run_id']);
        }
        if ($first = R::query()->first()) {
            RecommendationWorkflow::transition($first->id, 'REVIEWED', 'Editor One');
            $this->artisan('seo:recommendations', ['--id' => $first->id])->assertSuccessful();
        }
        $this->artisan('seo:recommendations')->assertSuccessful();
        $this->later();
        $second = $this->audit();
        $e1 = $this->e1Fingerprint();
        RunComparator::compare($run, $second);
        $this->analyze($second);

        $this->assertSame($e1, $this->e1Fingerprint());
        $this->assertSame($data, $this->dataFingerprint());
        $this->assertSame($gate, $this->gateFingerprint());
        Http::assertNothingSent();
    }

    public function test_an_e1_run_that_a_recommendation_relies_on_cannot_be_deleted(): void
    {
        $run = $this->auditRun([$this->issue('title_missing', I::CRITICAL, 'http://localhost/a')]);
        $this->analyze($run);

        try {
            DB::table('seo_audit_runs')->where('id', $run->id)->delete();
            $this->fail('The audit run was deleted.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(1, DB::table('seo_audit_runs')->where('id', $run->id)->count());
        $this->assertSame(1, DB::table('seo_audit_issues')->where('seo_audit_run_id', $run->id)->count());
    }

    public function test_writes_outside_the_e2_tables_are_refused_while_e2_runs(): void
    {
        $run = $this->auditRun([$this->issue('title_missing', I::CRITICAL, 'http://localhost/a')]);
        $this->analyze($run);
        $e1 = $this->e1Fingerprint();
        $data = $this->dataFingerprint();
        IntelWriteGuard::watch(DB::connection());

        $attempts = [
            'update e1 issue' => fn () => DB::table('seo_audit_issues')->update(['severity' => 'info']),
            'insert e1 issue' => fn () => DB::table('seo_audit_issues')->insert(['seo_audit_run_id' => $run->id, 'check_group' => 'meta', 'check_code' => 'x', 'severity' => 'info', 'subject_type' => 'url', 'subject_key' => 'x', 'description' => 'x', 'recommendation' => 'x']),
            'delete e1 run' => fn () => DB::table('seo_audit_runs')->where('id', $run->id)->delete(),
            'update recipe' => fn () => DB::table('recipes')->update(['title' => 'x']),
            'insert permission' => fn () => DB::table('publication_permissions')->insert(['publishable_type' => 'recipe', 'publishable_id' => 1]),
            'delete recommendation' => fn () => DB::table('seo_recommendations')->delete(),
            'change evidence' => fn () => DB::table('seo_recommendations')->where('id', 1)->update(['evidence' => '{}']),
            'change event' => fn () => DB::table('seo_recommendation_events')->where('id', 1)->update(['note' => 'x']),
            'drop table' => fn () => DB::statement('drop table seo_recommendations'),
        ];
        foreach ($attempts as $name => $attempt) {
            try {
                IntelWriteGuard::run($attempt);
                $this->fail("Not refused: {$name}");
            } catch (ReadOnlyViolation) {
                $this->addToAssertionCount(1);
            }
        }
        try {
            IntelWriteGuard::run(fn () => DB::table('seo_recommendations')->where('id', 1)->update(['status' => 'REVIEWED']), readOnly: true);
            $this->fail('A write was allowed in read-only mode.');
        } catch (ReadOnlyViolation) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame($e1, $this->e1Fingerprint());
        $this->assertSame($data, $this->dataFingerprint());
        $this->assertSame(R::STATUS_NEW, R::query()->sole()->status);
        $this->assertFalse(IntelWriteGuard::isActive());
    }

    public function test_e2_does_not_repeat_e1_checks_and_never_deletes(): void
    {
        $files = array_merge(glob(app_path('Seo/Intel/*.php')) ?: [], array_map(fn ($c) => app_path("Console/Commands/{$c}.php"),
            ['SeoIntelAnalyze', 'SeoIntelCompare', 'SeoRecommendations', 'SeoRecommendationsTransition']));
        $this->assertGreaterThanOrEqual(11, count($files));
        foreach ($files as $file) {
            $code = (string) file_get_contents($file);
            foreach (['LocalHttpClient', 'HtmlPage', 'PageInventory', 'GateSnapshot', 'Audit\\Checks', 'SeoAuditor', 'Facades\\Http', 'Http::'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $code, basename($file)." uses {$forbidden}");
            }
            $this->assertDoesNotMatchRegularExpression('/->delete\(|->truncate\(|->forceDelete\(|\bDELETE\s+FROM\b/i', $code, basename($file).' deletes');
        }
    }
}
