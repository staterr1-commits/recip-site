<?php

namespace App\Seo\Intel;

use App\Models\SeoAuditIssue;
use App\Models\SeoAuditRun;
use App\Models\SeoRecommendation;
use InvalidArgumentException;

/**
 * A completed, compatible E1 run, read once: its findings grouped by problem,
 * the codes that reached the per-code storage limit, and the codes present.
 * Read-only; nothing in E1 is changed.
 */
final class AuditRunView
{
    /** @var array<string, Finding> key => finding (critical and warning only) */
    public array $findings = [];

    /** @var array<string, true> places (group|code|subject) present with any severity */
    private array $places = [];

    /** @var array<string, true> "group|code" present with any severity and subject */
    private array $codes = [];

    /** @var array<string, int> "group|code|severity" => findings counted but not stored */
    public array $limited = [];

    /** @var array<string, int> "group|code" => number of E1 not_verified issues */
    public array $e1NotVerified = [];

    public int $infoCount = 0;

    private function __construct(public readonly SeoAuditRun $run) {}

    /**
     * Why the run cannot be analysed, or null when it can.
     */
    public static function unusable(?SeoAuditRun $run): ?string
    {
        if ($run === null) {
            return 'audit run not found';
        }
        if ($run->status !== SeoAuditRun::STATUS_COMPLETED || $run->finished_at === null || $run->error !== null) {
            return "audit run #{$run->id} is not completed (status {$run->status})";
        }
        if (! in_array($run->algorithm_version, (array) config('seo_ai.intel.compatible_audit_versions', []), true)) {
            return "audit run #{$run->id} has E1 version {$run->algorithm_version}, which E2 does not support";
        }

        return null;
    }

    public static function load(SeoAuditRun $run): self
    {
        $reason = self::unusable($run);
        if ($reason !== null) {
            throw new InvalidArgumentException($reason);
        }

        $view = new self($run);
        $query = SeoAuditIssue::query()->where('seo_audit_run_id', $run->id)->orderBy('id')
            ->select(['id', 'check_group', 'check_code', 'severity', 'subject_type', 'subject_key', 'description', 'recommendation', 'details']);
        foreach ($query->cursor() as $issue) {
            $view->add($issue);
        }

        return $view;
    }

    private function add(SeoAuditIssue $issue): void
    {
        $group = (string) $issue->check_group;
        $code = (string) $issue->check_code;
        $severity = (string) $issue->severity;
        $details = $issue->details;

        // The summary E1 adds when a code reached max_issues_per_code.
        if ($issue->subject_type === 'summary' && $issue->subject_key === $code && is_array($details) && isset($details['not_stored'])) {
            $this->limited[$group.'|'.$code.'|'.$severity] = (int) $details['not_stored'];
            $this->codes[$group.'|'.$code] = true;

            return;
        }

        $this->codes[$group.'|'.$code] = true;
        [$subjectType, $subjectKey] = $issue->subject_type === 'summary'
            ? [SeoRecommendation::SUBJECT_CHECK_CODE, $code]
            : [(string) $issue->subject_type, (string) $issue->subject_key];
        $this->places[Finding::placeOf($group, $code, $subjectType, $subjectKey)] = true;

        if ($severity === SeoAuditIssue::NOT_VERIFIED) {
            $this->e1NotVerified[$group.'|'.$code] = ($this->e1NotVerified[$group.'|'.$code] ?? 0) + 1;

            return;
        }
        if ($severity !== SeoAuditIssue::CRITICAL && $severity !== SeoAuditIssue::WARNING) {
            $this->infoCount++;

            return;
        }

        $finding = new Finding($group, $code, $severity, $subjectType, $subjectKey);
        $finding = $this->findings[$finding->key()] ??= $finding;
        $finding->issueIds[] = (int) $issue->id;
        $finding->entries[] = [
            'description' => (string) $issue->description,
            'recommendation' => (string) $issue->recommendation,
            'details' => $details,
        ];
    }

    public function id(): int
    {
        return (int) $this->run->id;
    }

    public function version(): string
    {
        return (string) $this->run->algorithm_version;
    }

    /**
     * Whether E1 reported this check, code and subject with any severity.
     */
    public function hasPlace(string $group, string $code, string $subjectType, string $subjectKey): bool
    {
        return isset($this->places[Finding::placeOf($group, $code, $subjectType, $subjectKey)]);
    }

    /**
     * Whether E1 reported this code at all (any severity or subject).
     */
    public function hasCode(string $group, string $code): bool
    {
        return isset($this->codes[$group.'|'.$code]);
    }

    /**
     * Whether some findings of this code were counted but not stored.
     */
    public function isLimited(string $group, string $code): bool
    {
        foreach (array_keys($this->limited) as $key) {
            if (str_starts_with($key, $group.'|'.$code.'|')) {
                return true;
            }
        }

        return false;
    }
}
