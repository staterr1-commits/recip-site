<?php

namespace Tests\Feature\Stage2;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The stage-2 migrations only add tables and columns, and their down()
 * removes exactly those. Runs on a separate, throw-away in-memory SQLite
 * connection; the default test connection is not touched.
 */
class MigrationsAreAdditiveTest extends TestCase
{
    private const CONNECTION = 'stage2_migration_check';

    private const NEW_TABLES = ['bibliographic_sources', 'persons', 'evidence_items', 'source_contributors', 'bibliographic_reviews', 'rights_components', 'rights_assessments', 'publication_permissions', 'editorial_decisions', 'seo_audit_runs', 'seo_audit_issues', 'seo_intel_runs', 'seo_recommendations', 'seo_recommendation_events', 'recipe_editions', 'media_assets', 'media_attachments', 'seo_alt_texts', 'seo_alt_events', 'catalog_themes', 'catalog_theme_items', 'content_pipeline_runs', 'content_pipeline_items', 'content_registry', 'content_clusters', 'seo_search_performance'];

    /** Stage 2 (7 migrations), package B1 (1), stage E1 (1), stage E2.1 (1), the full catalog (3), themes (1), the E8 content pipeline (1), the E8.2 content engine (1), the E8.3 full cycle (1) and the Gutenberg import / owner decisions (1); rolled back with them, the cuisine-name data fix (1), which adds nothing and whose down() restores the names, and users.google_id for sign-in with Google (1). */
    private const ADDITIVE_MIGRATIONS = 22;

    public function test_up_and_down(): void
    {
        config(['database.connections.'.self::CONNECTION => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        $schema = Schema::connection(self::CONNECTION);

        $this->assertSame(0, Artisan::call('migrate', ['--database' => self::CONNECTION, '--force' => true]));
        foreach (self::NEW_TABLES as $table) {
            $this->assertTrue($schema->hasTable($table), $table);
        }
        $this->assertTrue($schema->hasColumns('archive_recipes', ['bibliographic_source_id', 'recipe_year', 'recipe_year_status', 'integrity_status']));
        $this->assertTrue($schema->hasColumns('recipes', ['bibliographic_source_id', 'origin_kind', 'integrity_status', 'published_at']));
        $this->assertTrue($schema->hasColumn('archive_recipes', 'published_at'));
        $this->assertTrue($schema->hasColumns('content_pipeline_runs', ['status', 'cursor', 'checkpoint_at', 'errors', 'options']));
        $this->assertTrue($schema->hasColumns('content_registry', ['cycle_complete', 'cycle_result', 'cycle_stage', 'cycle_stop_reason', 'cycle_version', 'page_path', 'page_sha256', 'cycle_attempts', 'cycle_error', 'cycled_at']));
        $this->assertTrue($schema->hasColumns('archive_recipes', ['origin_type', 'title_suffix']));
        $this->assertTrue($schema->hasColumns('bibliographic_sources', ['component_profile', 'component_profile_decided_by', 'component_profile_decided_at']));
        $this->assertTrue($schema->hasColumn('contact_messages', 'notified_at'));
        $archiveColumns = $schema->getColumnListing('archive_recipes');

        $this->assertSame(0, Artisan::call('migrate:rollback', ['--database' => self::CONNECTION, '--step' => self::ADDITIVE_MIGRATIONS, '--force' => true]));
        foreach (self::NEW_TABLES as $table) {
            $this->assertFalse($schema->hasTable($table), $table);
        }
        $after = $schema->getColumnListing('archive_recipes');
        $this->assertSame(array_values(array_diff($archiveColumns, ['bibliographic_source_id', 'source_locator', 'recipe_year', 'recipe_year_status', 'integrity_status', 'integrity_checked_at', 'published_at',
            'culture', 'collection_name', 'source_tags', 'source_year_num', 'content_policy', 'exclusion_reason', 'content_sha256', 'duplicate_of_id', 'origin_type', 'title_suffix'])), $after);
        $this->assertFalse($schema->hasColumn('users', 'is_admin'));
        $this->assertFalse($schema->hasColumn('users', 'google_id'));
        $this->assertFalse($schema->hasColumn('contact_messages', 'notified_at'));
        $this->assertFalse($schema->hasColumn('recipes', 'origin_kind'));
        $this->assertFalse($schema->hasColumn('recipes', 'published_at'));
        $this->assertTrue($schema->hasColumns('archive_recipes', ['source_year', 'source_author', 'rights_basis_us', 'license_claimed']));

        $this->assertSame(0, Artisan::call('migrate', ['--database' => self::CONNECTION, '--force' => true]));
        $this->assertTrue($schema->hasTable('publication_permissions'));
        $this->assertTrue($schema->hasTable('seo_audit_issues'));
        $this->assertTrue($schema->hasTable('seo_recommendation_events'));
        $this->assertTrue($schema->hasTable('content_registry'));

        DB::purge(self::CONNECTION);
    }
}
