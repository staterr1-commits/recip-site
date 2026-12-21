<?php

namespace App\Seo\Intel;

use App\Models\SeoRecommendation;

/**
 * Decides whether a finding that is absent from a later E1 run counts as a
 * verified fix. Fail-closed: only a global code from the reviewed white list
 * can be confirmed, and only when the later run is completed, has the same
 * E1 version (same checks), the check really ran, and no sign of an
 * incomplete result is present. Anything else is NOT_VERIFIED with a reason;
 * absence of a page or record finding is never a verified fix in E2.1.
 */
final class FixVerifier
{
    /**
     * @return array{verified: bool, reason: string}
     */
    public static function absence(string $group, string $code, string $subjectType, string $subjectKey, string $beforeVersion, AuditRunView $after): array
    {
        if ($after->version() !== $beforeVersion) {
            return self::no('version_mismatch');
        }
        if ($after->hasPlace($group, $code, $subjectType, $subjectKey)) {
            return self::no('reported_with_other_severity');
        }
        if ($after->isLimited($group, $code)) {
            return self::no('limit_reached');
        }

        $rule = config('seo_ai.intel.confirmable_global_codes.'.$code);
        if (! is_array($rule) || ($rule['group'] ?? null) !== $group) {
            return self::no($subjectType === SeoRecommendation::SUBJECT_CHECK_CODE ? 'global_code_not_whitelisted' : 'page_level_requires_e1_2');
        }

        $route = (string) ($rule['subject_route'] ?? '');
        if ($route === '' || $subjectType !== 'url' || $subjectKey !== route($route)) {
            return self::no('subject_not_the_checked_resource');
        }
        if ($after->hasCode($group, $code)) {
            return self::no('code_reported_for_another_subject');
        }
        foreach ((array) ($rule['requires_absent'] ?? []) as $blocker) {
            if ($after->hasCode($group, (string) $blocker)) {
                return self::no('check_did_not_complete:'.$blocker);
            }
        }

        return ['verified' => true, 'reason' => 'global_check_passed'];
    }

    /**
     * @return array{verified: false, reason: string}
     */
    private static function no(string $reason): array
    {
        return ['verified' => false, 'reason' => $reason];
    }
}
