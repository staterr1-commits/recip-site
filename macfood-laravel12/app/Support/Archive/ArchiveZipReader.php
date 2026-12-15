<?php

namespace App\Support\Archive;

use Generator;
use RuntimeException;
use ZipArchive;

/**
 * Reads open-recipe-archive.zip without modifying it: the file is opened
 * with ZipArchive::RDONLY and nothing is ever written back.
 */
final class ArchiveZipReader
{
    public const IMPORT = 'import';

    public const EXCLUDED = 'excluded';

    public const DEFERRED = 'deferred';

    private const JSONL = '#^(?<root>.*?)collections/(?<collection>[^/]+)/recipes\.jsonl$#';

    public function __construct(private readonly string $path)
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException("Archive not found or not readable: {$path}");
        }
    }

    public function path(): string
    {
        return $this->path;
    }

    public function sha256(): string
    {
        return hash_file('sha256', $this->path);
    }

    /**
     * Decide what happens to a source. Excluded wins over everything; a
     * source that is not explicitly allowed is deferred.
     *
     * @param  array{allowed: array<string, array>, excluded: list<string>}  $selection
     */
    public static function classify(array $selection, string $collection, string $sourceTitle): string
    {
        $key = $collection.'|'.$sourceTitle;

        if (in_array($key, $selection['excluded'], true)) {
            return self::EXCLUDED;
        }

        return array_key_exists($key, $selection['allowed']) ? self::IMPORT : self::DEFERRED;
    }

    /**
     * Every recipe of every collection, in archive order.
     *
     * @return Generator<int, array{collection: string, line: int, raw: string, sha256: string, data: array, md_path: string, md: string|false}>
     */
    public function records(): Generator
    {
        $zip = new ZipArchive;
        $result = $zip->open($this->path, ZipArchive::RDONLY);
        if ($result !== true) {
            throw new RuntimeException("Cannot open archive (ZipArchive error {$result}): {$this->path}");
        }

        try {
            $files = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (preg_match(self::JSONL, $name, $m)) {
                    $files[$name] = $m;
                }
            }
            ksort($files);

            if ($files === []) {
                throw new RuntimeException('No collections/*/recipes.jsonl found in archive.');
            }

            foreach ($files as $name => $m) {
                $content = $zip->getFromName($name);
                if ($content === false) {
                    throw new RuntimeException("Cannot read {$name} from archive.");
                }

                $lineNo = 0;
                foreach (preg_split('/\n/', $content) as $raw) {
                    $lineNo++;
                    if (trim($raw) === '') {
                        continue;
                    }

                    $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                    $mdPath = $m['root'].'collections/'.$m['collection'].'/recipes/'.($data['slug'] ?? '').'.md';

                    yield [
                        'collection' => $m['collection'],
                        'line' => $lineNo,
                        'raw' => $raw,
                        'sha256' => hash('sha256', $raw),
                        'data' => $data,
                        'md_path' => substr($mdPath, strlen($m['root'])),
                        'md' => $zip->getFromName($mdPath),
                    ];
                }
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Split a recipe body into ingredient lines and steps for display.
     * The body itself is always stored verbatim as well.
     *
     * @return array{ingredients: list<string>, directions: list<string>, anomalies: list<string>}
     */
    public static function parseBody(string $body): array
    {
        $sections = [];
        $current = null;
        foreach (preg_split('/\R/u', $body) as $line) {
            if (preg_match('/^##\s+(.+?)\s*$/u', $line, $m)) {
                $current = $m[1];
                $sections[$current] = [];

                continue;
            }
            if ($current !== null && trim($line) !== '') {
                $sections[$current][] = $line;
            }
        }

        $ingredients = [];
        $directions = [];
        $anomalies = [];

        if (! isset($sections['Ingredients'])) {
            $anomalies[] = 'missing "## Ingredients"';
        }
        foreach ($sections['Ingredients'] ?? [] as $line) {
            if (str_starts_with($line, '- ')) {
                $ingredients[] = substr($line, 2);
            } else {
                $ingredients[] = $line;
                $anomalies[] = 'ingredient line without "- "';
            }
        }

        if (! isset($sections['Directions'])) {
            $anomalies[] = 'missing "## Directions"';
        }
        foreach ($sections['Directions'] ?? [] as $line) {
            if (preg_match('/^\d+\.\s+(.*)$/su', $line, $m)) {
                $directions[] = $m[1];
            } else {
                $directions[] = $line;
                $anomalies[] = 'direction line without "N. "';
            }
        }

        return ['ingredients' => $ingredients, 'directions' => $directions, 'anomalies' => $anomalies];
    }
}
