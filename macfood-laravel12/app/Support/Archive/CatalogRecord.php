<?php

namespace App\Support\Archive;

/**
 * Turns one open-recipe-archive record into an archive_recipes row for the
 * full catalog. Values are copied from the archive; nothing is inferred.
 */
final class CatalogRecord
{
    public const FULL_TEXT = 'full_text';

    public const METADATA_ONLY = 'metadata_only';

    public const EXCLUDED_DUPLICATE = 'exact_duplicate';

    /** Columns the catalog import may fill on records the pilot already stored. */
    public const CATALOG_COLUMNS = ['culture', 'collection_name', 'source_tags', 'source_year_num', 'content_sha256', 'content_policy'];

    private const JSON_COLUMNS = ['ingredients', 'directions', 'similar_to', 'quality_flags', 'incomplete_reasons', 'source_tags'];

    /**
     * @param  array{collection: string, line: int, sha256: string, data: array, md_path: string, md: string|false}  $rec
     * @param  array|null  $decision  pilot decision for this record, if any
     * @return array{values: array, problem: ?string}
     */
    public static function fromArchive(array $rec, array $config, ?array $decision): array
    {
        $d = $rec['data'];
        $where = "{$rec['collection']}/recipes.jsonl:{$rec['line']}";
        foreach (['title', 'slug', 'body', 'source_title', 'source_year', 'source_url', 'license'] as $field) {
            if (! isset($d[$field]) || trim((string) $d[$field]) === '') {
                return ['values' => [], 'problem' => "{$where}: empty {$field}"];
            }
        }
        if (($d['collection'] ?? null) !== $rec['collection']) {
            return ['values' => [], 'problem' => "{$where}: collection field does not match folder"];
        }
        if (mb_strlen($d['title']) > 255 || strlen($d['slug']) > 255 || strlen($d['source_url']) > 2048) {
            return ['values' => [], 'problem' => "{$where}: field too long"];
        }

        $sourceKey = $rec['collection'].'|'.$d['source_title'];
        $source = $config['sources'][$sourceKey] ?? null;
        if ($source === null) {
            return ['values' => [], 'problem' => "{$where}: source not in the rights table: {$sourceKey}"];
        }
        $group = (int) $source['group'];
        $basis = $config['rights_basis'][$group];
        $metadataOnly = in_array($group, $config['metadata_only_groups'], true);

        $parsed = ArchiveZipReader::parseBody($d['body']);
        $exclusion = null;
        if ($decision !== null && ($decision['decision'] ?? null) === 'skip') {
            $exclusion = (string) ($decision['excluded_reason'] ?? 'pilot_skip');
        }

        return ['problem' => null, 'values' => [
            'collection' => $rec['collection'],
            'culture' => self::nullable($d['culture'] ?? null, 50),
            'collection_name' => self::nullable($d['collection_name'] ?? null, 255),
            'source_slug' => $d['slug'],
            'md_path' => $rec['md_path'],
            'jsonl_line' => $rec['line'],
            'record_sha256' => $rec['sha256'],
            'content_sha256' => self::contentHash($parsed['ingredients'], $parsed['directions'], $d['body']),
            'title' => $d['title'],
            'title_original' => $d['title'],
            'duplicate_group' => $decision['duplicate_group'] ?? null,
            'similar_to' => ($decision['similar_to'] ?? []) ?: null,
            'quality_flags' => $decision['flags'] ?? ['not_reviewed'],
            'incomplete_reasons' => $decision['incomplete_reasons'] ?? null,
            'needs_review' => true,
            'body_markdown' => $metadataOnly ? null : $d['body'],
            'ingredients' => $metadataOnly ? null : $parsed['ingredients'],
            'directions' => $metadataOnly ? null : $parsed['directions'],
            'source_author' => ($d['author'] ?? '') !== '' ? $d['author'] : null,
            'source_title' => $d['source_title'],
            'source_year' => (string) $d['source_year'],
            'source_year_num' => preg_match('/^\d{3,4}$/', (string) $d['source_year']) ? (int) $d['source_year'] : null,
            'source_url' => $d['source_url'],
            'license_claimed' => $d['license'],
            'source_tags' => array_values(array_map('strval', (array) ($d['tags'] ?? []))) ?: null,
            'rights_group' => $group,
            'rights_basis_us' => $basis['us'],
            'rights_basis_eu' => $basis['eu'],
            'text_layer' => $basis['layer'],
            'editor_credit' => $config['editor_credit'],
            'status' => 'draft',
            'content_policy' => $metadataOnly ? self::METADATA_ONLY : self::FULL_TEXT,
            'exclusion_reason' => $exclusion,
        ]];
    }

    /** Hash of the recipe content with case, punctuation and spacing ignored. */
    public static function contentHash(array $ingredients, array $directions, string $body): string
    {
        $text = $ingredients === [] && $directions === [] ? $body : implode("\n", $ingredients)."\n--\n".implode("\n", $directions);
        $text = mb_strtolower($text);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);

        return hash('sha256', trim((string) $text));
    }

    /** Encodes JSON columns for a query-builder insert or update. */
    public static function forInsert(array $values): array
    {
        foreach (self::JSON_COLUMNS as $column) {
            if (array_key_exists($column, $values) && $values[$column] !== null) {
                $values[$column] = json_encode($values[$column], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            }
        }
        if (array_key_exists('needs_review', $values)) {
            $values['needs_review'] = (bool) $values['needs_review'];
        }

        return $values;
    }

    private static function nullable(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
