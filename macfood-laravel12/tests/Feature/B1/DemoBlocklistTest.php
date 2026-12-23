<?php

namespace Tests\Feature\B1;

use App\Models\ArchiveRecipe;
use App\Models\PublicationPermission;
use App\Support\Publication\DemoBlocklist;
use App\Support\Publication\PublicationGate;
use App\Support\Publication\PublicationPermissions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ReadsSitemaps;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * Package B1 — the permanent demo block (Rev4 8.5, tests G-12a…i on a
 * synthetic two-entry list). The real list is not approved: with the
 * production configuration every archive record is refused.
 */
class DemoBlocklistTest extends TestCase
{
    use GrantsPublication;
    use MakesArchiveRecords;
    use ReadsSitemaps;
    use ResetsDatabase;

    private const DEMO_A = ['collection' => 'demo-fixture', 'source_slug' => 'demo-record-a', 'sha' => 'macfood-demo-fixture-a'];

    private const DEMO_B = ['collection' => 'victorian-britain', 'source_slug' => 'demo-record-b', 'sha' => 'macfood-demo-fixture-b'];

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    /**
     * An archive record with everything the gate needs (published, integrity
     * ok, cleared source, granted permission on all scopes). The permission
     * row is written with the query builder, as a direct INSERT would be: the
     * services refuse to grant a blocked record.
     */
    private function fullyGranted(array $overrides): int
    {
        $id = $this->insertArchive(array_merge(['title' => 'Demo Pudding', 'title_original' => 'Demo Pudding'], $overrides));
        DB::table('archive_recipes')->where('id', $id)->update(['bibliographic_source_id' => $this->defaultSource()->id, 'integrity_status' => 'ok']);
        $row = ['publishable_type' => 'archive_recipe', 'publishable_id' => $id, 'status' => 'granted', 'rights_assessment_ids' => '[]',
            'decided_by_type' => 'person', 'decided_by' => 'Direct Insert', 'decided_at' => now(), 'reason' => 'direct insert',
            'created_at' => now(), 'updated_at' => now()];
        foreach (PublicationPermission::SCOPES as $scope) {
            $row['scope_'.$scope] = true;
        }
        DB::table('publication_permissions')->insert($row);

        return $id;
    }

    private function demo(array $key, array $overrides = []): int
    {
        return $this->fullyGranted(array_merge([
            'collection' => $key['collection'], 'source_slug' => $key['source_slug'], 'record_sha256' => hash('sha256', $key['sha']),
        ], $overrides));
    }

    private function visibleIds(string $scope): array
    {
        return ArchiveRecipe::query()->visibleOnSite($scope)->orderBy('id')->pluck('id')->all();
    }

    private function useList(array $entries, ?int $expected = null, ?string $pinned = null, string $format = DemoBlocklist::FORMAT): void
    {
        $path = tempnam(sys_get_temp_dir(), 'demo');
        $this->tempFiles[] = $path;
        file_put_contents($path, json_encode(['format' => $format, 'entries' => $entries]));
        config()->set('macfood.publication.demo_blocklist', [
            'path' => $path, 'sha256' => $pinned ?? hash_file('sha256', $path), 'expected_entries' => $expected ?? count($entries),
        ]);
    }

    private function entry(string $collection, string $slug, string $shaSeed): array
    {
        return ['collection_hex' => bin2hex($collection), 'source_slug_hex' => bin2hex($slug), 'record_sha256' => hash('sha256', $shaSeed)];
    }

    /** G-12i: the fixture is the pinned file. */
    public function test_fixture_is_pinned(): void
    {
        $this->assertSame(self::DEMO_FIXTURE_SHA256, hash_file('sha256', self::DEMO_FIXTURE));
        $this->assertTrue(DemoBlocklist::isAvailable());
        $this->assertSame(2, DemoBlocklist::count());
    }

    /**
     * Production pins the list the owner approved on 2026-12-23 (196 entries,
     * approval recorded in the file). Without a pinned hash every archive
     * record is refused; regular recipes are not affected.
     */
    public function test_production_configuration_refuses_every_archive_record(): void
    {
        $production = (require config_path('macfood.php'))['publication']['demo_blocklist'];
        $this->assertSame(196, $production['expected_entries']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $production['sha256']);
        $this->assertSame($production['sha256'], hash_file('sha256', $production['path']), 'The pinned hash is the hash of the approved file.');
        $file = json_decode((string) file_get_contents($production['path']), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(196, $file['entries']);
        $this->assertNotEmpty($file['approved_by']);
        $this->assertSame('2026-12-23', $file['approved_at']);

        $id = $this->insertArchive(['source_slug' => 'ordinary-pudding']);
        $this->makeVisible(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id);
        $this->assertSame([$id], $this->visibleIds('web_page'));

        // The same file with no pinned hash: fail-closed.
        config()->set('macfood.publication.demo_blocklist', ['sha256' => null] + $production);
        $this->assertFalse(DemoBlocklist::isAvailable());
        $this->assertSame(['demo_blocklist_unavailable'], app(PublicationGate::class)->evaluate(ArchiveRecipe::findOrFail($id))->reasons);
        foreach (PublicationPermission::SCOPES as $scope) {
            $this->assertSame([], $this->visibleIds($scope), $scope);
        }
        $this->get('/historical-recipes/victorian-britain/ordinary-pudding')->assertNotFound();
        $this->sitemapResponse()->assertDontSee('ordinary-pudding');
        $this->expectException(RuntimeException::class);
        app(PublicationPermissions::class)->grant('archive_recipe', $id, 'Editor', 'try');
    }

    /** G-12a / G-12e: a demo record with everything granted is refused in PHP and SQL, on every scope and every page. */
    public function test_demo_record_is_refused_everywhere_whatever_is_granted(): void
    {
        $ordinary = $this->fullyGranted(['source_slug' => 'ordinary-pudding']);
        $a = $this->demo(self::DEMO_A);
        $b = $this->demo(self::DEMO_B);

        foreach ([$a, $b] as $id) {
            $this->assertSame(['blocked_demo_record'], app(PublicationGate::class)->evaluate(ArchiveRecipe::findOrFail($id))->reasons);
        }
        foreach (PublicationPermission::SCOPES as $scope) {
            $this->assertSame([$ordinary], $this->visibleIds($scope), $scope);
            $this->assertTrue(app(PublicationGate::class)->evaluate(ArchiveRecipe::findOrFail($ordinary), $scope)->allowed, $scope);
        }

        $this->get('/historical-recipes/demo-fixture/demo-record-a')->assertNotFound();
        $this->get('/historical-recipes/victorian-britain/demo-record-b')->assertNotFound();
        $this->get('/historical-recipes/demo-fixture')->assertNotFound();
        $this->get('/historical-recipes/victorian-britain')->assertOk()->assertSee('ordinary-pudding')->assertDontSee('demo-record-b');
        $this->get('/search?q=Demo+Pudding')->assertOk()->assertDontSee('demo-record');
        $this->get('/historical-recipes')->assertOk()->assertDontSee('demo-fixture');
        $this->sitemapResponse()->assertSee('ordinary-pudding')->assertDontSee('demo-record');
    }

    /** G-12c / G-12d: one matching identity is enough. */
    public function test_one_identity_is_enough(): void
    {
        $renamed = $this->demo(self::DEMO_A, ['source_slug' => 'renamed-slug']);          // same record_sha256
        $changed = $this->demo(self::DEMO_B, ['record_sha256' => hash('sha256', 'new')]); // same pair

        foreach ([$renamed, $changed] as $id) {
            $this->assertTrue(DemoBlocklist::isBlocked(ArchiveRecipe::findOrFail($id)));
        }
        $this->assertSame(['pair' => false, 'sha256' => true], DemoBlocklist::identities(ArchiveRecipe::findOrFail($renamed)));
        $this->assertSame(['pair' => true, 'sha256' => false], DemoBlocklist::identities(ArchiveRecipe::findOrFail($changed)));
        $this->assertSame([], $this->visibleIds('web_page'));
    }

    /** G-12b: only byte-identical keys block; near variants do not (PHP and SQL agree). */
    public function test_comparison_is_byte_for_byte(): void
    {
        // Each variant is checked on its own and rolled back: on MariaDB the
        // case-insensitive, pad-space unique index would refuse two of them
        // side by side (or next to the exact record), while the block itself
        // must still compare bytes on every engine.
        $variants = [
            ['collection' => 'demo-fixture', 'source_slug' => 'Demo-Record-A'],
            ['collection' => 'demo-fixture', 'source_slug' => 'demo-record-a '],
            ['collection' => 'demo-fixtur', 'source_slug' => 'demo-record-a'],
            ['collection' => 'victorian-britain', 'source_slug' => 'demo-record-a'],
        ];
        $this->defaultSource(); // shared rows are created outside the rolled-back transactions
        $this->archiveBatch();
        foreach ($variants as $variant) {
            DB::beginTransaction();
            try {
                $id = $this->fullyGranted($variant);
                $this->assertSame([$id], $this->visibleIds('web_page'), json_encode($variant));
                $this->assertFalse(DemoBlocklist::isBlocked(ArchiveRecipe::findOrFail($id)), json_encode($variant));
            } finally {
                DB::rollBack();
            }
        }

        $exact = $this->demo(self::DEMO_A);
        $this->assertSame([], $this->visibleIds('web_page'));
        $this->assertTrue(DemoBlocklist::isBlocked(ArchiveRecipe::findOrFail($exact)));
    }

    /** G-12h: the ids PHP refuses for the block are exactly the ids SQL drops. */
    public function test_php_and_sql_agree_on_the_block(): void
    {
        $ids = [$this->demo(self::DEMO_A), $this->demo(self::DEMO_B), $this->demo(self::DEMO_A, ['source_slug' => 'x-1']),
            $this->fullyGranted(['source_slug' => 'plain-1']), $this->fullyGranted(['source_slug' => 'plain-2'])];

        $phpBlocked = array_values(array_filter($ids, fn ($id) => DemoBlocklist::isBlocked(ArchiveRecipe::findOrFail($id))));
        $query = ArchiveRecipe::query();
        DemoBlocklist::constrain($query, 'archive_recipes');
        $sqlKept = $query->orderBy('id')->pluck('id')->all();

        // Every record is either refused by PHP or kept by SQL, never both.
        $union = array_merge($phpBlocked, $sqlKept);
        sort($union);
        $this->assertSame($ids, $union);
        $this->assertSame([], array_values(array_intersect($phpBlocked, $sqlKept)));
        $this->assertCount(3, $phpBlocked);
        $this->assertCount(2, $sqlKept);
    }

    /** G-12f: neither the service nor the model writes "granted" for a demo record. */
    public function test_grant_is_refused_for_a_demo_record(): void
    {
        $id = $this->insertArchive(['collection' => 'demo-fixture', 'source_slug' => 'demo-record-a', 'record_sha256' => hash('sha256', 'macfood-demo-fixture-a')]);
        DB::table('archive_recipes')->where('id', $id)->update(['bibliographic_source_id' => $this->defaultSource()->id, 'integrity_status' => 'ok']);
        $before = PublicationPermission::count();

        try {
            app(PublicationPermissions::class)->grant('archive_recipe', $id, 'Editor', 'try');
            $this->fail('grant() must refuse a demo record');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('blocked_demo_record', $e->getMessage());
        }
        try {
            PublicationPermission::create(['publishable_type' => 'archive_recipe', 'publishable_id' => $id, 'status' => 'granted',
                'scope_web_page' => true, 'rights_assessment_ids' => [], 'decided_by_type' => 'person', 'decided_by' => 'Editor', 'decided_at' => now()]);
            $this->fail('the model must refuse a granted row for a demo record');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('blocked_demo_record', $e->getMessage());
        }
        $this->artisan('publication:grant', ['type' => 'archive_recipe', 'id' => $id, '--by' => 'Editor', '--reason' => 'try', '--yes' => true])->assertFailed();
        $this->assertSame($before, PublicationPermission::count());
    }

    /** G-12g: an untrustworthy list refuses every archive record, in PHP and SQL. */
    public function test_untrustworthy_list_refuses_every_archive_record(): void
    {
        $ordinary = $this->fullyGranted(['source_slug' => 'ordinary-pudding']);
        $good = [$this->entry('demo-fixture', 'demo-record-a', 'a'), $this->entry('demo-fixture', 'demo-record-b', 'b')];

        $cases = [
            'missing file' => fn () => config()->set('macfood.publication.demo_blocklist.path', '/nonexistent/list.json'),
            'hash not pinned' => fn () => config()->set('macfood.publication.demo_blocklist.sha256', null),
            'other hash' => fn () => $this->useList($good, null, str_repeat('0', 64)),
            'fewer entries than expected' => fn () => $this->useList($good, 3),
            'repeated pair' => fn () => $this->useList([$good[0], $this->entry('demo-fixture', 'demo-record-a', 'c')]),
            'repeated hash' => fn () => $this->useList([$good[0], $this->entry('demo-fixture', 'other', 'a')]),
            'malformed hex' => fn () => $this->useList([['collection_hex' => 'XYZ', 'source_slug_hex' => '61', 'record_sha256' => hash('sha256', 'q')]]),
            'malformed sha' => fn () => $this->useList([['collection_hex' => '61', 'source_slug_hex' => '61', 'record_sha256' => 'abc']]),
            'other format' => fn () => $this->useList($good, null, null, 'something/v2'),
            'zero entries expected' => fn () => $this->useList([], 0),
        ];

        foreach ($cases as $name => $break) {
            config()->set('macfood.publication.demo_blocklist', ['path' => self::DEMO_FIXTURE, 'sha256' => self::DEMO_FIXTURE_SHA256, 'expected_entries' => 2]);
            $this->assertSame([$ordinary], $this->visibleIds('web_page'), "baseline before {$name}");

            $break();
            $this->assertFalse(DemoBlocklist::isAvailable(), $name);
            $this->assertSame(['demo_blocklist_unavailable'], app(PublicationGate::class)->evaluate(ArchiveRecipe::findOrFail($ordinary))->reasons, $name);
            foreach (PublicationPermission::SCOPES as $scope) {
                $this->assertSame([], $this->visibleIds($scope), "{$name}: {$scope}");
            }
        }
    }
}
