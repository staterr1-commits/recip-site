<?php

namespace Tests\Unit\E1;

use App\Seo\Audit\ReadOnlyGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReadOnlyGuardTest extends TestCase
{
    public static function allowed(): array
    {
        return [
            ['select * from "recipes" where "id" = ?'],
            ['  (select count(*) from recipes) union (select 1)'],
            ['/* comment */ SELECT 1'],
            ['pragma foreign_keys'],
            ['with x as (select 1) select * from x'],
            ['insert into "seo_audit_runs" ("status") values (?)'],
            ['insert into `seo_audit_issues` (`x`) values (?)'],
            ['update "seo_audit_runs" set "status" = ?'],
            ['delete from seo_audit_issues where id = 1'],
        ];
    }

    public static function refused(): array
    {
        return [
            ['insert into "recipes" ("title") values (?)'],
            ['INSERT IGNORE INTO `archive_recipes` (`x`) VALUES (1)'],
            ['insert or replace into "publication_permissions" values (1)'],
            ['update "recipes" set "status" = ?'],
            ['update `categories` set `name` = ?'],
            ['delete from "editorial_decisions"'],
            ['replace into sessions values (1)'],
            ['truncate table recipes'],
            ['drop table seo_audit_runs'],
            ['create table x (id int)'],
            ['alter table recipes add column y int'],
            ['with x as (select 1) delete from recipes'],
            ['insert into "main"."recipes" ("title") values (?)'],
        ];
    }

    #[DataProvider('allowed')]
    public function test_reads_and_seo_writes_are_allowed(string $sql): void
    {
        $this->assertNull(ReadOnlyGuard::violation($sql));
    }

    #[DataProvider('refused')]
    public function test_other_statements_are_refused(string $sql): void
    {
        $this->assertNotNull(ReadOnlyGuard::violation($sql));
    }

    public function test_the_table_prefix_is_respected(): void
    {
        $this->assertNull(ReadOnlyGuard::violation('insert into "mf_seo_audit_runs" values (1)', 'mf_'));
        $this->assertNotNull(ReadOnlyGuard::violation('insert into "seo_audit_runs" values (1)', 'mf_'));
    }

    public function test_inspect_does_nothing_outside_a_run(): void
    {
        $before = ReadOnlyGuard::violations();
        ReadOnlyGuard::inspect('delete from recipes');
        $this->assertFalse(ReadOnlyGuard::isActive());
        $this->assertSame($before, ReadOnlyGuard::violations(), 'nothing recorded, nothing thrown');
    }
}
