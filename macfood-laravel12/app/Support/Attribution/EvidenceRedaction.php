<?php

namespace App\Support\Attribution;

use RuntimeException;

/**
 * Redaction rule r1 for archive.org metadata evidence (variant 3, decision Р-A;
 * final r1 of 2026-12-17: also the staff login "scanner-<login>" inside
 * "copyright-evidence", the rest of that text kept).
 *
 * The original archive.org records name archive.org staff (e-mail addresses
 * and names). They are kept outside Git; Git holds a redacted copy
 * "ia_<id>.r1.redacted.json" and a manifest that pins the SHA-256 of both the
 * original and the copy. A copy is never the original record: it says so in
 * its "_macfood_redaction" block.
 *
 * The rule is deterministic: the same original always gives the same bytes,
 * so a copy can be checked against an original by reproducing it.
 *
 * Status of an original is only one of "verified", "mismatch" or
 * "not_available". "not_available" never counts as a successful check.
 */
final class EvidenceRedaction
{
    public const RULE_VERSION = 'r1';

    public const PLACEHOLDER = '[REDACTED-r1]';

    public const STATUS = 'REDACTED COPY — NOT THE ORIGINAL archive.org RECORD';

    public const ORIGINAL_LOCATION = 'outside Git: MACFOOD full backup 2026-12-15 and evidence originals archive EVIDENCE_ORIGINALS_v3_2026-12-15';

    public const MANIFEST = 'REDACTION_MANIFEST.r1.json';

    public const PINS = 'REDACTION_MANIFESTS.sha256';

    public const BLOCK = '_macfood_redaction';

    /** Keys whose whole value is replaced, wherever they occur. */
    public const KEYS = ['uploader', 'operator', 'updater', 'republisher', 'republisher_operator', 'curation', 'copyright-evidence-operator'];

    public const EMAIL = '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/';

    /** Keys in which only a staff login "scanner-<login>" is replaced; the rest of the text is evidence and stays. */
    public const FRAGMENT_KEYS = ['copyright-evidence'];

    public const LOGIN = '/scanner-[A-Za-z0-9._-]+/';

    public const VERIFIED = 'verified';

    public const MISMATCH = 'mismatch';

    public const NOT_AVAILABLE = 'not_available';

    private const JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /** The exact text of rule r1; its SHA-256 is recorded in the manifest. */
    public static function ruleText(): string
    {
        return "MacFood evidence redaction rule r1\n"
            ."1. Input: an archive.org metadata record (JSON object), decoded with key order kept.\n"
            .'2. The whole value of every key named '.implode(', ', self::KEYS).", at any depth, is replaced by the string \"".self::PLACEHOLDER."\".\n"
            .'3. In a string value of a key named '.implode(', ', self::FRAGMENT_KEYS).', only each fragment matching '.self::LOGIN.' is replaced by "'.self::PLACEHOLDER."\"; the rest of the text is kept.\n"
            ."4. Any other string value that contains an e-mail address is replaced as a whole by the same string.\n"
            ."5. No other value, key or key order is changed.\n"
            .'6. A first key "'.self::BLOCK.'" is added: status "'.self::STATUS."\", original_file, original_sha256, redacted_keys (paths of values replaced as a whole, in document order), redacted_fragments (paths of values in which fragments were replaced, in document order), rule_version \"r1\", rule_sha256, original_location.\n"
            ."7. Output: JSON, UTF-8, pretty printed with 4 spaces, unescaped slashes and unicode, one final newline.\n"
            ."8. File name: ia_<id>.json becomes ia_<id>.r1.redacted.json.\n";
    }

    public static function ruleSha256(): string
    {
        return hash('sha256', self::ruleText());
    }

    public static function redactedName(string $originalFile): string
    {
        if (! preg_match('/^(ia_[A-Za-z0-9_-]+)\.json$/', $originalFile, $m)) {
            throw new RuntimeException("Not an archive.org evidence file name: {$originalFile}");
        }

        return $m[1].'.'.self::RULE_VERSION.'.redacted.json';
    }

    /**
     * Applies rule r1 to the bytes of an original.
     *
     * @return array{bytes: string, redacted_keys: list<string>, redacted_fragments: list<string>, removed_values: list<string>}
     */
    public static function redact(string $originalBytes, string $originalFile): array
    {
        $doc = json_decode($originalBytes, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($doc) || array_is_list($doc)) {
            throw new RuntimeException("Not a JSON object: {$originalFile}");
        }
        $paths = [];
        $fragments = [];
        $removed = [];
        $redacted = self::walk($doc, '', $paths, $fragments, $removed);

        $out = [self::BLOCK => [
            'status' => self::STATUS,
            'original_file' => $originalFile,
            'original_sha256' => hash('sha256', $originalBytes),
            'redacted_keys' => $paths,
            'redacted_fragments' => $fragments,
            'rule_version' => self::RULE_VERSION,
            'rule_sha256' => self::ruleSha256(),
            'original_location' => self::ORIGINAL_LOCATION,
        ]] + $redacted;

        return ['bytes' => json_encode($out, self::JSON)."\n", 'redacted_keys' => $paths, 'redacted_fragments' => $fragments, 'removed_values' => $removed];
    }

    /**
     * @param  list<string>  $paths
     * @param  list<string>  $fragments
     * @param  list<string>  $removed
     */
    private static function walk(array $node, string $prefix, array &$paths, array &$fragments, array &$removed): array
    {
        $list = array_is_list($node);
        foreach ($node as $key => $value) {
            $path = $list ? "{$prefix}[{$key}]" : ($prefix === '' ? (string) $key : "{$prefix}.{$key}");
            if (! $list && in_array((string) $key, self::KEYS, true)) {
                $paths[] = $path;
                array_push($removed, ...self::strings($value));
                $node[$key] = self::PLACEHOLDER;
            } elseif (! $list && in_array((string) $key, self::FRAGMENT_KEYS, true) && is_string($value) && preg_match_all(self::LOGIN, $value, $found)) {
                $fragments[] = $path;
                array_push($removed, ...$found[0]);
                $node[$key] = self::redactFragments($value);
            } elseif (is_array($value)) {
                $node[$key] = self::walk($value, $path, $paths, $fragments, $removed);
            } elseif (is_string($value) && preg_match(self::EMAIL, $value)) {
                $paths[] = $path;
                $removed[] = $value;
                $node[$key] = self::PLACEHOLDER;
            }
        }

        return $node;
    }

    public static function redactFragments(string $value): string
    {
        return (string) preg_replace(self::LOGIN, self::PLACEHOLDER, $value);
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        if (is_array($value)) {
            return array_merge([], ...array_map(self::strings(...), array_values($value)));
        }

        return is_scalar($value) ? [(string) $value] : [];
    }

    /**
     * Manifest bytes for a list of entries (deterministic).
     *
     * @param  list<array<string, mixed>>  $entries
     */
    public static function manifestBytes(string $evidenceDir, array $entries): string
    {
        return json_encode([
            'manifest' => self::MANIFEST,
            'status' => 'Released manifest. Never edited: a new rule gives a new manifest file.',
            'rule_version' => self::RULE_VERSION,
            'rule_sha256' => self::ruleSha256(),
            'evidence_dir' => $evidenceDir,
            'original_location' => self::ORIGINAL_LOCATION,
            'entries' => $entries,
        ], self::JSON)."\n";
    }

    /** @return array<string, mixed> one manifest entry */
    public static function manifestEntry(string $originalFile, string $originalSha256, string $copyBytes, array $redactedKeys, array $redactedFragments): array
    {
        return [
            'original_file' => $originalFile,
            'original_sha256' => $originalSha256,
            'redacted_file' => self::redactedName($originalFile),
            'redacted_sha256' => hash('sha256', $copyBytes),
            'rule_version' => self::RULE_VERSION,
            'redacted_keys' => $redactedKeys,
            'redacted_fragments' => $redactedFragments,
            'rule_sha256' => self::ruleSha256(),
        ];
    }

    /**
     * Reads the pinned manifests of an evidence directory. Every manifest
     * listed in REDACTION_MANIFESTS.sha256 must match its pinned SHA-256.
     *
     * @return array<string, array<string, mixed>> entries by original file name
     */
    public static function loadPinnedManifests(string $dir): array
    {
        $pins = $dir.'/'.self::PINS;
        if (! is_file($pins)) {
            return [];
        }
        $entries = [];
        foreach (file($pins, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if (! preg_match('/^([0-9a-f]{64})  (REDACTION_MANIFEST\.r[0-9]+\.json)$/', $line, $m)) {
                throw new RuntimeException("Bad line in {$pins}: {$line}");
            }
            $path = $dir.'/'.$m[2];
            if (! is_file($path) || hash_file('sha256', $path) !== $m[1]) {
                throw new RuntimeException("Redaction manifest missing or changed: {$m[2]}");
            }
            $manifest = json_decode((string) file_get_contents($path), true);
            if (! is_array($manifest) || ($manifest['rule_version'] ?? null) !== self::RULE_VERSION || ! is_array($manifest['entries'] ?? null)) {
                throw new RuntimeException("Unsupported redaction manifest: {$m[2]}");
            }
            foreach ($manifest['entries'] as $entry) {
                if (($entry['rule_version'] ?? null) !== self::RULE_VERSION || ($entry['rule_sha256'] ?? null) !== self::ruleSha256()) {
                    throw new RuntimeException("Redaction rule of {$m[2]} differs from rule r1 in code");
                }
                if (($entry['redacted_file'] ?? null) !== self::redactedName((string) ($entry['original_file'] ?? ''))) {
                    throw new RuntimeException("Unexpected redacted file name in {$m[2]}");
                }
                $entries[$entry['original_file']] = $entry + ['manifest' => $m[2]];
            }
        }

        return $entries;
    }

    /**
     * Checks a redacted copy without the original: its SHA-256, its marker
     * block, the replaced keys and the absence of e-mail addresses.
     */
    public static function checkCopy(string $dir, array $entry): void
    {
        $path = $dir.'/'.$entry['redacted_file'];
        if (! is_file($path) || hash_file('sha256', $path) !== $entry['redacted_sha256']) {
            throw new RuntimeException("Evidence file missing or changed: {$entry['redacted_file']}");
        }
        $bytes = (string) file_get_contents($path);
        $doc = json_decode($bytes, true);
        $block = is_array($doc) ? ($doc[self::BLOCK] ?? null) : null;
        if (! is_array($block) || array_key_first($doc) !== self::BLOCK || ! str_starts_with((string) ($block['status'] ?? ''), 'REDACTED COPY')) {
            throw new RuntimeException("Redacted copy has no REDACTED COPY marker: {$entry['redacted_file']}");
        }
        foreach (['original_file', 'original_sha256', 'redacted_keys', 'redacted_fragments', 'rule_version', 'rule_sha256'] as $field) {
            if (($block[$field] ?? null) !== $entry[$field]) {
                throw new RuntimeException("Redacted copy and manifest differ ({$field}): {$entry['redacted_file']}");
            }
        }
        unset($doc[self::BLOCK]);
        foreach ($entry['redacted_keys'] as $keyPath) {
            if (self::valueAt($doc, $keyPath) !== self::PLACEHOLDER) {
                throw new RuntimeException("Value at {$keyPath} is not redacted: {$entry['redacted_file']}");
            }
        }
        foreach ($entry['redacted_fragments'] as $keyPath) {
            if (! str_contains((string) self::valueAt($doc, $keyPath), self::PLACEHOLDER)) {
                throw new RuntimeException("Value at {$keyPath} is not redacted: {$entry['redacted_file']}");
            }
        }
        if (preg_match(self::EMAIL, $bytes) || preg_match(self::LOGIN, $bytes)) {
            throw new RuntimeException("Redacted copy contains an e-mail address or a staff login: {$entry['redacted_file']}");
        }
    }

    /**
     * Status of an original: "not_available" if it is not on disk,
     * "verified" only if its SHA-256 matches and rule r1 reproduces the copy
     * byte for byte with the same replaced keys and every other value equal.
     */
    public static function originalStatus(string $originalPath, array $entry, string $copyDir): string
    {
        if (! is_file($originalPath)) {
            return self::NOT_AVAILABLE;
        }
        $original = (string) file_get_contents($originalPath);
        if (hash('sha256', $original) !== $entry['original_sha256']) {
            return self::MISMATCH;
        }
        $copy = (string) @file_get_contents($copyDir.'/'.$entry['redacted_file']);
        try {
            $result = self::redact($original, $entry['original_file']);
        } catch (\Throwable) {
            return self::MISMATCH;
        }
        if ($result['bytes'] !== $copy || $result['redacted_keys'] !== $entry['redacted_keys'] || $result['redacted_fragments'] !== $entry['redacted_fragments']) {
            return self::MISMATCH;
        }
        $copyDoc = json_decode($copy, true);
        unset($copyDoc[self::BLOCK]);
        if (! self::sameOutside(json_decode($original, true), $copyDoc, $entry['redacted_keys'], $entry['redacted_fragments'], '')) {
            return self::MISMATCH;
        }
        foreach ($result['removed_values'] as $value) {
            if (mb_strlen($value) >= 4 && $value !== self::PLACEHOLDER && str_contains($copy, json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))) {
                return self::MISMATCH;
            }
        }

        return self::VERIFIED;
    }

    /** Every value outside the redacted paths is equal, keys and their order included. */
    private static function sameOutside(mixed $original, mixed $copy, array $redacted, array $fragments, string $prefix): bool
    {
        if (! is_array($original) || ! is_array($copy)) {
            return $original === $copy;
        }
        if (array_keys($original) !== array_keys($copy)) {
            return false;
        }
        $list = array_is_list($original);
        foreach ($original as $key => $value) {
            $path = $list ? "{$prefix}[{$key}]" : ($prefix === '' ? (string) $key : "{$prefix}.{$key}");
            if (in_array($path, $redacted, true)) {
                if ($copy[$key] !== self::PLACEHOLDER) {
                    return false;
                }

                continue;
            }
            if (in_array($path, $fragments, true)) {
                if (! is_string($value) || $copy[$key] !== self::redactFragments($value)) {
                    return false;
                }

                continue;
            }
            if (! self::sameOutside($value, $copy[$key], $redacted, $fragments, $path)) {
                return false;
            }
        }

        return true;
    }

    private static function valueAt(array $doc, string $path): mixed
    {
        $node = $doc;
        foreach (preg_split('/\.|(?=\[)/', $path) as $part) {
            $key = preg_match('/^\[(\d+)\]$/', $part, $m) ? (int) $m[1] : $part;
            if (! is_array($node) || ! array_key_exists($key, $node)) {
                return null;
            }
            $node = $node[$key];
        }

        return $node;
    }
}
