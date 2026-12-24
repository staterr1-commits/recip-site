<?php

namespace App\Seo\Audit;

use App\Models\PublicationPermission;
use App\Models\SeoAuditIssue;
use App\Models\SeoAuditRun;
use App\Seo\Audit\Checks\Check;
use App\Seo\Audit\Checks\ContentQualityCheck;
use App\Seo\Audit\Checks\DuplicateContentCheck;
use App\Seo\Audit\Checks\HeadingsCheck;
use App\Seo\Audit\Checks\IndexingCheck;
use App\Seo\Audit\Checks\InternalLinksCheck;
use App\Seo\Audit\Checks\MetaTagsCheck;
use App\Seo\Audit\Checks\RobotsSitemapCheck;
use App\Seo\Audit\Checks\StructuredDataCheck;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Stage E1 — local technical SEO auditor ($0 mode).
 *
 * Read-only by construction: while it runs, ReadOnlyGuard refuses every SQL
 * statement except reads and writes to the seo_* tables, and the HTTP client
 * of the framework refuses any outgoing request. Pages are rendered through
 * the application's own kernel. Findings are stored in seo_audit_runs and
 * seo_audit_issues only.
 */
final class SeoAuditor
{
    public function __construct(private readonly Application $app) {}

    public static function enabled(): bool
    {
        return config('seo_ai.audit.enabled') === true;
    }

    /**
     * @return list<Check>
     */
    public function checks(): array
    {
        return [new IndexingCheck, new RobotsSitemapCheck, new MetaTagsCheck, new StructuredDataCheck, new DuplicateContentCheck,
            new HeadingsCheck, new InternalLinksCheck, new ContentQualityCheck];
    }

    /**
     * @param  array{max_pages?: int}  $options
     */
    public function run(array $options = []): SeoAuditRun
    {
        if (! self::enabled()) {
            throw new RuntimeException('The SEO auditor is disabled (seo_ai.audit.enabled is false).');
        }

        $config = (array) config('seo_ai.audit', []);
        if (isset($options['max_pages'])) {
            $config['max_pages'] = max(0, (int) $options['max_pages']);
        }

        ReadOnlyGuard::watch(DB::connection());
        $http = $this->app->make(HttpFactory::class);
        $strayWasPrevented = $http->preventingStrayRequests();
        $http->preventStrayRequests();
        $client = new LocalHttpClient($this->app);

        try {
            return ReadOnlyGuard::run(function () use ($config, $client) {
                $run = SeoAuditRun::create([
                    'status' => SeoAuditRun::STATUS_RUNNING,
                    'algorithm_version' => (string) ($config['algorithm_version'] ?? 'e1'),
                    'started_at' => now(),
                    'options' => array_intersect_key($config, array_flip(['max_pages', 'hidden_probe_limit', 'max_issues_per_code', 'title_length', 'description_length'])),
                ]);

                try {
                    $context = $this->audit($config, $client);
                    $client->close();
                    $this->store($run, $context);
                } catch (Throwable $e) {
                    $client->close();
                    $this->markFailed($run, $e);

                    throw $e;
                }

                return $run->fresh();
            });
        } finally {
            $client->close();
            $http->preventStrayRequests($strayWasPrevented);
        }
    }

    private function audit(array $config, LocalHttpClient $client): AuditContext
    {
        $gate = GateSnapshot::read();
        $inventory = PageInventory::build($gate, (int) ($config['max_pages'] ?? 5000), (int) ($config['hidden_probe_limit'] ?? 50));
        $config['hidden_total'] = $this->refusedRecords($gate);

        $context = new AuditContext($client, $gate, $config);
        $context->skipped = $inventory['skipped'];
        $context->unaddressable = $inventory['unaddressable'];
        foreach ([...$inventory['pages'], ...$inventory['hidden']] as $target) {
            $response = $client->get($target->url);
            $this->assertNoViolation();
            $context->pages[] = new RenderedPage($target, $response->status, $response->robotsHeader,
                $response->ok() ? HtmlPage::parse($response->body) : HtmlPage::parse(''));
            $context->pagesChecked++;
        }

        foreach ($this->checks() as $check) {
            $check->run($context);
            $this->assertNoViolation();
        }

        return $context;
    }

    /**
     * Records the failure on the run; a failure to do so (for example a lost
     * connection) must not hide the original error.
     */
    private function markFailed(SeoAuditRun $run, Throwable $e): void
    {
        try {
            $run->update(['status' => SeoAuditRun::STATUS_FAILED, 'finished_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 2000)]);
        } catch (Throwable) {
            // The run stays "running"; the command reports the original error.
        }
    }

    private function refusedRecords(GateSnapshot $gate): int
    {
        $web = PublicationPermission::SCOPE_WEB_PAGE;
        $recipes = DB::table('recipes')->count() - count($gate->ids(PublicationPermission::TYPE_RECIPE, $web));
        $archive = DB::table('archive_recipes')->count() - count($gate->ids(PublicationPermission::TYPE_ARCHIVE_RECIPE, $web));

        return max(0, $recipes) + max(0, $archive);
    }

    /**
     * A refused write inside a rendered page becomes an error page; the
     * remembered violation still stops the run.
     */
    private function assertNoViolation(): void
    {
        $violations = ReadOnlyGuard::violations();
        if ($violations !== []) {
            throw new ReadOnlyViolation('Read-only guard: '.$violations[0]);
        }
    }

    private function store(SeoAuditRun $run, AuditContext $context): void
    {
        $counts = $context->counts();
        DB::transaction(function () use ($run, $context, $counts) {
            $now = now();
            $rows = array_map(fn (array $issue) => array_merge($issue, [
                'seo_audit_run_id' => $run->id,
                'details' => $issue['details'] === null ? null
                    : json_encode($issue['details'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'created_at' => $now,
            ]), $context->issues());
            foreach (array_chunk($rows, 200) as $chunk) {
                SeoAuditIssue::query()->insert($chunk);
            }
            $run->update([
                'status' => SeoAuditRun::STATUS_COMPLETED,
                'finished_at' => now(),
                'pages_checked' => $context->pagesChecked,
                'records_checked' => $context->recordsChecked,
                'critical_count' => $counts['critical'],
                'warning_count' => $counts['warning'],
                'info_count' => $counts['info'],
                'not_verified_count' => $counts['not_verified'],
            ]);
        });
    }
}
