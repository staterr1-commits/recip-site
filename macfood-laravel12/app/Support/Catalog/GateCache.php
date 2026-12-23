<?php

namespace App\Support\Catalog;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Short cache for numbers the publication gate computes over the whole
 * catalog (facet counts, totals). The key carries a fingerprint of every
 * table the gate reads, so any change of a permission, a record, a source,
 * a rights component or the demo list makes a new key: a cached number can
 * never outlive the state it was computed from. Content itself is never
 * cached here, only counts.
 */
final class GateCache
{
    public static function remember(string $name, array $parts, \Closure $compute, int $seconds = 600): mixed
    {
        $key = 'gate:'.$name.':'.sha1(json_encode([$parts, self::fingerprint()]));

        return Cache::remember($key, $seconds, $compute);
    }

    /** Computed once per request (once() is flushed between requests). */
    public static function fingerprint(): string
    {
        return once(fn () => self::computeFingerprint());
    }

    private static function computeFingerprint(): string
    {
        $row = fn (string $table, string $extra = '') => (array) DB::table($table)->selectRaw('count(*) as n, max(id) as m, max(updated_at) as u'.$extra)->first();

        return sha1(json_encode([
            $row('publication_permissions', ", sum(case when status = 'granted' then id else 0 end) as g"),
            // A status change in the same second as the last update still
            // changes the key: sum of the ids of published records.
            $row('archive_recipes', ", sum(case when status = 'published' then id else 0 end) as p, sum(needs_review) as r"),
            $row('bibliographic_sources'),
            $row('rights_components'),
            $row('rights_assessments'),
            config('macfood.demo_blocklist'),
        ]));
    }
}
