<?php

namespace App\Seo\Audit;

use App\Models\SeoAuditIssue;
use InvalidArgumentException;

/**
 * State of one audit run: the gate snapshot, the rendered pages and the
 * findings. Findings are kept in memory and stored by the auditor at the end.
 */
final class AuditContext
{
    /** @var list<RenderedPage> */
    public array $pages = [];

    /** @var list<PageTarget> pages not rendered because of the page limit */
    public array $skipped = [];

    /** @var list<string> records and listings whose page URL could not be built */
    public array $unaddressable = [];

    public int $pagesChecked = 0;

    public int $recordsChecked = 0;

    /** @var list<array<string, mixed>> */
    private array $issues = [];

    /** @var array<string, int> */
    private array $counts = [SeoAuditIssue::CRITICAL => 0, SeoAuditIssue::WARNING => 0, SeoAuditIssue::INFO => 0, SeoAuditIssue::NOT_VERIFIED => 0];

    /** @var array<string, int> stored issues per check code */
    private array $perCode = [];

    /** @var array<string, array{group: string, severity: string, count: int}> */
    private array $suppressed = [];

    public function __construct(
        public readonly LocalHttpClient $http,
        public readonly GateSnapshot $gate,
        public readonly array $config,
    ) {}

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->config, $key, $default);
    }

    /**
     * Records a finding. Every finding is counted; beyond max_issues_per_code
     * findings of one code are summarised in one issue at the end.
     *
     * @param  array<string, mixed>  $details
     */
    public function add(string $group, string $code, string $severity, string $subjectType, string $subjectKey, string $description, string $recommendation, array $details = []): void
    {
        if (! in_array($severity, SeoAuditIssue::SEVERITIES, true)) {
            throw new InvalidArgumentException("Unknown severity {$severity}");
        }
        if (! in_array($group, SeoAuditIssue::GROUPS, true)) {
            throw new InvalidArgumentException("Unknown check group {$group}");
        }
        $this->counts[$severity]++;

        $limit = max(1, (int) $this->setting('max_issues_per_code', 200));
        $key = $group.'|'.$code.'|'.$severity;
        if (($this->perCode[$key] ?? 0) >= $limit) {
            $this->suppressed[$key] ??= ['group' => $group, 'code' => $code, 'severity' => $severity, 'count' => 0];
            $this->suppressed[$key]['count']++;

            return;
        }
        $this->perCode[$key] = ($this->perCode[$key] ?? 0) + 1;

        $this->issues[] = [
            'check_group' => $group,
            'check_code' => $code,
            'severity' => $severity,
            'subject_type' => $subjectType,
            'subject_key' => mb_substr($subjectKey, 0, 512),
            'description' => $description,
            'recommendation' => $recommendation,
            'details' => $details === [] ? null : $details,
        ];
    }

    /**
     * Stored issues, with one summary issue per check code that hit the limit.
     * The summary repeats findings already counted, so it does not count again.
     *
     * @return list<array<string, mixed>>
     */
    public function issues(): array
    {
        $issues = $this->issues;
        foreach ($this->suppressed as $s) {
            $issues[] = [
                'check_group' => $s['group'],
                'check_code' => $s['code'],
                'severity' => $s['severity'],
                'subject_type' => 'summary',
                'subject_key' => $s['code'],
                'description' => "{$s['count']} more findings of this kind were counted but not stored individually.",
                'recommendation' => 'Fix the stored examples, then run the audit again, or raise seo_ai.audit.max_issues_per_code.',
                'details' => ['not_stored' => $s['count']],
            ];
        }

        return $issues;
    }

    /**
     * @return array<string, int>
     */
    public function counts(): array
    {
        return $this->counts;
    }

    /**
     * @return list<RenderedPage>
     */
    public function okPages(): array
    {
        return array_values(array_filter($this->pages, fn (RenderedPage $p) => $p->ok() && $p->target->kind !== PageTarget::KIND_HIDDEN));
    }
}
