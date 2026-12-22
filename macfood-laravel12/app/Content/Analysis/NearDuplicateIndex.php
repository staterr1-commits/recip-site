<?php

namespace App\Content\Analysis;

/**
 * Lexical near-duplicate detection across all sources: MinHash signatures
 * over word 3-grams of the normalised ingredients and steps, banded LSH to
 * find candidates, then the estimated Jaccard similarity. This is a lexical
 * proxy, not semantic similarity (that would need an embedding model and is
 * NOT VERIFIED). Deterministic: the same input gives the same result.
 */
final class NearDuplicateIndex
{
    /** @var array<string, list<string>> band bucket => keys */
    private array $buckets = [];

    /** @var array<string, list<int>> */
    private array $signatures = [];

    public function __construct(private readonly int $hashes = 64, private readonly int $bands = 16) {}

    public static function shingles(array $ingredients, array $steps): array
    {
        $text = mb_strtolower(implode(' ', array_merge($ingredients, $steps)));
        $words = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        $set = [];
        for ($i = 0, $n = count($words); $i + 2 < $n; $i++) {
            $set[$words[$i].' '.$words[$i + 1].' '.$words[$i + 2]] = true;
        }
        if ($set === [] && $words) {
            $set[implode(' ', $words)] = true;
        }

        return array_keys($set);
    }

    /**
     * One-permutation MinHash: each shingle's hash goes to one of $hashes
     * bins, each bin keeps its minimum, empty bins are filled from the next
     * filled bin (rotation densification). One hash per shingle, so the
     * whole corpus is signed in seconds; the similarity estimate stays an
     * estimate of the Jaccard similarity of the shingle sets.
     *
     * @return list<int>
     */
    public function signature(array $shingles): array
    {
        $sig = array_fill(0, $this->hashes, -1);
        foreach ($shingles as $s) {
            $h = crc32($s) ^ (crc32(strrev($s)) << 32);
            $bin = ($h & 0x7FFFFFFF) % $this->hashes;
            $v = ($h >> 7) & 0x7FFFFFFFFFFF;
            if ($sig[$bin] === -1 || $v < $sig[$bin]) {
                $sig[$bin] = $v;
            }
        }
        if (max($sig) === -1) {
            return $sig;
        }
        $original = $sig;
        for ($i = 0; $i < $this->hashes; $i++) {
            for ($j = 1; $sig[$i] === -1; $j++) {
                $n = $original[($i + $j) % $this->hashes];
                if ($n !== -1) {
                    $sig[$i] = $n + $j * 0x1000000000000; // offset by the distance, as in rotation densification
                }
            }
        }

        return $sig;
    }

    public static function pack(array $sig): string
    {
        return base64_encode(pack('J*', ...$sig));
    }

    public static function unpack(string $packed): array
    {
        return array_values(unpack('J*', base64_decode($packed)));
    }

    public function add(string $key, array $signature): void
    {
        $this->signatures[$key] = $signature;
        $rows = intdiv($this->hashes, $this->bands);
        for ($band = 0; $band < $this->bands; $band++) {
            $this->buckets[$band.':'.md5(implode(',', array_slice($signature, $band * $rows, $rows)))][] = $key;
        }
    }

    public static function similarity(array $x, array $y): float
    {
        $same = 0;
        foreach ($x as $i => $v) {
            if ($v === $y[$i]) {
                $same++;
            }
        }

        return $same / max(1, count($x));
    }

    /**
     * Best match for every key among all keys added, earlier keys preferred.
     *
     * @return array<string, array{key: string, similarity: float}>
     */
    public function bestMatches(float $min): array
    {
        $candidates = [];
        foreach ($this->buckets as $keys) {
            if (count($keys) < 2 || count($keys) > 200) {
                continue; // a huge bucket is a generic signature (e.g. empty text), not evidence
            }
            foreach ($keys as $k) {
                foreach ($keys as $other) {
                    if ($other !== $k) {
                        $candidates[$k][$other] = true;
                    }
                }
            }
        }
        $order = array_flip(array_keys($this->signatures));
        $best = [];
        foreach ($candidates as $k => $others) {
            foreach (array_keys($others) as $o) {
                $s = self::similarity($this->signatures[$k], $this->signatures[$o]);
                if ($s < $min) {
                    continue;
                }
                $cur = $best[$k] ?? null;
                if ($cur === null || $s > $cur['similarity'] || ($s === $cur['similarity'] && $order[$o] < $order[$cur['key']])) {
                    $best[$k] = ['key' => (string) $o, 'similarity' => round($s, 3)];
                }
            }
        }

        return $best;
    }

    public function count(): int
    {
        return count($this->signatures);
    }
}
