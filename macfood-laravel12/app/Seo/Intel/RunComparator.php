<?php

namespace App\Seo\Intel;

use App\Models\SeoAuditRun;
use App\Models\SeoRecommendation as R;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Compares the findings (critical and warning) of two E1 runs, read-only.
 * A finding is new, persisting, or gone; "gone" is a confirmed fix only when
 * FixVerifier confirms it, otherwise it stays unconfirmed. When a code reached
 * the storage limit, or the runs cannot be compared, the result is
 * NOT_VERIFIED rather than a guess.
 */
final class RunComparator
{
    public const NEW = 'new';

    public const PERSISTING = 'persisting';

    public const GONE_CONFIRMED = 'gone_confirmed';

    public const GONE_UNCONFIRMED = 'gone_unconfirmed';

    public const NOT_VERIFIED = 'not_verified';

    /**
     * @return array{comparable: bool, reason: string|null, from: int, to: int, counts: array<string, int>, items: list<array<string, string>>}
     */
    public static function compare(SeoAuditRun $from, SeoAuditRun $to): array
    {
        if ((int) $from->id >= (int) $to->id) {
            throw new InvalidArgumentException('The first run must be older than the second.');
        }
        IntelWriteGuard::watch(DB::connection());

        return IntelWriteGuard::run(fn () => self::build($from, $to), readOnly: true);
    }

    /**
     * @return array{comparable: bool, reason: string|null, from: int, to: int, counts: array<string, int>, items: list<array<string, string>>}
     */
    private static function build(SeoAuditRun $from, SeoAuditRun $to): array
    {
        $result = ['comparable' => false, 'reason' => null, 'from' => (int) $from->id, 'to' => (int) $to->id,
            'counts' => array_fill_keys([self::NEW, self::PERSISTING, self::GONE_CONFIRMED, self::GONE_UNCONFIRMED, self::NOT_VERIFIED], 0),
            'items' => []];
        $reason = AuditRunView::unusable($from) ?? AuditRunView::unusable($to);
        if ($reason === null && $from->algorithm_version !== $to->algorithm_version) {
            $reason = "E1 versions differ ({$from->algorithm_version} / {$to->algorithm_version}): the runs used different checks";
        }
        if ($reason !== null) {
            $result['reason'] = $reason;

            return $result;
        }

        $before = AuditRunView::load($from);
        $after = AuditRunView::load($to);
        $result['comparable'] = true;

        foreach ($after->findings as $key => $f) {
            if (isset($before->findings[$key])) {
                self::item($result, self::PERSISTING, $f, '');
            } elseif ($before->isLimited($f->group, $f->code)) {
                self::item($result, self::NOT_VERIFIED, $f, 'limit_reached_in_earlier_run');
            } elseif ($f->subjectType !== R::SUBJECT_CHECK_CODE && ! self::globalCheck($f) && isset($before->e1NotVerified['indexing|page_limit_reached'])) {
                // The earlier run did not render every page: it cannot show the problem was absent
                // (reviewed global checks such as robots.txt run whatever the page limit).
                self::item($result, self::NOT_VERIFIED, $f, 'earlier_run_page_limit_reached');
            } else {
                self::item($result, self::NEW, $f, '');
            }
        }
        foreach ($before->findings as $key => $f) {
            if (isset($after->findings[$key])) {
                continue;
            }
            $check = FixVerifier::absence($f->group, $f->code, $f->subjectType, $f->subjectKey, $before->version(), $after);
            $status = $check['verified'] ? self::GONE_CONFIRMED
                : ($check['reason'] === 'limit_reached' ? self::NOT_VERIFIED : self::GONE_UNCONFIRMED);
            self::item($result, $status, $f, $check['reason']);
        }

        return $result;
    }

    /**
     * A reviewed global check (white list) on its own resource: it runs in every completed run.
     */
    private static function globalCheck(Finding $f): bool
    {
        $rule = config('seo_ai.intel.confirmable_global_codes.'.$f->code);

        return is_array($rule) && ($rule['group'] ?? null) === $f->group && $f->subjectType === 'url'
            && (string) ($rule['subject_route'] ?? '') !== '' && $f->subjectKey === route((string) $rule['subject_route']);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private static function item(array &$result, string $status, Finding $f, string $reason): void
    {
        $result['counts'][$status]++;
        $result['items'][] = [
            'status' => $status,
            'check_group' => $f->group,
            'check_code' => $f->code,
            'severity' => $f->severity,
            'subject_type' => $f->subjectType,
            'subject_key' => $f->subjectKey,
            'reason' => $reason,
        ];
    }
}
