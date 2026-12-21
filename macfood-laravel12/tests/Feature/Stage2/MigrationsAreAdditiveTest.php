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

    private const NEW_TABLES = ['bibliographic_sources', 'persons', 'evidence_items', 'source_contributors', 'bibliographic_reviews', 'rights_components', 'rights_assessments', 'publication_permissions', 'editorial_decisions', 'seo_audit_runs', 'seo_audit_issues', 'seo_intel_runs', 'seo_recommendations', 'seo_recommendation_events'];

    /** Stage 2 (7 migrations), package B1 (1 migration), stage E1 (1 migration) and stage E2.1 (1 migration). */
    private const ADDITIVE_MIGRATIONS = 10;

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
        $archiveColumns = $schema->getColumnListing('archive_recipes');

        $this->assertSame(0, Artisan::call('migrate:rollback', ['--database' => self::CONNECTION, '--step' => self::ADDITIVE_MIGRATIONS, '--force' => true]));
        foreach (self::NEW_TABLES as $table) {
            $this->assertFalse($schema->hasTable($table), $table);
        }
        $after = $schema->getColumnListing('archive_recipes');
        $this->assertSame(array_values(array_diff($archiveColumns, ['bibliographic_source_id', 'source_locator', 'recipe_year', 'recipe_year_status', 'integrity_status', 'integrity_checked_at', 'published_at'])), $after);
        $this->assertFalse($schema->hasColumn('recipes', 'origin_kind'));
        $this->assertFalse($schema->hasColumn('recipes', 'published_at'));
        $this->assertTrue($schema->hasColumns('archive_recipes', ['source_year', 'source_author', 'rights_basis_us', 'license_claimed']));

        $this->assertSame(0, Artisan::call('migrate', ['--database' => self::CONNECTION, '--force' => true]));
        $this->assertTrue($schema->hasTable('publication_permissions'));
        $this->assertTrue($schema->hasTable('seo_audit_issues'));
        $this->assertTrue($schema->hasTable('seo_recommendation_events'));

        DB::purge(self::CONNECTION);
    }
}
