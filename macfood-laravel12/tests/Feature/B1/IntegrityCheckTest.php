<?php

namespace Tests\Feature\B1;

use App\Models\Recipe;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * Package B1 — integrity:check for legacy recipes against a small invented
 * SQL dump (the archive side is tested in ArchivePilotImportTest with its
 * fixture zip). Only an identical record becomes "ok"; nothing is written
 * without --write or with an unknown source file.
 */
class IntegrityCheckTest extends TestCase
{
    use ResetsDatabase;

    private string $dump;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dump = tempnam(sys_get_temp_dir(), 'dump');
        file_put_contents($this->dump, implode("\n", [
            '-- invented fixture, not the legacy data',
            'INSERT INTO `recipes` VALUES',
            "(1,'90001','Teriyaki Chicken','Chicken','Japanese','https://img.example/t.jpg','1 cup — Rice\\n2 tbsp — Soy sauce','Cook the rice.','2024-01-01 10:00:00'),",
            "(2,'90002','Plain Soup','Soup','British','https://img.example/s.jpg','Water','Boil the water.','2024-01-02 11:00:00');",
            '',
        ]));
        $this->artisan('macfood:import-legacy', ['dump' => $this->dump])->assertSuccessful();
        $this->artisan('macfood:verify-legacy', ['dump' => $this->dump])->assertSuccessful();
    }

    protected function tearDown(): void
    {
        @unlink($this->dump);
        parent::tearDown();
    }

    private function statuses(): array
    {
        return Recipe::query()->orderBy('legacy_id')->pluck('integrity_status', 'legacy_id')->all();
    }

    public function test_identical_records_become_ok_only_with_write(): void
    {
        $sha = hash_file('sha256', $this->dump);

        $this->artisan('integrity:check', ['type' => 'legacy', 'path' => $this->dump, '--sha256' => $sha])->assertSuccessful();
        $this->assertSame([1 => 'unchecked', 2 => 'unchecked'], $this->statuses(), 'report only without --write');

        $updated = Recipe::query()->orderBy('id')->pluck('updated_at')->all();
        $this->artisan('integrity:check', ['type' => 'legacy', 'path' => $this->dump, '--sha256' => $sha, '--write' => true])->assertSuccessful();
        $this->assertSame([1 => 'ok', 2 => 'ok'], $this->statuses());
        $this->assertNotNull(Recipe::query()->first()->integrity_checked_at);
        $this->assertEquals($updated, Recipe::query()->orderBy('id')->pluck('updated_at')->all(), 'a check is not a content change');
    }

    public function test_unknown_source_refuses_and_writes_nothing(): void
    {
        foreach ([[], ['--sha256' => str_repeat('a', 64)], ['--sha256' => 'not-a-hash']] as $options) {
            $this->artisan('integrity:check', array_merge(['type' => 'legacy', 'path' => $this->dump, '--write' => true], $options))->assertFailed();
        }
        $this->artisan('integrity:check', ['type' => 'legacy', 'path' => '/nonexistent.sql', '--sha256' => str_repeat('a', 64), '--write' => true])->assertFailed();
        $this->artisan('integrity:check', ['type' => 'other', 'path' => $this->dump, '--write' => true])->assertFailed();
        $this->assertSame([1 => 'unchecked', 2 => 'unchecked'], $this->statuses());
    }

    public function test_a_changed_or_unknown_record_fails(): void
    {
        $sha = hash_file('sha256', $this->dump);
        DB::table('recipes')->where('legacy_id', 2)->update(['instructions' => 'Boil the water twice.']);
        $extra = Recipe::create(['title' => 'Not In Dump', 'slug' => 'not-in-dump', 'locale' => 'en']);
        DB::table('recipes')->where('id', $extra->id)->update(['legacy_id' => 99]);

        $this->artisan('integrity:check', ['type' => 'legacy', 'path' => $this->dump, '--sha256' => $sha, '--write' => true])->assertFailed();
        $this->assertSame([1 => 'ok', 2 => 'failed', 99 => 'failed'], $this->statuses());

        // A modern recipe (no legacy id) is not checked by the legacy source.
        $modern = Recipe::create(['title' => 'Modern', 'slug' => 'modern', 'locale' => 'en']);
        $this->artisan('integrity:check', ['type' => 'legacy', 'path' => $this->dump, '--sha256' => $sha, '--write' => true])->assertFailed();
        $this->assertSame('unchecked', $modern->fresh()->integrity_status);
    }

    public function test_an_ingredient_row_change_is_detected(): void
    {
        $sha = hash_file('sha256', $this->dump);
        $recipe = Recipe::query()->where('legacy_id', 1)->firstOrFail();
        DB::table('recipe_ingredients')->where('recipe_id', $recipe->id)->where('position', 2)->update(['raw' => '3 tbsp — Soy sauce']);

        $this->artisan('integrity:check', ['type' => 'legacy', 'path' => $this->dump, '--sha256' => $sha, '--write' => true])->assertFailed();
        $this->assertSame('failed', $recipe->fresh()->integrity_status);
    }

    public function test_a_record_saved_during_the_check_is_not_marked(): void
    {
        $sha = hash_file('sha256', $this->dump);
        $done = false;
        // Right after the checker has read the records, record 1 is saved
        // (its save resets integrity): the stale result must not be written.
        DB::listen(function ($query) use (&$done) {
            if (! $done && preg_match('/from [`"]recipes[`"].*limit/i', $query->sql) === 1 && ! str_contains(strtolower($query->sql), 'for update')) {
                $done = true;
                DB::table('recipes')->where('legacy_id', 1)->update(['updated_at' => '2030-01-01 00:00:00', 'integrity_status' => 'unchecked']);
            }
        });

        $this->artisan('integrity:check', ['type' => 'legacy', 'path' => $this->dump, '--sha256' => $sha, '--write' => true])
            ->expectsOutputToContain('Saved while being checked, not written')
            ->assertSuccessful();
        $this->assertTrue($done);
        $this->assertSame([1 => 'unchecked', 2 => 'ok'], $this->statuses());
    }
}
