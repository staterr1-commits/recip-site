<?php

namespace App\Content\Registry;

use App\Models\ArchiveRecipe;
use App\Models\Recipe;

/**
 * The one place in the content registry that names the raw source fields
 * (archive claims: book, link, year, author, licence, rights basis). They
 * are copied into the registry as claims and checked; nothing here is ever
 * displayed — pages credit sources through AttributionPresenter only.
 */
final class SourceFields
{
    /** @return array{title: ?string, url: ?string, year: ?string, author: ?string} */
    public static function of(ArchiveRecipe $r): array
    {
        return ['title' => $r->source_title, 'url' => $r->source_url, 'year' => $r->source_year ?: null, 'author' => $r->source_author ?: null];
    }

    /** The rights audit's stated basis (not a decision) and text layer. @return array{us: ?string, eu: ?string, layer: ?string} */
    public static function rightsBasis(ArchiveRecipe $r): array
    {
        return ['us' => $r->rights_basis_us, 'eu' => $r->rights_basis_eu, 'layer' => $r->text_layer];
    }

    public static function legacyUrl(Recipe $r): ?string
    {
        return $r->source_url;
    }

    /** Attributes of an unsaved stand-in record for a source outside the catalogue. */
    public static function standIn(?string $title, ?string $url, array $extra): array
    {
        return [
            'source_title' => (string) $title,
            'source_year' => (string) ($extra['year'] ?? ''),
            'source_author' => $extra['author'] ?? null,
            'source_url' => (string) $url,
            'license_claimed' => (string) ($extra['license'] ?? ''),
            'rights_basis_us' => (string) ($extra['rights_us'] ?? 'NOT A DECISION: not assessed'),
            'rights_basis_eu' => (string) ($extra['rights_eu'] ?? 'NOT A DECISION: not assessed'),
        ];
    }
}
