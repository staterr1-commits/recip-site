<?php

namespace Tests\Feature\B1;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Package B1 — the test run itself leaves nothing behind: its own temporary
 * folder (checked after every test by Tests\TestCase), no log file, an
 * in-memory SQLite database unless a database is chosen explicitly.
 */
class TestHygieneTest extends TestCase
{
    public function test_the_run_has_its_own_temporary_folder(): void
    {
        $this->assertTrue(defined('MACFOOD_TEST_TMPDIR'), 'tests/bootstrap.php must be the PHPUnit bootstrap');
        $this->assertSame(realpath(MACFOOD_TEST_TMPDIR), realpath(sys_get_temp_dir()));
        $this->assertMatchesRegularExpression('#/macfood-phpunit-\d+-[0-9a-f]{8}$#', MACFOOD_TEST_TMPDIR);
        $this->assertNotSame('/tmp', rtrim(sys_get_temp_dir(), '/'));
    }

    public function test_a_temporary_file_is_seen_by_the_guard(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'hyg');
        $this->assertStringStartsWith(MACFOOD_TEST_TMPDIR.'/', $file);
        $this->assertContains(basename($file), scandir(MACFOOD_TEST_TMPDIR));
        unlink($file);
    }

    public function test_tests_never_create_a_second_file_name_from_tempnam(): void
    {
        // tempnam creates the file it names, so a suffix appended to that name
        // leaves the original behind: the 32 empty leftovers found in E1.
        foreach (Finder::create()->files()->in(base_path('tests'))->name('*.php') as $file) {
            $this->assertDoesNotMatchRegularExpression('/tempnam\((?:[^;()]|\([^()]*\))*\)\s*\./', $file->getContents(), $file->getRelativePathname());
        }
    }

    public function test_cached_configuration_is_read_from_the_run_folder_only(): void
    {
        $this->assertSame(MACFOOD_TEST_TMPDIR.'/config.php', $this->app->getCachedConfigPath());
        $this->assertSame(MACFOOD_TEST_TMPDIR.'/routes.php', $this->app->getCachedRoutesPath());
        $this->assertFalse($this->app->configurationIsCached());
    }

    public function test_the_run_refuses_a_database_without_test_in_its_name(): void
    {
        $bootstrap = escapeshellarg(base_path('tests/bootstrap.php'));
        $php = escapeshellarg(PHP_BINARY);
        foreach (['DB_CONNECTION=mariadb DB_URL= DB_DATABASE=macfood', 'DB_CONNECTION=sqlite DB_URL=mysql://u@h/macfood'] as $env) {
            exec("env {$env} TMPDIR=".escapeshellarg(MACFOOD_TEST_TMPDIR)." {$php} {$bootstrap} 2>&1", $out, $code);
            $this->assertSame(1, $code, $env);
            $this->assertStringContainsString('Refusing to run', implode("\n", $out));
            $out = [];
        }
        exec('env DB_CONNECTION=mariadb DB_URL= DB_DATABASE=macfood_b1_test TMPDIR='.escapeshellarg(MACFOOD_TEST_TMPDIR)." {$php} {$bootstrap} 2>&1", $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
    }

    public function test_tests_do_not_log_to_the_project(): void
    {
        $log = storage_path('logs/laravel.log');
        $before = is_file($log) ? filesize($log) : null;
        Log::error('macfood test hygiene probe');
        clearstatcache();
        $this->assertSame($before, is_file($log) ? filesize($log) : null, 'a test run must not write storage/logs');
    }
}
