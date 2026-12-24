<?php

namespace Tests\Feature\Stage2;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Plan 2.7 static test: templates and display code never read a year or an
 * author directly; only AttributionPresenter decides what is shown. The
 * "public domain" sentence is gone from the templates.
 */
class TemplatesDoNotReadRawYearTest extends TestCase
{
    private const RAW = ['source_year', 'edition_year', 'first_published_year', 'death_year', 'birth_year', 'digitised_on', 'source_author', 'source_title', 'source_url', 'license_claimed', 'rights_basis'];

    /** Files outside the views that may name these columns, and why. */
    private const ALLOWED = [
        'Support/Attribution/AttributionPresenter.php',   // the only reader for display
        'Support/Attribution/BibliographicReviewer.php',  // writes a person's decision
        'Support/Attribution/AttributionBackfill.php',    // copies legacy values (never displays)
        'Support/Attribution/EvidenceProposals.php',      // records proposals
        'Console/Commands/AttributionProposeFromEvidence.php', // prints the proposals report
        'Models/EvidenceItem.php',                        // names of evidence claims
        'Models/BibliographicSource.php',
        'Models/BibliographicReview.php',
        'Models/Person.php',
        'Models/ArchiveRecipe.php',                       // $fillable for the import; docblock
        'Models/Recipe.php',                              // $fillable (source_url of a modern recipe)
        'Console/Commands/ArchivePilotImport.php',        // stage-1 import, unchanged
        'Console/Commands/ArchivePilotVerify.php',        // stage-1 verification, unchanged
        'Console/Commands/ImportLegacyRecipes.php',
        'Console/Commands/AttributionBackfillCommand.php',
        'Console/Commands/AttributionReview.php',
        'Support/Legacy/LegacyDumpReader.php',
        'Support/Archive/ArchiveZipReader.php',
        'Support/Archive/CatalogRecord.php',              // full-catalog import (copies archive values, never displays)
        'Console/Commands/ArchiveCatalogVerify.php',      // full-catalog verification against the archive (never displays)
        'Content/Pipeline/BriefBuilder.php',               // E8: lists raw author/year as facts the AI must NOT write (never displays)
        'Content/Pipeline/Checks/FactCheck.php',           // E8: records provenance fields in the run log (never displays)
        'Content/Registry/SourceFields.php',               // E8.2: the registry's only reader of source claims (never displays)
        'Support/Gutenberg/GutenbergRecord.php',          // Gutenberg import and its integrity check (never displays)
        'Console/Commands/GutenbergImportCommand.php',    // import report (never displays)
        'Content/Titles/TitleSuffixer.php',               // book name for shared titles; the year is shown only via AttributionPresenter
        'Support/Owner/DecisionFiles.php',                // owner decision files (facts for the owner, never displayed)
        'Console/Commands/OwnerApplyDecisionsCommand.php', // applies the owner's signed file (writes, never displays)
        'Console/Commands/ContentReviewSheetCommand.php', // editor review sheet (admin only, never public)
        'Console/Commands/ContentRewriteFolkCommand.php', // rewrite sample for review (JSONL file, never displays)
        'Support/Catalog/ArchiveClaims.php',              // admin-only, labelled "archive claim, unverified"; public pages never use it
    ];

    public function test_views_never_read_raw_source_fields(): void
    {
        foreach (Finder::create()->files()->in(resource_path('views'))->name('*.php') as $file) {
            $code = $file->getContents();
            foreach (self::RAW as $field) {
                $this->assertStringNotContainsString($field, $code, $file->getRelativePathname()." reads {$field}");
            }
            $this->assertStringNotContainsStringIgnoringCase('public domain', $code, $file->getRelativePathname());
        }
    }

    public function test_only_listed_files_name_raw_source_fields(): void
    {
        $found = [];
        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            foreach (self::RAW as $field) {
                if (str_contains($file->getContents(), $field)) {
                    $found[$file->getRelativePathname()] = true;
                }
            }
        }
        $unexpected = array_diff(array_keys($found), self::ALLOWED);
        $this->assertSame([], array_values($unexpected), 'Display code must use AttributionPresenter');
    }

    public function test_archive_recipe_display_methods_use_the_presenter(): void
    {
        $code = file_get_contents(app_path('Models/ArchiveRecipe.php'));
        preg_match_all('/function (metaDescription|toSchemaOrg)\([^)]*\).*?\n    }\n/s', $code, $m);
        $this->assertCount(2, $m[0]);
        foreach ($m[0] as $body) {
            foreach (self::RAW as $field) {
                $this->assertStringNotContainsString($field, $body);
            }
            $this->assertStringContainsString('attribution()', $body);
        }
    }
}
