<?php

namespace App\Content\Registry;

/**
 * The 196 demonstration records (DEC-02) as listed in DEMO_196_KEYS.csv
 * (DEC-17: kept outside Git; SHA-256 recorded in history/INDEX.md and pinned
 * in config/content_pipeline.php). Used by the registry as a label only:
 * a listed record is REJECTED_WITH_REASON and never drafted. It does not
 * replace the publication gate's own demo block (DemoBlocklist), which stays
 * fail-closed until the owner approves its list.
 *
 * When the file is missing, has another hash or another number of keys, the
 * list is unavailable and the registry says so (it never guesses).
 */
final class DemoKeys
{
    /** @param array<string, true> $pairs  @param array<string, true> $hashes */
    private function __construct(public readonly ?string $unavailable, private readonly array $pairs, private readonly array $hashes, public readonly ?string $sha256) {}

    public static function load(?string $path, ?string $pinned, int $expected): self
    {
        if (! $path || ! is_readable($path)) {
            return new self('file not configured or not readable', [], [], null);
        }
        $sha = hash_file('sha256', $path);
        if ($pinned === null || ! hash_equals($pinned, $sha)) {
            return new self('SHA-256 differs from the pinned value', [], [], $sha);
        }
        $pairs = $hashes = [];
        $fh = fopen($path, 'rb');
        $head = fgetcsv($fh, escape: '');
        $col = array_flip((array) $head);
        while (($row = fgetcsv($fh, escape: '')) !== false) {
            if (! isset($row[$col['collection']], $row[$col['source_slug']])) {
                continue;
            }
            $pairs[$row[$col['collection']].'/'.$row[$col['source_slug']]] = true;
            if (! empty($row[$col['record_sha256_in_import']])) {
                $hashes[$row[$col['record_sha256_in_import']]] = true;
            }
        }
        fclose($fh);
        if (count($pairs) !== $expected) {
            return new self('expected '.$expected.' keys, found '.count($pairs), [], [], $sha);
        }

        return new self(null, $pairs, $hashes, $sha);
    }

    public function matches(string $collection, string $slug, string $recordSha256): bool
    {
        return isset($this->pairs[$collection.'/'.$slug]) || isset($this->hashes[$recordSha256]);
    }

    public function count(): int
    {
        return count($this->pairs);
    }
}
