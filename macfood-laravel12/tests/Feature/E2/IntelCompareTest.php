<?php

namespace Tests\Feature\E2;

use App\Models\SeoAuditIssue as I;
use App\Models\SeoAuditRun;
use App\Seo\Intel\RunComparator as C;
use InvalidArgumentException;

/**
 * Stage E2.1: comparison of two E1 runs (read-only).
 */
class IntelCompareTest extends IntelTestCase
{
    public function test_findings_are_new_persisting_or_gone_and_gone_is_not_a_fix_unless_verified(): void
    {
        $from = $this->auditRun([
            $this->issue('title_missing', I::CRITICAL, 'http://localhost/a'),       // persists
            $this->issue('description_missing', I::WARNING, 'http://localhost/a'),  // gone (page level)
            $this->robotsIssue('robots_unavailable'),                                // gone (verified global code)
            $this->issue('title_multiple', I::WARNING, 'http://localhost/z'),
            $this->limitSummary('title_multiple', I::WARNING, 3),                    // limit: "new" cannot be told
        ]);
        $this->later();
        $to = $this->auditRun([
            $this->issue('title_missing', I::CRITICAL, 'http://localhost/a'),
            $this->issue('title_missing', I::CRITICAL, 'http://localhost/b'),       // new
            $this->issue('title_multiple', I::WARNING, 'http://localhost/y'),       // not verified
            $this->issue('title_multiple', I::WARNING, 'http://localhost/z'),
        ]);
        $counts = $this->intelCounts();

        $result = C::compare($from, $to);

        $this->assertTrue($result['comparable']);
        $this->assertSame([C::NEW => 1, C::PERSISTING => 2, C::GONE_CONFIRMED => 1, C::GONE_UNCONFIRMED => 1, C::NOT_VERIFIED => 1], $result['counts']);
        $byStatus = collect($result['items'])->groupBy('status');
        $this->assertSame('http://localhost/b', $byStatus[C::NEW][0]['subject_key']);
        $this->assertSame('robots_unavailable', $byStatus[C::GONE_CONFIRMED][0]['check_code']);
        $this->assertSame(['description_missing', 'page_level_requires_e1_2'], [$byStatus[C::GONE_UNCONFIRMED][0]['check_code'], $byStatus[C::GONE_UNCONFIRMED][0]['reason']]);
        $this->assertSame(['http://localhost/y', 'limit_reached_in_earlier_run'], [$byStatus[C::NOT_VERIFIED][0]['subject_key'], $byStatus[C::NOT_VERIFIED][0]['reason']]);
        $this->assertSame($counts, $this->intelCounts(), 'Comparing writes nothing.');
    }

    public function test_a_page_finding_is_not_new_when_the_earlier_run_did_not_render_every_page(): void
    {
        $from = $this->auditRun([$this->issue('page_limit_reached', I::NOT_VERIFIED, 'max_pages', 'summary', I::GROUP_INDEXING)]);
        $this->later();
        $to = $this->auditRun([
            $this->issue('title_missing', I::CRITICAL, 'http://localhost/a'),
            $this->robotsIssue('robots_unavailable'),
        ]);

        $result = C::compare($from, $to);

        $this->assertSame([C::NEW => 1, C::PERSISTING => 0, C::GONE_CONFIRMED => 0, C::GONE_UNCONFIRMED => 0, C::NOT_VERIFIED => 1], $result['counts']);
        $byStatus = collect($result['items'])->keyBy('status');
        $this->assertSame(['http://localhost/a', 'earlier_run_page_limit_reached'], [$byStatus[C::NOT_VERIFIED]['subject_key'], $byStatus[C::NOT_VERIFIED]['reason']]);
    }

    public function test_runs_that_cannot_be_compared_are_not_verified(): void
    {
        config()->set('seo_ai.intel.compatible_audit_versions', ['e1.1', 'e1.2-test']);
        $a = $this->auditRun([$this->issue('title_missing', I::CRITICAL, 'http://localhost/a')]);
        $failed = $this->auditRun([], SeoAuditRun::STATUS_FAILED);
        $other = $this->auditRun([], version: 'e1.2-test');

        $this->assertFalse(C::compare($a, $failed)['comparable']);
        $result = C::compare($a, $other);
        $this->assertFalse($result['comparable']);
        $this->assertStringContainsString('E1 versions differ', $result['reason']);
        $this->assertSame([], $result['items']);

        $this->expectException(InvalidArgumentException::class);
        C::compare($other, $a);
    }

    public function test_the_command_prints_the_comparison_and_writes_only_a_new_file(): void
    {
        $from = $this->auditRun([$this->issue('description_missing', I::WARNING, 'http://localhost/a')]);
        $this->later();
        $to = $this->auditRun([$this->issue('title_missing', I::CRITICAL, 'http://localhost/b')]);
        $dir = sys_get_temp_dir().'/macfood-e2-compare-'.bin2hex(random_bytes(6));
        mkdir($dir);
        $file = $dir.'/report.json';

        try {
            $this->artisan('seo:intel:compare', ['from' => $from->id, 'to' => $to->id, '--output' => $file])
                ->expectsOutputToContain("Audit run #{$from->id} → #{$to->id}")
                ->expectsOutputToContain('not proof of a fix')
                ->assertSuccessful();
            $json = json_decode((string) file_get_contents($file), true);
            $this->assertSame(1, $json['counts'][C::NEW]);
            $this->assertSame(1, $json['counts'][C::GONE_UNCONFIRMED]);

            $before = (string) file_get_contents($file);
            $this->artisan('seo:intel:compare', ['from' => $from->id, 'to' => $to->id, '--output' => $file])
                ->expectsOutputToContain('must be new')->assertFailed();
            $this->assertSame($before, (string) file_get_contents($file));
        } finally {
            @unlink($file);
            @rmdir($dir);
        }

        $failed = $this->auditRun([], SeoAuditRun::STATUS_FAILED);
        $this->artisan('seo:intel:compare', ['from' => $to->id, 'to' => $failed->id])
            ->expectsOutputToContain('NOT_VERIFIED')->assertSuccessful();
        $this->artisan('seo:intel:compare', ['from' => $to->id, 'to' => $from->id])
            ->expectsOutputToContain('must be older')->assertFailed();
        $this->artisan('seo:intel:compare', ['from' => $from->id, 'to' => 999])
            ->expectsOutputToContain('Audit run not found')->assertFailed();
        $this->assertSame(['runs' => 0, 'recommendations' => 0, 'events' => 0], $this->intelCounts());
    }
}
