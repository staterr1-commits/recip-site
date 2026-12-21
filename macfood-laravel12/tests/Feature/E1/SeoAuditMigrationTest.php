<?php

namespace Tests\Feature\E1;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * Stage E1 — the seo_* migration goes up, down and up again (SQLite in the
 * default run, MariaDB in CI) and creates exactly the columns the auditor uses.
 *
 * Stage E2.1 tables reference seo_audit_runs with restrictOnDelete, so a
 * server database refuses to drop it while they exist. The E2.1 migration is
 * rolled back first and must be restored afterwards; if it is not, the test fails.
 */
class SeoAuditMigrationTest extends TestCase
{
    use ResetsDatabase;

    private const FILE = 'database/migrations/2026_12_22_000100_create_seo_audit_tables.php';

    private const E2_FILE = 'database/migrations/2026_12_23_000100_create_seo_intel_tables.php';

    private const E2_TABLES = ['seo_intel_runs', 'seo_recommendations', 'seo_recommendation_events'];

    private function assertTables(): void
    {
        $this->assertTrue(Schema::hasTable('seo_audit_runs'));
        $this->assertTrue(Schema::hasTable('seo_audit_issues'));
        $this->assertTrue(Schema::hasColumns('seo_audit_runs', [
            'id', 'status', 'algorithm_version', 'started_at', 'finished_at', 'pages_checked', 'records_checked',
            'critical_count', 'warning_count', 'info_count', 'not_verified_count', 'options', 'error', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('seo_audit_issues', [
            'id', 'seo_audit_run_id', 'check_group', 'check_code', 'severity', 'subject_type', 'subject_key',
            'description', 'recommendation', 'details', 'created_at',
        ]));
    }

    public function test_migration_goes_up_down_and_up_again(): void
    {
        $this->assertTables();
        $before = Schema::getTableListing(schemaQualified: false);
        foreach (self::E2_TABLES as $table) {
            $this->assertContains($table, $before, "E2.1 table {$table} exists before the test");
        }

        // The E2.1 tables depend on seo_audit_runs: roll them back first.
        $e2 = require base_path(self::E2_FILE);
        $e2->down();
        $withoutE2 = Schema::getTableListing(schemaQualified: false);
        $this->assertEqualsCanonicalizing(array_values(array_diff($before, self::E2_TABLES)), $withoutE2);

        $migration = require base_path(self::FILE);
        $migration->down();
        $this->assertFalse(Schema::hasTable('seo_audit_runs'));
        $this->assertFalse(Schema::hasTable('seo_audit_issues'));
        $this->assertEqualsCanonicalizing(
            array_values(array_diff($withoutE2, ['seo_audit_runs', 'seo_audit_issues'])),
            Schema::getTableListing(schemaQualified: false),
            'down() removes only the two seo_* tables'
        );

        $migration->up();
        $this->assertTables();
        $this->assertEqualsCanonicalizing($withoutE2, Schema::getTableListing(schemaQualified: false));

        // Restore E2.1; the database must end exactly as it started.
        $e2->up();
        foreach (self::E2_TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "E2.1 table {$table} was not restored");
        }
        $this->assertEqualsCanonicalizing($before, Schema::getTableListing(schemaQualified: false));
    }

    public function test_issues_are_deleted_with_their_run(): void
    {
        $run = DB::table('seo_audit_runs')->insertGetId(['status' => 'completed', 'algorithm_version' => 't', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('seo_audit_issues')->insert([
            'seo_audit_run_id' => $run, 'check_group' => 'meta', 'check_code' => 'x', 'severity' => 'info',
            'subject_type' => 'url', 'subject_key' => 'http://localhost/', 'description' => 'd', 'recommendation' => 'r', 'created_at' => now(),
        ]);

        DB::table('seo_audit_runs')->where('id', $run)->delete();

        $this->assertSame(0, DB::table('seo_audit_issues')->count());
    }
}
