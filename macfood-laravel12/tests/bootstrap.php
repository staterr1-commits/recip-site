<?php

/*
 * PHPUnit bootstrap: every run gets its own empty temporary folder.
 *
 * TMPDIR is pointed at a new folder before anything asks PHP for its
 * temporary directory, so sys_get_temp_dir(), tempnam() and tmpfile() of the
 * tests all write there. Tests\TestCase fails a test that leaves a file in it
 * (no leftovers in /tmp), and the folder is removed at the end when empty. A
 * folder that is not empty is kept as evidence and reported.
 */

require __DIR__.'/../vendor/autoload.php';

$parent = rtrim((string) (getenv('TMPDIR') ?: '/tmp'), '/') ?: '/tmp';
$dir = $parent.'/macfood-phpunit-'.getmypid().'-'.bin2hex(random_bytes(4));
if (! mkdir($dir, 0700) || ! is_dir($dir)) {
    throw new RuntimeException("Cannot create the test temporary folder {$dir}.");
}
putenv("TMPDIR={$dir}");
$_ENV['TMPDIR'] = $_SERVER['TMPDIR'] = $dir;

if (realpath(sys_get_temp_dir()) !== realpath($dir)) {
    rmdir($dir);
    throw new RuntimeException('PHP had already fixed its temporary directory; the test run cannot be isolated.');
}

define('MACFOOD_TEST_TMPDIR', $dir);

/*
 * The tests empty the database they run on. Two guards keep them off a
 * working database:
 *  - cached configuration, routes and events are read from this run's empty
 *    folder, so a `php artisan config:cache` made from .env can never replace
 *    the phpunit.xml database settings;
 *  - a database chosen through the real environment (DB_CONNECTION other than
 *    sqlite, or DB_URL) must name a database containing "test"; anything else
 *    stops the run before Laravel starts.
 */
foreach (['APP_CONFIG_CACHE' => 'config.php', 'APP_ROUTES_CACHE' => 'routes.php', 'APP_EVENTS_CACHE' => 'events.php'] as $name => $file) {
    putenv("{$name}={$dir}/{$file}");
    $_ENV[$name] = $_SERVER[$name] = "{$dir}/{$file}";
}

$connection = getenv('DB_CONNECTION');
$url = (string) getenv('DB_URL');
if (($connection !== false && $connection !== 'sqlite') || $url !== '') {
    $database = $url !== '' ? (string) parse_url($url, PHP_URL_PATH) : (string) getenv('DB_DATABASE');
    if (! str_contains(strtolower($database), 'test')) {
        rmdir($dir);
        fwrite(STDERR, 'Refusing to run: the tests empty their database, and the database chosen through the environment does not contain "test" in its name.'.PHP_EOL);
        exit(1);
    }
}

register_shutdown_function(static function () use ($dir): void {
    $left = array_values(array_diff((array) scandir($dir), ['.', '..']));
    if ($left === []) {
        rmdir($dir);

        return;
    }
    fwrite(STDERR, PHP_EOL.'Test temporary folder not empty, kept for inspection: '.$dir.' ('.count($left).' entries)'.PHP_EOL);
});
