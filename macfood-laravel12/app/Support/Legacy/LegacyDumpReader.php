<?php

namespace App\Support\Legacy;

use RuntimeException;

/**
 * Reads rows of the `recipes` table from the legacy MacFood MariaDB dump.
 *
 * The file is opened read-only and is never written to.
 */
class LegacyDumpReader
{
    public const COLUMNS = [
        'id', 'external_id', 'title', 'category', 'area', 'thumb',
        'ingredients', 'instructions', 'created_at',
    ];

    public function __construct(private string $path)
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException("Dump file is not readable: {$path}");
        }
    }

    public function sha256(): string
    {
        return hash_file('sha256', $this->path);
    }

    /**
     * @return list<array<string, string|null>>
     */
    public function rows(): array
    {
        $handle = fopen($this->path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Cannot open dump: {$this->path}");
        }

        $rows = [];
        $inRecipes = false;
        $lineNo = 0;

        try {
            while (($line = fgets($handle)) !== false) {
                $lineNo++;
                if (str_starts_with($line, 'INSERT INTO `recipes` VALUES')) {
                    $inRecipes = true;

                    continue;
                }
                if ($inRecipes && str_starts_with($line, '(')) {
                    $values = $this->parseTuple(rtrim($line, "\r\n"), $lineNo);
                    if (count($values) !== count(self::COLUMNS)) {
                        throw new RuntimeException("Line {$lineNo}: expected ".count(self::COLUMNS).' values, got '.count($values));
                    }
                    $rows[] = array_combine(self::COLUMNS, $values);
                    if (str_ends_with(rtrim($line), ';')) {
                        $inRecipes = false;
                    }
                }
            }
        } finally {
            fclose($handle);
        }

        return $rows;
    }

    /**
     * Parses one MySQL value tuple such as (1,'a\'b',NULL).
     *
     * @return list<string|null>
     */
    private function parseTuple(string $s, int $lineNo): array
    {
        $escapes = ['n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0", 'Z' => "\x1A", 'b' => "\x08"];
        $values = [];
        $len = strlen($s);
        $i = 1;

        while ($i < $len) {
            $c = $s[$i];
            if ($c === "'") {
                $i++;
                $buf = '';
                while (true) {
                    if ($i >= $len) {
                        throw new RuntimeException("Line {$lineNo}: unterminated string");
                    }
                    $c = $s[$i];
                    if ($c === '\\') {
                        $next = $s[$i + 1];
                        $buf .= $escapes[$next] ?? $next;
                        $i += 2;
                    } elseif ($c === "'") {
                        if (($s[$i + 1] ?? '') === "'") {
                            $buf .= "'";
                            $i += 2;
                        } else {
                            $i++;
                            break;
                        }
                    } else {
                        $buf .= $c;
                        $i++;
                    }
                }
                $values[] = $buf;
            } elseif ($c === ',' || $c === ' ') {
                $i++;
            } elseif ($c === ')') {
                break;
            } else {
                $j = $i;
                while ($j < $len && $s[$j] !== ',' && $s[$j] !== ')') {
                    $j++;
                }
                $token = substr($s, $i, $j - $i);
                $values[] = $token === 'NULL' ? null : $token;
                $i = $j;
            }
        }

        return $values;
    }

    /**
     * Splits a legacy ingredients block ("qty — name" per line) into parts.
     *
     * @return list<array{position:int, raw:string, quantity:?string, name:string}>
     */
    public static function splitIngredients(?string $block): array
    {
        $items = [];
        $position = 0;
        foreach (explode("\n", (string) $block) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $position++;
            $parts = explode(' — ', $line, 2);
            if (count($parts) === 2 && trim($parts[1]) !== '') {
                $quantity = trim($parts[0]) === '' ? null : trim($parts[0]);
                $name = trim($parts[1]);
            } else {
                $quantity = null;
                $name = trim(ltrim($line, '— '));
            }
            $items[] = ['position' => $position, 'raw' => $line, 'quantity' => $quantity, 'name' => $name];
        }

        return $items;
    }
}
