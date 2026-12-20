<?php

namespace Tests;

use App\Support\Publication\DemoBlocklist;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Synthetic demo block list used by every test (two invented records).
     * The real list is not approved: production configuration pins no hash,
     * so there every archive record is refused (DemoBlocklistTest checks it).
     */
    public const DEMO_FIXTURE = __DIR__.'/Fixtures/publication_blocklist.test.json';

    public const DEMO_FIXTURE_SHA256 = '1774e7d915c05df19ecf2b398b1c1a76368489f1284e79bcfe4760f89f00426d';

    public const DEMO_FIXTURE_ENTRIES = 2;

    /** @var list<string> entries of the run's temporary folder before the test */
    private array $tempBefore = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('macfood.publication.demo_blocklist', [
            'path' => self::DEMO_FIXTURE,
            'sha256' => self::DEMO_FIXTURE_SHA256,
            'expected_entries' => self::DEMO_FIXTURE_ENTRIES,
        ]);
        DemoBlocklist::forget();

        $this->tempBefore = self::tempEntries();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        DemoBlocklist::forget();

        // No leftovers: whatever a test creates in the temporary folder it
        // must remove (tests/bootstrap.php gives every run its own folder).
        $left = array_values(array_diff(self::tempEntries(), $this->tempBefore));
        $this->assertSame([], $left, 'The test left files in the temporary folder '.(defined('MACFOOD_TEST_TMPDIR') ? MACFOOD_TEST_TMPDIR : sys_get_temp_dir()));
    }

    /**
     * @return list<string>
     */
    private static function tempEntries(): array
    {
        if (! defined('MACFOOD_TEST_TMPDIR')) {
            return [];
        }

        return array_values(array_diff((array) scandir(MACFOOD_TEST_TMPDIR), ['.', '..']));
    }
}
