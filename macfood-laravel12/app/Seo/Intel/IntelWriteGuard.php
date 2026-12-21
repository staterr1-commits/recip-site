<?php

namespace App\Seo\Intel;

use App\Seo\Audit\ReadOnlyGuard;
use App\Seo\Audit\ReadOnlyViolation;
use Illuminate\Database\Connection;
use WeakMap;

/**
 * While E2 runs, every SQL statement on a watched connection is checked
 * before it is executed. A statement must first pass the E1 rule
 * (ReadOnlyGuard::violation, unchanged): reads, and writes to seo_* only.
 * E2 then narrows it further: it may write only to its own three tables, only
 * with the statements listed in WRITES, and an UPDATE may set only the listed
 * columns. DELETE, REPLACE, mass updates and anything that cannot be read with
 * certainty are refused. An INSERT must be a plain INSERT ... VALUES with
 * placeholders (no INSERT ... SELECT, no upsert); an UPDATE must change one
 * row by id. In read-only mode (dry runs, reports) every write is
 * refused.
 */
final class IntelWriteGuard
{
    /**
     * Allowed writes per table: insert, and the columns an UPDATE may set.
     *
     * @var array<string, array{insert: bool, update: list<string>}>
     */
    public const WRITES = [
        'seo_intel_runs' => [
            'insert' => true,
            'update' => ['status', 'finished_at', 'created_count', 'seen_count', 'regression_count', 'verified_count', 'skipped_count', 'not_verified', 'error', 'updated_at'],
        ],
        'seo_recommendations' => [
            'insert' => true,
            'update' => ['status', 'open_key', 'last_seen_audit_run_id', 'verification', 'verified_audit_run_id', 'reviewed_by', 'reviewed_at', 'decided_by', 'decided_at', 'done_by', 'done_at', 'updated_at'],
        ],
        'seo_recommendation_events' => [
            'insert' => true,
            'update' => [],
        ],
    ];

    private static bool $active = false;

    private static bool $readOnly = false;

    /** @var list<string> */
    private static array $violations = [];

    private static ?WeakMap $watched = null;

    public static function watch(Connection $connection): void
    {
        self::$watched ??= new WeakMap;
        if (isset(self::$watched[$connection])) {
            return;
        }
        self::$watched[$connection] = true;
        $prefix = $connection->getTablePrefix();
        $connection->beforeExecuting(function (string $query) use ($prefix): void {
            self::inspect($query, $prefix);
        });
    }

    /**
     * Runs $callback with the guard active; with $readOnly no write at all.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function run(callable $callback, bool $readOnly = false): mixed
    {
        $wasActive = self::$active;
        $wasReadOnly = self::$readOnly;
        self::$active = true;
        self::$readOnly = $readOnly || $wasReadOnly;
        if (! $wasActive) {
            self::$violations = [];
        }
        try {
            return $callback();
        } finally {
            self::$active = $wasActive;
            self::$readOnly = $wasReadOnly;
        }
    }

    public static function isActive(): bool
    {
        return self::$active;
    }

    /**
     * @return list<string>
     */
    public static function violations(): array
    {
        return self::$violations;
    }

    public static function inspect(string $query, string $prefix = ''): void
    {
        if (! self::$active) {
            return;
        }
        $reason = self::violation($query, $prefix, self::$readOnly);
        if ($reason !== null) {
            self::$violations[] = $reason;
            throw new ReadOnlyViolation('E2 write guard: '.$reason);
        }
    }

    /**
     * Why the statement is not allowed for E2, or null when it is.
     */
    public static function violation(string $query, string $prefix = '', bool $readOnly = false): ?string
    {
        $base = ReadOnlyGuard::violation($query, $prefix);
        if ($base !== null) {
            return $base;
        }

        $sql = ltrim(preg_replace('#^(\s|/\*.*?\*/|--[^\n]*\n|\()*#s', '', $query) ?? '');
        $head = strtolower((string) strtok($sql, " \t\r\n("));
        if (! in_array($head, ['insert', 'update', 'delete', 'replace'], true)) {
            // A read (E1 already refused every other kind of statement).
            return null;
        }
        if ($readOnly) {
            return 'no write is allowed in read-only mode: '.self::short($sql);
        }
        if ($head === 'delete' || $head === 'replace') {
            return strtoupper($head).' is never allowed: '.self::short($sql);
        }

        $q = '[`"\[]?';
        $qe = '[`"\]]?';
        if ($head === 'insert') {
            // Only INSERT INTO t (cols) VALUES (?, ...)[, (...)]: no INSERT ... SELECT, no upsert.
            if (preg_match('/^insert\s+into\s+'.$q.'([\w.]+)'.$qe.'\s*\([^()]*\)\s*values\s*\([\s?,]*\)(\s*,\s*\([\s?,]*\))*\s*$/i', $sql, $m) !== 1) {
                return 'unrecognised INSERT (only plain INSERT ... VALUES with placeholders): '.self::short($sql);
            }
            $table = self::table($m[1], $prefix);

            return $table !== null && (self::WRITES[$table]['insert'] ?? false)
                ? null
                : 'insert into "'.$m[1].'" refused: E2 writes only to its own tables';
        }

        // UPDATE <table> SET "col" = ?, ... WHERE "id" = ? — one row by primary key, nothing else.
        if (preg_match('/^update\s+'.$q.'([\w.]+)'.$qe.'\s+set\s+(.+?)\s+where\s+(?:'.$q.'[\w]+'.$qe.'\.)?'.$q.'id'.$qe.'\s*=\s*\?\s*$/is', $sql, $m) !== 1) {
            return 'unrecognised UPDATE (only one row by id): '.self::short($sql);
        }
        $table = self::table($m[1], $prefix);
        if ($table === null || ! isset(self::WRITES[$table])) {
            return 'update of "'.$m[1].'" refused: E2 writes only to its own tables';
        }
        $assignments = array_map('trim', explode(',', $m[2]));
        foreach ($assignments as $assignment) {
            // "col" = ?, or `table`.`col` = ? (MySQL/MariaDB qualify updated_at with the table).
            if (preg_match('/^(?:'.$q.'([\w]+)'.$qe.'\.)?'.$q.'(\w+)'.$qe.'\s*=\s*\?$/', $assignment, $c) !== 1) {
                return 'unrecognised assignment in UPDATE: '.self::short($sql);
            }
            if ($c[1] !== '' && self::table($c[1], $prefix) !== $table) {
                return "assignment to another table in UPDATE: {$c[1]}.{$c[2]}";
            }
            if (! in_array($c[2], self::WRITES[$table]['update'], true)) {
                return "column \"{$c[2]}\" of \"{$table}\" may not be updated";
            }
        }

        return null;
    }

    /**
     * The table name without prefix and schema, or null when the prefix is missing.
     */
    private static function table(string $name, string $prefix): ?string
    {
        $name = str_contains($name, '.') ? substr($name, strrpos($name, '.') + 1) : $name;
        if ($prefix !== '') {
            if (! str_starts_with($name, $prefix)) {
                return null;
            }
            $name = substr($name, strlen($prefix));
        }

        return $name;
    }

    private static function short(string $sql): string
    {
        return mb_substr(preg_replace('/\s+/', ' ', $sql) ?? $sql, 0, 120);
    }
}
