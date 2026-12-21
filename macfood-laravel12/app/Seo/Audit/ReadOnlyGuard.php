<?php

namespace App\Seo\Audit;

use Illuminate\Database\Connection;
use WeakMap;

/**
 * While the auditor runs, every SQL statement on a watched connection is
 * checked before it is executed. Reading is allowed; INSERT, UPDATE, DELETE
 * and REPLACE only on tables whose name starts with "seo_"; anything else
 * (DDL, TRUNCATE, writes to other tables) is refused and remembered, so a
 * refusal inside a rendered page (which the HTTP kernel turns into an error
 * page) still fails the run.
 */
final class ReadOnlyGuard
{
    private static bool $active = false;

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
     * Runs $callback with the guard active.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function run(callable $callback): mixed
    {
        self::$active = true;
        self::$violations = [];
        try {
            return $callback();
        } finally {
            self::$active = false;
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
        $reason = self::violation($query, $prefix);
        if ($reason !== null) {
            self::$violations[] = $reason;
            throw new ReadOnlyViolation($reason);
        }
    }

    /**
     * Why the statement is not allowed during an audit, or null when it is.
     */
    public static function violation(string $query, string $prefix = ''): ?string
    {
        $sql = ltrim(preg_replace('#^(\s|/\*.*?\*/|--[^\n]*\n|\()*#s', '', $query) ?? '');
        $head = strtolower((string) strtok($sql, " \t\r\n("));

        if (in_array($head, ['select', 'pragma', 'show', 'explain', 'describe'], true)) {
            return null;
        }
        if ($head === 'with') {
            return preg_match('/\b(insert|update|delete|replace)\b/i', $sql) === 1
                ? 'statement with a write in a common table expression: '.self::short($sql)
                : null;
        }

        $pattern = '/^(?:insert\s+(?:or\s+\w+\s+)?(?:ignore\s+)?into|replace\s+into|update(?:\s+ignore)?|delete\s+from)\s+([`"\[]?[\w.]+[`"\]]?)/i';
        if (preg_match($pattern, $sql, $m) === 1) {
            $table = trim($m[1], '`"[]');
            $table = str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table;

            return str_starts_with($table, $prefix.'seo_')
                ? null
                : "write to \"{$table}\" refused: the auditor may write only to seo_* tables";
        }

        return 'statement refused during an audit: '.self::short($sql);
    }

    private static function short(string $sql): string
    {
        return mb_substr(preg_replace('/\s+/', ' ', $sql) ?? $sql, 0, 120);
    }
}
