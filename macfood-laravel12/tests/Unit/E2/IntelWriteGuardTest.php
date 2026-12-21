<?php

namespace Tests\Unit\E2;

use App\Seo\Intel\IntelWriteGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IntelWriteGuardTest extends TestCase
{
    public static function allowed(): array
    {
        return [
            ['select * from "seo_audit_issues" where "seo_audit_run_id" = ?'],
            ['select * from `recipes`'],
            ['insert into "seo_intel_runs" ("status", "audit_run_id") values (?, ?)'],
            ['insert into `seo_recommendations` (`status`) values (?)'],
            ['insert into "seo_recommendation_events" ("event") values (?)'],
            ['insert into "seo_recommendation_events" ("event", "actor") values (?, ?), (?, ?)'],
            ['update "seo_recommendations" set "status" = ?, "open_key" = ?, "updated_at" = ? where "id" = ?'],
            ['update `seo_recommendations` set `last_seen_audit_run_id` = ?, `updated_at` = ? where `id` = ?'],
            ['update "seo_intel_runs" set "status" = ?, "finished_at" = ?, "not_verified" = ? where "id" = ?'],
            // MySQL/MariaDB grammar qualifies updated_at with the table.
            ['update `seo_intel_runs` set `status` = ?, `seo_intel_runs`.`updated_at` = ? where `id` = ?'],
        ];
    }

    #[DataProvider('allowed')]
    public function test_allowed(string $sql): void
    {
        $this->assertNull(IntelWriteGuard::violation($sql));
    }

    public static function refused(): array
    {
        return [
            'E1 rule: write to other table' => ['insert into "recipes" ("title") values (?)'],
            'E1 rule: DDL' => ['drop table "seo_recommendations"'],
            'E1 table insert' => ['insert into "seo_audit_issues" ("x") values (?)'],
            'E1 table update' => ['update "seo_audit_runs" set "status" = ? where "id" = ?'],
            'E1 table delete' => ['delete from "seo_audit_runs" where "id" = ?'],
            'delete own table' => ['delete from "seo_recommendations" where "id" = ?'],
            'replace' => ['replace into "seo_recommendations" ("id") values (?)'],
            'insert ignore' => ['insert ignore into `seo_recommendations` (`id`) values (?)'],
            'insert select' => ['insert into "seo_recommendations" select * from "seo_recommendations"'],
            'immutable column' => ['update "seo_recommendations" set "evidence" = ? where "id" = ?'],
            'immutable column among allowed' => ['update "seo_recommendations" set "status" = ?, "evidence_hash" = ? where "id" = ?'],
            'event update' => ['update "seo_recommendation_events" set "note" = ? where "id" = ?'],
            'mass update' => ['update "seo_recommendations" set "status" = ?'],
            'literal value' => ["update \"seo_recommendations\" set \"status\" = 'DONE' where \"id\" = ?"],
            'expression' => ['update "seo_intel_runs" set "created_count" = "created_count" + 1 where "id" = ?'],
            'other seo table' => ['insert into "seo_other" ("x") values (?)'],
            'upsert (sqlite)' => ['insert into "seo_recommendations" ("id", "evidence") values (?, ?) on conflict ("id") do update set "evidence" = "excluded"."evidence"'],
            'upsert (mariadb)' => ['insert into `seo_recommendations` (`id`, `evidence`) values (?, ?) on duplicate key update `evidence` = values(`evidence`)'],
            'insert with literal' => ["insert into \"seo_recommendation_events\" (\"event\") values ('x')"],
            'update where always true' => ['update "seo_recommendations" set "status" = ? where 1 = 1'],
            'update by other column' => ['update "seo_recommendations" set "status" = ? where "status" = ?'],
            'update by id and more' => ['update "seo_recommendations" set "status" = ? where "id" = ? or 1 = 1'],
            'qualified column of another table' => ['update `seo_recommendations` set `seo_audit_runs`.`status` = ? where `id` = ?'],
            'qualified immutable column' => ['update `seo_recommendations` set `seo_recommendations`.`evidence` = ? where `id` = ?'],
        ];
    }

    #[DataProvider('refused')]
    public function test_refused(string $sql): void
    {
        $this->assertNotNull(IntelWriteGuard::violation($sql));
    }

    public function test_read_only_mode_refuses_every_write_but_allows_reads(): void
    {
        $this->assertNotNull(IntelWriteGuard::violation('insert into "seo_recommendation_events" ("event") values (?)', '', true));
        $this->assertNotNull(IntelWriteGuard::violation('update "seo_recommendations" set "status" = ? where "id" = ?', '', true));
        $this->assertNull(IntelWriteGuard::violation('select 1', '', true));
    }

    public function test_table_prefix_is_respected(): void
    {
        $this->assertNull(IntelWriteGuard::violation('insert into "mf_seo_recommendations" ("x") values (?)', 'mf_'));
        $this->assertNotNull(IntelWriteGuard::violation('insert into "seo_recommendations" ("x") values (?)', 'mf_'));
    }

    public function test_inactive_guard_does_nothing_and_run_restores_state(): void
    {
        IntelWriteGuard::inspect('delete from "recipes"');
        $this->assertFalse(IntelWriteGuard::isActive());
        $this->assertSame('ok', IntelWriteGuard::run(fn () => IntelWriteGuard::isActive() ? 'ok' : 'no'));
        $this->assertFalse(IntelWriteGuard::isActive());
    }
}
