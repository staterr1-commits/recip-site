<?php

namespace App\Support\Integrity;

use App\Models\ArchiveRecipe;
use App\Models\Recipe;
use App\Support\Archive\ArchiveZipReader;
use App\Support\Gutenberg\GutenbergRecord;
use App\Support\Gutenberg\GutenbergSource;
use App\Support\Legacy\LegacyDumpReader;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The only writer of integrity_status = "ok" | "failed".
 *
 * A record is "ok" when every checked field of its content is identical to the
 * audited source it was imported from:
 *  - archive_recipes: the open-recipe-archive zip whose SHA-256 is pinned in
 *    config/archive_pilot.php (expected_sha256);
 *  - recipes (legacy): the legacy SQL dump, whose SHA-256 must be given by the
 *    person running the check.
 *
 * Fail-closed: an unknown or changed source file refuses the whole check
 * (nothing is written); a record that is not in the source, or differs in
 * any checked field, is "failed". The comparison is the same field by field
 * comparison as macfood:archive-pilot-verify / macfood:verify-legacy, reduced
 * to a SHA-256 fingerprint per record so that large sources fit in memory.
 * updated_at is not touched: integrity is a check, not a content change.
 */
final class IntegrityChecker
{
    /**
     * @return array{source_sha256: string, checked: int, ok: int, failed: int, not_in_source: int, written: bool, failed_ids: list<int>}
     */
    public function checkArchive(string $zipPath, bool $write): array
    {
        $reader = new ArchiveZipReader($zipPath);
        $sha = $reader->sha256();
        $expected = config('archive_pilot.expected_sha256');
        if (! is_string($expected) || ! hash_equals($expected, $sha)) {
            throw new RuntimeException("Archive sha256 {$sha} is not the audited archive (config archive_pilot.expected_sha256).");
        }

        $source = [];
        foreach ($reader->records() as $rec) {
            $source[$rec['collection']."\n".($rec['data']['slug'] ?? '')] = self::fingerprint(ArchiveRecipe::integrityValuesFromArchive($rec));
        }
        if ($reader->sha256() !== $sha) {
            throw new RuntimeException('Archive file changed while reading.');
        }

        // Records imported from other sources (Project Gutenberg) are checked
        // against their own source by checkGutenberg().
        return $this->compare(ArchiveRecipe::query()->where('origin_type', ArchiveRecipe::ORIGIN_ARCHIVE)
            ->select(array_merge(['id', 'updated_at'], ArchiveRecipe::INTEGRITY_COLUMNS)),
            fn (ArchiveRecipe $r) => $r->collection."\n".$r->source_slug,
            fn (ArchiveRecipe $r) => self::fingerprint($r->integrityValues()),
            $source, 'archive_recipes', $sha, $write);
    }

    /**
     * Every Project Gutenberg record against the frozen books: book file
     * SHA-256 = manifest, span = the book's lines, span SHA-256 = record,
     * and every integrity column plus the shown title = what the import writes.
     */
    public function checkGutenberg(string $booksDir, string $manifestPath, string $decisionsPath, bool $write): array
    {
        $src = GutenbergSource::open($booksDir, $manifestPath, $decisionsPath);
        $source = [];
        foreach ($src->candidates() as [$row, $book, $lines]) {
            if (GutenbergRecord::refusal($row, $lines) === null) {
                $source[GutenbergRecord::COLLECTION."\n".GutenbergRecord::slug($row)] =
                    self::fingerprint(array_merge(GutenbergRecord::integrityValues($row, $book), [GutenbergRecord::cleanTitle((string) $row['title_original'])]));
            }
        }

        return $this->compare(ArchiveRecipe::query()->where('origin_type', ArchiveRecipe::ORIGIN_GUTENBERG)
            ->select(array_merge(['id', 'updated_at', 'title'], ArchiveRecipe::INTEGRITY_COLUMNS)),
            fn (ArchiveRecipe $r) => $r->collection."\n".$r->source_slug,
            fn (ArchiveRecipe $r) => self::fingerprint(array_merge($r->integrityValues(), [$r->title])),
            $source, 'archive_recipes', $src->fingerprint(), $write);
    }

    /**
     * @return array{source_sha256: string, checked: int, ok: int, failed: int, not_in_source: int, written: bool, failed_ids: list<int>}
     */
    public function checkLegacy(string $dumpPath, string $expectedSha256, bool $write): array
    {
        $reader = new LegacyDumpReader($dumpPath);
        $sha = $reader->sha256();
        if (preg_match('/^[0-9a-f]{64}$/', $expectedSha256) !== 1 || ! hash_equals($expectedSha256, $sha)) {
            throw new RuntimeException("Dump sha256 {$sha} is not the expected dump.");
        }

        $source = [];
        foreach ($reader->rows() as $row) {
            $lines = array_values(array_filter(explode("\n", (string) $row['ingredients']), fn ($l) => trim($l) !== ''));
            $source[(string) (int) $row['id']] = self::fingerprint([
                $row['external_id'], $row['title'], self::name($row['category']), self::name($row['area']),
                ($row['thumb'] ?? '') !== '' ? $row['thumb'] : null, $row['ingredients'], $lines, $row['instructions'], $row['created_at'],
            ]);
        }
        if ($reader->sha256() !== $sha) {
            throw new RuntimeException('Dump file changed while reading.');
        }

        return $this->compare(Recipe::query()->whereNotNull('legacy_id')->with(['category:id,name', 'cuisine:id,name', 'ingredients']),
            fn (Recipe $r) => (string) $r->legacy_id,
            fn (Recipe $r) => self::fingerprint([
                $r->external_id, $r->title, $r->category?->name, $r->cuisine?->name, $r->image_url, $r->ingredients_raw,
                $r->ingredients->pluck('raw')->all(), $r->instructions, $r->legacy_created_at?->format('Y-m-d H:i:s'),
            ]),
            $source, 'recipes', $sha, $write);
    }

    /**
     * @param  array<string, string>  $source  key => fingerprint
     * @return array{source_sha256: string, checked: int, ok: int, failed: int, not_in_source: int, written: bool, failed_ids: list<int>}
     */
    private function compare($query, callable $key, callable $fingerprint, array $source, string $table, string $sha, bool $write): array
    {
        $ok = [];
        $failed = [];
        $notInSource = 0;
        $seen = [];
        foreach ($query->lazyById(500) as $record) {
            $seen[(int) $record->id] = (string) $record->getRawOriginal('updated_at');
            $expected = $source[$key($record)] ?? null;
            if ($expected === null) {
                $notInSource++;
                $failed[] = (int) $record->id;
            } elseif (hash_equals($expected, $fingerprint($record))) {
                $ok[] = (int) $record->id;
            } else {
                $failed[] = (int) $record->id;
            }
        }

        // A record saved after it was read (its save reset integrity to
        // "unchecked") is not written: the result would describe old content.
        $changed = [];
        if ($write) {
            DB::transaction(function () use ($table, $ok, $failed, $seen, &$changed) {
                $now = now();
                foreach (['ok' => $ok, 'failed' => $failed] as $status => $ids) {
                    foreach (array_chunk($ids, 500) as $chunk) {
                        $current = DB::table($table)->whereIn('id', $chunk)->lockForUpdate()->pluck('updated_at', 'id');
                        $same = array_values(array_filter($chunk, fn (int $id) => isset($current[$id]) && (string) $current[$id] === $seen[$id]));
                        array_push($changed, ...array_diff($chunk, $same));
                        if ($same !== []) {
                            DB::table($table)->whereIn('id', $same)->update(['integrity_status' => $status, 'integrity_checked_at' => $now]);
                        }
                    }
                }
            });
        }

        return [
            'source_sha256' => $sha,
            'checked' => count($ok) + count($failed),
            'ok' => count($ok),
            'failed' => count($failed),
            'not_in_source' => $notInSource,
            'written' => $write,
            'changed_during_check' => array_values($changed),
            'failed_ids' => $failed,
        ];
    }

    private static function name(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * @param  list<mixed>  $fields
     */
    private static function fingerprint(array $fields): string
    {
        return hash('sha256', json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
