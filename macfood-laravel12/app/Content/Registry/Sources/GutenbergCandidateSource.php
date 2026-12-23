<?php

namespace App\Content\Registry\Sources;

use App\Content\Registry\SourceItem;
use App\Models\ArchiveRecipe;
use App\Models\ContentRegistryEntry as E;

/**
 * Recipe candidates parsed (R3) and judged (R4) from 52 frozen Project
 * Gutenberg books. Read from files only. Candidates imported into the
 * catalogue (content:gutenberg-import) are registered as archive records
 * and marked here as duplicates of them, so nothing is counted twice. The R4 verdict sets the base status;
 * every candidate keeps its exact source span and SHA-256.
 */
final class GutenbergCandidateSource implements Source
{
    /** @var array<string, array>|null */
    private ?array $books = null;

    /** @var array<string, int>|null key => byte offset of its line (built once, for item()) */
    private ?array $offsets = null;

    public function __construct(private readonly ?string $decisions, private readonly ?string $manifest) {}

    public function type(): string
    {
        return E::GUTENBERG;
    }

    public function unavailable(): ?string
    {
        foreach (['decisions' => $this->decisions, 'manifest' => $this->manifest] as $name => $path) {
            if (! $path || ! is_readable($path)) {
                return "{$name} file not configured or not readable";
            }
        }

        return null;
    }

    public function items(): iterable
    {
        $fh = fopen((string) $this->decisions, 'rb');
        try {
            while (($line = fgets($fh)) !== false) {
                $row = json_decode($line, true);
                if (is_array($row)) {
                    yield $this->make($row);
                }
            }
        } finally {
            fclose($fh);
        }
    }

    public function item(string $key): ?SourceItem
    {
        $fh = fopen((string) $this->decisions, 'rb');
        try {
            if ($this->offsets === null) {
                $this->offsets = [];
                $pos = 0;
                while (($line = fgets($fh)) !== false) {
                    $row = json_decode($line, true);
                    if (is_array($row) && isset($row['key'])) {
                        $this->offsets[(string) $row['key']] = $pos;
                    }
                    $pos = ftell($fh);
                }
            }
            if (! isset($this->offsets[$key])) {
                return null;
            }
            fseek($fh, $this->offsets[$key]);
            $row = json_decode((string) fgets($fh), true);

            return is_array($row) ? $this->make($row) : null;
        } finally {
            fclose($fh);
        }
    }

    private function book(string $pg): array
    {
        if ($this->books === null) {
            $this->books = [];
            foreach ((array) json_decode((string) file_get_contents((string) $this->manifest), true) as $b) {
                $this->books[(string) $b['pg_id']] = $b;
            }
        }

        return $this->books[$pg] ?? [];
    }

    /** @var array<string, int>|null candidate key => archive_recipes.id of the imported record */
    private ?array $imported = null;

    private function importedId(string $key): ?int
    {
        $this->imported ??= ArchiveRecipe::query()->where('origin_type', ArchiveRecipe::ORIGIN_GUTENBERG)
            ->whereNotNull('source_locator')->pluck('id', 'source_locator')->map(fn ($id) => (int) $id)->all();

        return $this->imported[$key] ?? null;
    }

    private function make(array $row): SourceItem
    {
        $pg = (string) $row['pg_id'];
        $book = $this->book($pg);
        // Imported into the catalog (content:gutenberg-import): the catalog
        // record is registered by ArchiveSource; this candidate is not counted twice.
        $importedAs = $this->importedId((string) $row['key']);
        $ingredients = array_values(array_filter(array_map('trim', array_merge((array) $row['ingredients'], (array) ($row['ingredients_from_prose'] ?? [])))));
        $steps = array_values(array_filter(array_map('trim', (array) $row['directions'])));

        $reasons = [];
        switch ($importedAs !== null ? 'imported' : $row['status']) {
            case 'imported':
                $status = E::DUPLICATE;
                $reasons = ['imported_into_catalog:archive_recipe:'.$importedAs];
                break;
            case 'reject':
                $status = E::REJECTED;
                $reasons = array_map(fn ($r) => 'r4:'.$r, (array) $row['reject_reasons']);
                break;
            case 'duplicate':
                $status = E::DUPLICATE;
                $reasons = ['r4:duplicate'];
                break;
            default:
                // accept / review: text parsed, but not imported and rights per book not decided.
                $status = count($ingredients) < 2 || $steps === [] ? E::DATA_INCOMPLETE : E::RIGHTS_UNRESOLVED;
                $reasons = array_merge(
                    $status === E::DATA_INCOMPLETE ? ['ingredients:'.count($ingredients), $steps === [] ? 'no_steps' : 'steps:'.count($steps)] : [],
                    ['r4:'.$row['status'], 'not_imported:R6_and_D-1_open', 'eu_status_not_established', 'parse_accuracy_sample_about_90pct'],
                    array_map(fn ($f) => 'flag:'.$f, (array) ($row['review_flags'] ?? [])),
                );
        }

        return new SourceItem(
            E::GUTENBERG, (string) $row['key'], (string) $row['span_sha256'], (string) $row['title_original'],
            $ingredients, $steps, $status, $reasons,
            collection: 'gutenberg-pg'.$pg, origin: $book['catalog']['Title'] ?? "Project Gutenberg #{$pg}",
            sourceUrl: "https://www.gutenberg.org/ebooks/{$pg}",
            extra: [
                'pg_id' => $pg, 'lines' => [$row['line_from'], $row['line_to']],
                'author' => $book['pg_header']['author'] ?? null,
                'license' => 'Project Gutenberg eBook (US public domain per PG; not verified per edition)',
                'book_sha256' => $book['sha256'] ?? null,
            ],
        );
    }
}
