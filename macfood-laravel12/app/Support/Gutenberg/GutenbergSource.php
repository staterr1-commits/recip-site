<?php

namespace App\Support\Gutenberg;

use RuntimeException;

/**
 * The frozen Project Gutenberg selection: the book files, their manifest
 * (SHA-256 of every file) and the R4 decisions (one JSON line per candidate).
 * Opened read-only; every book file is checked against the manifest first.
 */
final class GutenbergSource
{
    /** @var array<string, array> pg_id => manifest entry */
    private array $books = [];

    /** @var array<string, list<string>> */
    private array $lines = [];

    private function __construct(private readonly string $dir, private readonly string $decisions, private readonly string $manifestSha, private readonly string $decisionsSha) {}

    public static function open(string $dir, string $manifestPath, string $decisionsPath): self
    {
        foreach ([$dir => 'is_dir', $manifestPath => 'is_file', $decisionsPath => 'is_file'] as $path => $fn) {
            if (! $fn($path) || ! is_readable($path)) {
                throw new RuntimeException("Not readable: {$path}");
            }
        }
        $self = new self(rtrim($dir, '/'), $decisionsPath, hash_file('sha256', $manifestPath), hash_file('sha256', $decisionsPath));
        foreach ((array) json_decode((string) file_get_contents($manifestPath), true) as $b) {
            $self->books[(string) $b['pg_id']] = $b;
        }
        if ($self->books === []) {
            throw new RuntimeException('Manifest has no books.');
        }

        return $self;
    }

    /** One value for both files, recorded with the batch and the integrity result. */
    public function fingerprint(): string
    {
        return hash('sha256', $this->manifestSha."\n".$this->decisionsSha);
    }

    public function manifestSha(): string
    {
        return $this->manifestSha;
    }

    public function decisionsSha(): string
    {
        return $this->decisionsSha;
    }

    public function book(string $pg): array
    {
        return $this->books[$pg] ?? throw new RuntimeException("Book {$pg} is not in the manifest.");
    }

    /** @return list<string> */
    public function lines(string $pg): array
    {
        if (! isset($this->lines[$pg])) {
            $book = $this->book($pg);
            $path = $this->dir.'/'.basename((string) $book['file']);
            if (! is_file($path) || ! hash_equals((string) $book['sha256'], (string) hash_file('sha256', $path))) {
                throw new RuntimeException("Book file {$book['file']} is missing or does not have the manifest SHA-256.");
            }
            $this->lines = [$pg => preg_split("/\r\n|\n|\r/", (string) file_get_contents($path))];
        }

        return $this->lines[$pg];
    }

    /** @return \Generator<int, array{0: array, 1: array, 2: list<string>}> */
    public function candidates(): \Generator
    {
        $fh = fopen($this->decisions, 'rb');
        try {
            while (($line = fgets($fh)) !== false) {
                $row = json_decode($line, true);
                if (is_array($row) && isset($row['pg_id'], $row['key'])) {
                    yield [$row, $this->book((string) $row['pg_id']), $this->lines((string) $row['pg_id'])];
                }
            }
        } finally {
            fclose($fh);
        }
        if (hash_file('sha256', $this->decisions) !== $this->decisionsSha) {
            throw new RuntimeException('Decisions file changed while reading.');
        }
    }
}
