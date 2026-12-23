<?php

namespace App\Support\Publication;

use App\Models\ArchiveRecipe;
use Illuminate\Database\Eloquent\Builder;

/**
 * The permanent block of the demonstration records (DEC-02, O-6; design:
 * Stage 3 Rev4, section 8.5).
 *
 * The list is a JSON file (format macfood-publication-blocklist/v1) whose
 * SHA-256 is pinned in config/macfood.php. An archive record is blocked when
 * EITHER the bytes of (collection, source_slug) equal a listed pair OR its
 * record_sha256 equals a listed hash, so changing one identity does not lift
 * the block. Comparisons are byte for byte (no collation, case or trimming).
 *
 * Fail-closed: whenever the list cannot be trusted — no pinned hash, file
 * missing or unreadable, another hash, malformed JSON, wrong format, another
 * number of entries, a malformed or repeated entry — the list is
 * "unavailable" and EVERY archive record is refused, in PHP and in SQL.
 * Nothing (permission, rights, editorial status, configuration of profiles)
 * can lift a block; only an approved new file with its pinned hash can.
 *
 * The parsed list lives in the memory of the process only; it is re-read when
 * the configured path, hash, expected size or the file itself changes.
 */
final class DemoBlocklist
{
    public const FORMAT = 'macfood-publication-blocklist/v1';

    public const REASON_BLOCKED = 'blocked_demo_record';

    public const REASON_UNAVAILABLE = 'demo_blocklist_unavailable';

    /** @var array{key: string, problem: ?string, pairs: array<string, true>, pairList: list<array{0: string, 1: string}>, shas: array<string, true>}|null */
    private static ?array $state = null;

    /**
     * Why the list cannot be used (null: it is available).
     */
    public static function problem(): ?string
    {
        return self::state()['problem'];
    }

    public static function isAvailable(): bool
    {
        return self::problem() === null;
    }

    /**
     * Number of entries of the loaded list (0 while unavailable).
     */
    public static function count(): int
    {
        return count(self::state()['pairList']);
    }

    /**
     * The gate reason that refuses this record, or null when the demo block
     * does not concern it. Uses the values stored in the database (a record
     * that was never saved has none and is refused).
     */
    public static function refusal(ArchiveRecipe $recipe): ?string
    {
        $state = self::state();
        if ($state['problem'] !== null) {
            return self::REASON_UNAVAILABLE;
        }

        return self::matches($recipe, $state) ? self::REASON_BLOCKED : null;
    }

    public static function isBlocked(ArchiveRecipe $recipe): bool
    {
        return self::refusal($recipe) !== null;
    }

    /**
     * Which of the two identities match (both false: not a demo record).
     *
     * @return array{pair: bool, sha256: bool}
     */
    public static function identities(ArchiveRecipe $recipe): array
    {
        $state = self::state();
        [$c, $s, $h] = self::rawKeys($recipe);

        return [
            'pair' => $c !== null && $s !== null && isset($state['pairs'][self::pairKey($c, $s)]),
            'sha256' => $h !== null && isset($state['shas'][$h]),
        ];
    }

    /**
     * Adds the block to a query of archive_recipes: the first condition of
     * the publication gate, independent of all others. Unavailable list (or a
     * database driver without a byte comparison known here): no row at all.
     */
    public static function constrain(Builder $query, string $table): void
    {
        $state = self::state();
        $driver = $query->getConnection()->getDriverName();
        if ($state['problem'] !== null || ! in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            $query->whereRaw('1 = 0');

            return;
        }

        // SQLite compares TEXT byte for byte by default (BINARY collation);
        // MariaDB/MySQL need an explicit binary comparison.
        $bytes = fn (string $column) => $driver === 'sqlite' ? "{$table}.{$column}" : "CAST({$table}.{$column} AS BINARY)";
        $pairs = $state['pairList'];
        $shas = array_keys($state['shas']);

        // One list lookup instead of one OR branch per pair (about 30 times
        // faster on MariaDB). A pair joined with "/" matches its own key; a
        // value that itself contains "/" could only match more rows (block
        // more), never fewer. A list entry with "/" keeps the exact form.
        $joinable = $pairs !== [] && ! array_filter($pairs, fn ($p) => str_contains($p[0], '/') || str_contains($p[1], '/'));
        if ($joinable) {
            $key = $driver === 'sqlite'
                ? "({$table}.collection || '/' || {$table}.source_slug)"
                : "CAST(CONCAT({$table}.collection, '/', {$table}.source_slug) AS BINARY)";
            $keys = array_map(fn ($p) => $p[0].'/'.$p[1], $pairs);
            $query->whereNot(function (Builder $blocked) use ($bytes, $key, $keys, $shas, $table) {
                $blocked->whereRaw($key.' in ('.implode(', ', array_fill(0, count($keys), '?')).')', $keys);
                $blocked->orWhere(function (Builder $sha) use ($bytes, $shas, $table) {
                    $sha->whereNotNull("{$table}.record_sha256")
                        ->whereRaw($bytes('record_sha256').' in ('.implode(', ', array_fill(0, count($shas), '?')).')', $shas);
                });
            });

            return;
        }

        $query->whereNot(function (Builder $blocked) use ($bytes, $pairs, $shas, $table) {
            foreach ($pairs as [$collection, $slug]) {
                $blocked->orWhere(function (Builder $pair) use ($bytes, $collection, $slug) {
                    $pair->whereRaw($bytes('collection').' = ?', [$collection])
                        ->whereRaw($bytes('source_slug').' = ?', [$slug]);
                });
            }
            $blocked->orWhere(function (Builder $sha) use ($bytes, $shas, $table) {
                $sha->whereNotNull("{$table}.record_sha256")
                    ->whereRaw($bytes('record_sha256').' in ('.implode(', ', array_fill(0, count($shas), '?')).')', $shas);
            });
        });
    }

    /**
     * Forgets the list read by this process (tests, after changing the file).
     */
    public static function forget(): void
    {
        self::$state = null;
    }

    /**
     * @param  array{pairs: array<string, true>, shas: array<string, true>}  $state
     */
    private static function matches(ArchiveRecipe $recipe, array $state): bool
    {
        [$c, $s, $h] = self::rawKeys($recipe);
        if ($c === null || $s === null) {
            return true; // same as SQL: NULL inside NOT (...) drops the row
        }

        return isset($state['pairs'][self::pairKey($c, $s)]) || ($h !== null && isset($state['shas'][$h]));
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: ?string}
     */
    private static function rawKeys(ArchiveRecipe $recipe): array
    {
        $raw = fn (string $column) => ($v = $recipe->getRawOriginal($column)) === null ? null : (string) $v;

        return [$raw('collection'), $raw('source_slug'), $raw('record_sha256')];
    }

    private static function pairKey(string $collection, string $slug): string
    {
        return strlen($collection).':'.$collection.strlen($slug).':'.$slug;
    }

    /**
     * @return array{key: string, problem: ?string, pairs: array<string, true>, pairList: list<array{0: string, 1: string}>, shas: array<string, true>}
     */
    private static function state(): array
    {
        $config = (array) config('macfood.publication.demo_blocklist', []);
        $path = (string) ($config['path'] ?? '');
        $pinned = $config['sha256'] ?? null;
        $expected = $config['expected_entries'] ?? null;

        clearstatcache(true, $path);
        $key = implode('|', [$path, (string) $pinned, (string) $expected,
            $path !== '' && is_file($path) ? filesize($path).':'.filemtime($path) : 'none']);
        if (self::$state !== null && self::$state['key'] === $key) {
            return self::$state;
        }

        return self::$state = ['key' => $key] + self::load($path, $pinned, $expected);
    }

    /**
     * @return array{problem: ?string, pairs: array<string, true>, pairList: list<array{0: string, 1: string}>, shas: array<string, true>}
     */
    private static function load(string $path, mixed $pinned, mixed $expected): array
    {
        $fail = fn (string $problem) => ['problem' => $problem, 'pairs' => [], 'pairList' => [], 'shas' => []];

        if (! is_string($pinned) || preg_match('/^[0-9a-f]{64}$/', $pinned) !== 1) {
            return $fail('no approved list: sha256 is not pinned in config/macfood.php');
        }
        if (! is_int($expected) || $expected < 1) {
            return $fail('expected_entries must be a positive integer');
        }
        if ($path === '' || ! is_file($path) || ! is_readable($path)) {
            return $fail('list file is missing or unreadable');
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            return $fail('list file cannot be read');
        }
        if (! hash_equals($pinned, hash('sha256', $bytes))) {
            return $fail('list file does not have the pinned sha256');
        }

        $data = json_decode($bytes, true);
        if (! is_array($data) || ($data['format'] ?? null) !== self::FORMAT || ! is_array($data['entries'] ?? null) || ! array_is_list($data['entries'])) {
            return $fail('list file is not in format '.self::FORMAT);
        }
        if (count($data['entries']) !== $expected) {
            return $fail('list has '.count($data['entries'])." entries, expected {$expected}");
        }

        $pairs = [];
        $pairList = [];
        $shas = [];
        foreach ($data['entries'] as $i => $entry) {
            $c = $entry['collection_hex'] ?? null;
            $s = $entry['source_slug_hex'] ?? null;
            $h = $entry['record_sha256'] ?? null;
            foreach ([$c, $s] as $hex) {
                if (! is_string($hex) || preg_match('/^(?:[0-9a-f]{2})+$/', $hex) !== 1) {
                    return $fail("entry {$i}: malformed hex key");
                }
            }
            if (! is_string($h) || preg_match('/^[0-9a-f]{64}$/', $h) !== 1) {
                return $fail("entry {$i}: malformed record_sha256");
            }
            $collection = hex2bin($c);
            $slug = hex2bin($s);
            $pairKey = self::pairKey($collection, $slug);
            if (isset($pairs[$pairKey])) {
                return $fail("entry {$i}: repeated (collection, source_slug)");
            }
            if (isset($shas[$h])) {
                return $fail("entry {$i}: repeated record_sha256");
            }
            $pairs[$pairKey] = true;
            $pairList[] = [$collection, $slug];
            $shas[$h] = true;
        }

        return ['problem' => null, 'pairs' => $pairs, 'pairList' => $pairList, 'shas' => $shas];
    }
}
