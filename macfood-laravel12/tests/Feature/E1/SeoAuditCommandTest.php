<?php

namespace Tests\Feature\E1;

use App\Models\Category;
use App\Models\PublicationPermission;
use App\Models\SeoAuditIssue;
use App\Models\SeoAuditRun;
use App\Seo\Audit\LocalHttpClient;
use App\Seo\Audit\ReadOnlyGuard;
use App\Seo\Audit\ReadOnlyViolation;
use App\Seo\Audit\SeoAuditor;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\View;
use InvalidArgumentException;
use RuntimeException;

/**
 * Stage E1 — the seo:audit command: off by default, read-only for the site's
 * data, no network, summary in the console and an optional JSON file.
 */
class SeoAuditCommandTest extends SeoAuditTestCase
{
    private function site(): void
    {
        $soups = Category::create(['name' => 'Soups', 'slug' => 'soups']);
        Category::create(['name' => 'Empty', 'slug' => 'empty']);
        $recipe = $this->recipe('barley-soup');
        DB::table('recipes')->where('id', $recipe->id)->update(['category_id' => $soups->id]);
        $this->recipe('page-only-soup', true, [PublicationPermission::SCOPE_WEB_PAGE]);
        $this->recipe('draft-soup', false);
        $this->archive('mutton-pie');
        $this->archive('draft-pie', false);
    }

    public function test_the_auditor_is_disabled_by_default_and_the_command_refuses(): void
    {
        $this->assertFalse((require config_path('seo_ai.php'))['audit']['enabled'], 'off unless SEO_AI_AUDIT_ENABLED=true');

        config()->set('seo_ai.audit.enabled', false);
        $this->artisan('seo:audit')->expectsOutputToContain('disabled')->assertFailed();
        $this->assertSame(0, SeoAuditRun::count());

        $this->expectException(RuntimeException::class);
        app(SeoAuditor::class)->run();
    }

    public function test_command_prints_the_summary_and_writes_a_new_json_file(): void
    {
        $this->site();
        $file = MACFOOD_TEST_TMPDIR.'/seo-audit-report.json';

        try {
            $this->artisan('seo:audit', ['--output' => $file])
                ->expectsOutputToContain('Pages checked')
                ->expectsOutputToContain('Not verified')
                ->expectsOutputToContain('not a pass')
                ->assertSuccessful();

            $run = SeoAuditRun::sole();
            $this->assertSame(SeoAuditRun::STATUS_COMPLETED, $run->status);
            $this->assertGreaterThan(10, $run->pages_checked);
            $this->assertSame(5, $run->records_checked);

            $report = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($run->id, $report['run']['id']);
            foreach (['critical_count', 'warning_count', 'info_count', 'not_verified_count', 'pages_checked'] as $field) {
                $this->assertSame($run->{$field}, $report['run'][$field]);
            }
            $this->assertCount($run->issues()->count(), $report['issues']);
            foreach (SeoAuditIssue::SEVERITIES as $severity) {
                $this->assertSame($run->{$severity === 'not_verified' ? 'not_verified_count' : $severity.'_count'},
                    $run->issues()->where('severity', $severity)->count(), "stored {$severity} issues match the count");
            }

            // An existing file is never overwritten.
            $before = hash_file('sha256', $file);
            $this->artisan('seo:audit', ['--output' => $file])->expectsOutputToContain('already exists')->assertFailed();
            $this->assertSame($before, hash_file('sha256', $file));
            $this->assertSame(1, SeoAuditRun::count());
        } finally {
            @unlink($file);
        }
    }

    public function test_fail_on_critical_and_bad_options(): void
    {
        $this->archive('page-only-pie', true, [PublicationPermission::SCOPE_WEB_PAGE]);

        $this->artisan('seo:audit')->assertSuccessful();
        $this->artisan('seo:audit', ['--fail-on-critical' => true])->assertExitCode(2);
        $this->artisan('seo:audit', ['--max-pages' => 'many'])->assertFailed();
        $this->artisan('seo:audit', ['--output' => MACFOOD_TEST_TMPDIR.'/no-such-folder/r.json'])->assertFailed();
        $this->assertSame(2, SeoAuditRun::count());
    }

    public function test_the_audit_changes_no_data_and_no_gate_decision(): void
    {
        $this->site();
        $data = $this->dataFingerprint();
        $gate = $this->gateFingerprint();
        $visibleBefore = $gate['sql:recipe:web_page'];

        $this->artisan('seo:audit')->assertSuccessful();
        $this->artisan('seo:audit', ['--max-pages' => 3])->assertSuccessful();

        $this->assertSame($data, $this->dataFingerprint(), 'no table outside seo_* changed');
        $this->assertSame($gate, $this->gateFingerprint(), 'every gate decision is the same');
        $this->assertSame($visibleBefore, $this->gateFingerprint()['sql:recipe:web_page']);
        $this->assertSame(2, SeoAuditRun::where('status', SeoAuditRun::STATUS_COMPLETED)->count());
    }

    public function test_the_local_client_refuses_every_other_host(): void
    {
        $client = new LocalHttpClient(app());
        $this->assertTrue(LocalHttpClient::isLocal('http://localhost/about'));
        foreach (['https://example.org/about', 'http://localhost.example.org/', 'ftp://localhost/x', '//localhost/x', '/about', 'http://LOCALHOST.evil/'] as $url) {
            $this->assertFalse(LocalHttpClient::isLocal($url), $url);
            try {
                $client->get($url);
                $this->fail("{$url} must be refused");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('no external requests', $e->getMessage());
            }
        }
        $this->assertSame(200, $client->get(route('about'))->status, 'a page of this site is rendered locally');
        $client->close();
    }

    public function test_the_framework_http_client_is_not_used(): void
    {
        Http::fake();
        $this->site();

        $this->audit();

        Http::assertNothingSent();
        $this->assertFalse(app(HttpFactory::class)->preventingStrayRequests(), 'the previous setting is restored');
    }

    public function test_rendering_pages_writes_no_session_and_restores_the_session_driver(): void
    {
        $this->site();
        config()->set('session.driver', 'database');

        $run = $this->audit();

        $this->assertSame(SeoAuditRun::STATUS_COMPLETED, $run->status);
        $this->assertSame('database', config('session.driver'));
        $this->assertSame(0, DB::table('sessions')->count());
    }

    public function test_a_write_during_the_audit_is_refused_and_fails_the_run(): void
    {
        $this->site();
        $categories = DB::table('categories')->count();
        View::composer('home', fn () => DB::table('categories')->insert(['name' => 'Injected', 'slug' => 'injected']));

        try {
            $this->audit();
            $this->fail('the audit must fail');
        } catch (ReadOnlyViolation $e) {
            $this->assertStringContainsString('categories', $e->getMessage());
        }

        $this->assertSame($categories, DB::table('categories')->count(), 'the write was not executed');
        $run = SeoAuditRun::sole();
        $this->assertSame(SeoAuditRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('categories', (string) $run->error);
        $this->assertSame(0, $run->issues()->count());
    }

    public function test_a_failure_while_storing_the_issues_marks_the_run_failed(): void
    {
        $this->site();
        DB::connection()->beforeExecuting(function (string $query): void {
            if (preg_match('/^\s*insert\s+into\s+[`"]?seo_audit_issues/i', $query) === 1) {
                throw new RuntimeException('simulated storage failure');
            }
        });

        $error = null;
        try {
            $this->audit();
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }
        $this->assertSame('simulated storage failure', $error, 'the original error reaches the caller');

        $run = SeoAuditRun::sole();
        $this->assertSame(SeoAuditRun::STATUS_FAILED, $run->status, 'not left "running"');
        $this->assertNotNull($run->finished_at);
        $this->assertStringContainsString('simulated storage failure', (string) $run->error);
        $this->assertSame(0, $run->issues()->count(), 'the issue transaction was rolled back');
    }

    public function test_the_guard_allows_reads_and_seo_writes_only(): void
    {
        ReadOnlyGuard::watch(DB::connection());

        ReadOnlyGuard::run(function () {
            $this->assertSame(0, DB::table('recipes')->count());
            DB::table('seo_audit_runs')->insert(['status' => 'running', 'algorithm_version' => 't', 'created_at' => now(), 'updated_at' => now()]);
            try {
                DB::table('categories')->insert(['name' => 'X', 'slug' => 'x']);
                $this->fail('write refused');
            } catch (ReadOnlyViolation) {
            }
            try {
                DB::table('recipes')->delete();
                $this->fail('delete refused');
            } catch (ReadOnlyViolation) {
            }
        });

        $this->assertSame(1, DB::table('seo_audit_runs')->count());
        $this->assertSame(0, DB::table('categories')->count());
        $this->assertCount(2, ReadOnlyGuard::violations());
        $this->assertFalse(ReadOnlyGuard::isActive());

        // Outside a run the guard does nothing.
        DB::table('categories')->insert(['name' => 'Y', 'slug' => 'y']);
        $this->assertSame(1, DB::table('categories')->count());
    }
}
