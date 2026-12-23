<?php

namespace Tests\Feature\Content;

use App\Content\Cycle\CycleProcessor;
use App\Content\Pipeline\BriefBuilder;
use App\Content\Pipeline\Checks\FactCheck;
use App\Content\Pipeline\Checks\SeoCheck;
use App\Content\Pipeline\ContentPipeline;
use App\Content\Pipeline\Generation\MockTextGenerator;
use App\Content\Pipeline\PageBuilder;
use App\Content\Pipeline\Serp\MockSerpProvider;
use App\Content\Pipeline\SourceSelector;
use App\Content\Registry\RegistryBuilder;
use App\Content\Registry\Sources\ArchiveSource;
use App\Content\Registry\Sources\LegacyRecipeSource;
use App\Content\Wave\RightsDossier;
use App\Content\Wave\WaveSelector;
use App\Jobs\ContentCycleBatch;
use App\Models\ArchiveRecipe;
use App\Models\ContentRegistryEntry as E;
use App\Models\PublicationPermission;
use App\Support\Publication\PublicationGate;
use App\Support\Publication\WaveApplier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * E8.3: the full cycle of every registry material (queue, resumable,
 * idempotent), the first-wave selection and the legal publication chain:
 * nothing becomes public without decisions by a person, and with them it
 * does — through the gate, never around it.
 */
class FullCycleAndWaveTest extends TestCase
{
    use GrantsPublication;
    use MakesArchiveRecords;
    use ResetsDatabase;

    private const TEXT = [
        'ingredients' => '["five eggs","six ounces of flour","beaten almonds","thin slices of citron"]',
        'directions' => '["Beat well five eggs.","Add six ounces of flour.","Flavour with beaten almonds, and add, if liked, thin slices of citron.","Bake in a mould in a moderate oven for one hour."]',
    ];

    /** A one-key demonstration list (DEC-02), pinned as the wave requires. */
    private function pinDemoKeys(string $collection = 'nowhere', string $slug = 'no-demo'): void
    {
        $csv = tempnam(sys_get_temp_dir(), 'mf-demo-');
        $this->beforeApplicationDestroyed(fn () => @unlink($csv));
        file_put_contents($csv, "n,key,collection,source_slug,record_sha256_in_import\n1,{$collection}/{$slug},{$collection},{$slug},\n");
        config(['content_pipeline.engine.demo_keys' => ['path' => $csv, 'sha256' => hash_file('sha256', $csv), 'expected' => 1]]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->pinDemoKeys();
        Storage::fake('local');
    }

    private function registry(): void
    {
        $b = new RegistryBuilder(config('content_pipeline'), app(PublicationGate::class));
        $b->analyse([new ArchiveSource(config('content_pipeline')), new LegacyRecipeSource]);
        $b->resolve();
    }

    private function pipeline(): ContentPipeline
    {
        $cfg = config('content_pipeline');

        return new ContentPipeline($cfg, new SourceSelector($cfg), new BriefBuilder, new MockTextGenerator,
            new FactCheck, new SeoCheck(new MockSerpProvider, $cfg), new PageBuilder, app(PublicationGate::class));
    }

    private function cycle(): array
    {
        return (new CycleProcessor(ContentCycleBatch::sources(), app(PublicationGate::class)))->process(E::query()->orderBy('id')->cursor());
    }

    private function rec(string $slug, string $title, array $o = []): int
    {
        return $this->insertArchive($o + ['source_slug' => $slug, 'title' => $title, 'title_original' => $title, 'integrity_status' => 'ok'] + self::TEXT);
    }

    public function test_every_material_ends_the_cycle_with_a_result_and_a_concrete_reason(): void
    {
        $ready = $this->rec('ready', 'Almond Cake');
        $locked = $this->rec('locked', 'Fish Soup', ['rights_group' => 2, 'needs_review' => true, 'ingredients' => '["fish","water","salt"]', 'directions' => '["Boil the fish in the water with salt."]']);
        $meta = $this->insertArchive(['source_slug' => 'meta', 'rights_group' => 3, 'content_policy' => 'metadata_only']);
        $food = $this->insertArchive(['source_slug' => 'soap', 'exclusion_reason' => 'non_food']);
        $before = md5(json_encode(DB::table('archive_recipes')->orderBy('id')->get()->all()));

        $this->registry();
        $this->pipeline()->run(10, true, 'mock');
        $this->registry();
        $r = $this->cycle();

        $this->assertSame(0, $r['errors']);
        $e = fn (int $id) => E::query()->where('archive_recipe_id', $id)->firstOrFail();
        $this->assertSame(['edition_drafted', '8_handover'], [$e($ready)->cycle_result, $e($ready)->cycle_stage]);
        $this->assertSame('page_prepared', $e($locked)->cycle_result);
        $this->assertSame(E::RIGHTS_UNRESOLVED, $e($locked)->status, 'a prepared page is not a right to publish');
        Storage::disk('local')->assertExists($e($locked)->page_path);
        $this->assertNull(CycleProcessor::pageProblem(Storage::disk('local')->get($e($locked)->page_path)), 'noindex, one title/description/H1');
        $this->assertSame(['stopped', '4_structure', 'no_full_text:metadata_only'], [$e($meta)->cycle_result, $e($meta)->cycle_stage, $e($meta)->cycle_stop_reason]);
        $this->assertSame(['stopped', '2_provenance', 'catalog_excluded:non_food'], [$e($food)->cycle_result, $e($food)->cycle_stage, $e($food)->cycle_stop_reason]);
        $this->assertSame(0, E::query()->where('cycle_complete', false)->count(), 'no material is left without a final cycle result');

        // Idempotent: a second run changes nothing.
        $this->assertSame(['done' => 0, 'skipped' => 4], array_intersect_key($this->cycle(), ['done' => 1, 'skipped' => 1]));
        // Sources untouched; nothing visible.
        $this->assertSame($before, md5(json_encode(DB::table('archive_recipes')->orderBy('id')->get()->all())));
        $this->assertSame(0, ArchiveRecipe::query()->visibleOnSite(PublicationPermission::SCOPE_WEB_PAGE)->count());
    }

    public function test_a_failed_material_keeps_its_error_and_only_it_runs_again(): void
    {
        $a = $this->rec('a', 'Almond Cake');
        $this->registry();
        E::query()->update(['analysed_at' => null, 'last_error' => 'x']); // stops at 1_normalise
        $this->cycle();
        $this->assertSame('registry_analysis_error', E::query()->firstOrFail()->cycle_stop_reason);

        $this->registry(); // analysed again: the cycle opens again by itself
        $this->assertFalse(E::query()->firstOrFail()->cycle_complete);
        $this->assertSame(1, $this->cycle()['done']);
        $this->assertSame('page_prepared', E::query()->where('archive_recipe_id', $a)->firstOrFail()->cycle_result);
    }

    public function test_the_cycle_command_queues_batches_and_refuses_a_second_dispatch(): void
    {
        $this->rec('a', 'Almond Cake');
        $this->rec('b', 'Beef Stew', ['ingredients' => '["beef","onions"]', 'directions' => '["Stew the beef with onions slowly."]']);
        $this->registry();
        Queue::fake();
        $this->artisan('content:cycle', ['--dispatch' => true, '--batch' => 1])->assertSuccessful();
        Queue::assertPushedOn('content-cycle', ContentCycleBatch::class);
        Queue::assertPushed(ContentCycleBatch::class, 2);

        DB::table('jobs')->insert(['queue' => 'content-cycle', 'payload' => '{}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]);
        $this->artisan('content:cycle', ['--dispatch' => true])->assertFailed();
    }

    public function test_the_wave_holds_only_records_whose_remaining_reasons_are_human_decisions(): void
    {
        $good = $this->rec('good', 'Almond Cake');
        $unchecked = $this->rec('unchecked', 'Rice Pudding', ['integrity_status' => 'unchecked', 'ingredients' => '["rice","milk","sugar"]', 'directions' => '["Boil the rice in the milk with sugar."]']);
        $this->registry();
        $this->pipeline()->run(10, true, 'mock');
        $this->registry();
        $this->cycle();

        $sel = (new WaveSelector(app(PublicationGate::class)))->select(2500);
        $this->assertSame([$good], array_column($sel['items'], 'archive_recipe_id'));
        $this->assertSame(1, $sel['refused']['integrity_not_ok'] ?? 0);
        foreach ($sel['items'][0]['remaining_human_decisions'] as $reason) {
            $this->assertTrue(WaveSelector::isHumanDecision($reason), $reason);
        }
        $this->assertSame(0, ArchiveRecipe::query()->visibleOnSite(PublicationPermission::SCOPE_WEB_PAGE)->count(), 'selection decides nothing');
    }

    public function test_the_wave_refuses_demonstration_records_even_when_the_registry_did_not_label_them(): void
    {
        $good = $this->rec('good', 'Almond Cake');
        $this->registry();   // built without the key list: nothing labelled DEC-02
        $this->pipeline()->run(10, true, 'mock');
        $this->registry();
        $this->cycle();
        $collection = (string) DB::table('archive_recipes')->where('id', $good)->value('collection');

        $this->pinDemoKeys($collection, 'good');
        $sel = (new WaveSelector(app(PublicationGate::class)))->select(10);
        $this->assertSame([], $sel['items']);
        $this->assertSame(1, $sel['refused']['demo_record:DEC-02'] ?? 0);

        config(['content_pipeline.engine.demo_keys.path' => null]);
        $sel = (new WaveSelector(app(PublicationGate::class)))->select(10);
        $this->assertSame([], $sel['items'], 'fail closed without the key list');
        $this->assertSame(['demo_keys_unavailable: file not configured or not readable' => 1], $sel['refused']);
    }

    public function test_publishing_a_wave_needs_rights_cleared_by_a_person_and_goes_through_the_gate(): void
    {
        $id = $this->rec('good', 'Almond Cake');
        $this->registry();
        $this->pipeline()->run(10, true, 'mock');
        $this->registry();
        $this->cycle();
        $m = WaveSelector::manifest((new WaveSelector(app(PublicationGate::class)))->select(10), ['created_at' => 'test']);
        $applier = app(WaveApplier::class);

        // Wrong SHA-256: nothing at all.
        try {
            $applier->apply($m['json'], str_repeat('0', 64), self::TEST_EDITOR, 'wave 1');
            $this->fail('a wrong SHA-256 must be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('nothing applied', $e->getMessage());
        }

        // No source, no cleared rights: refused, and no permission is left behind.
        $this->assertSame([$id], array_column(json_decode($m['json'], true)['items'], 'archive_recipe_id'));
        $r = $applier->apply($m['json'], $m['sha256'], self::TEST_EDITOR, 'wave 1');
        $this->assertSame([], $r['published'], json_encode($r));
        $this->assertArrayHasKey($id, $r['refused']);
        $this->assertSame(0, PublicationPermission::query()->where('status', 'granted')->count());

        // A source whose rights a person cleared (test fixture via the real services).
        $source = $this->makeSource(['title' => 'A Cookery Book', 'profile' => RightsDossier::PROFILE]);
        DB::table('archive_recipes')->where('id', $id)->update(['bibliographic_source_id' => $source->id]);
        $dry = $applier->apply($m['json'], $m['sha256'], self::TEST_EDITOR, 'wave 1', dryRun: true);
        $this->assertSame([$id], $dry['published']);
        $this->assertSame(0, ArchiveRecipe::query()->visibleOnSite(PublicationPermission::SCOPE_WEB_PAGE)->count(), 'dry run rolled back');

        $r = $applier->apply($m['json'], $m['sha256'], self::TEST_EDITOR, 'wave 1');
        $this->assertSame([$id], $r['published']);
        $record = ArchiveRecipe::query()->findOrFail($id);
        $this->assertTrue(app(PublicationGate::class)->evaluate($record)->allowed);
        $this->assertSame([$id], ArchiveRecipe::query()->visibleOnSite(PublicationPermission::SCOPE_SITEMAP)->pluck('id')->all());
        $page = $this->get($record->url())->assertOk();
        $page->assertSee('application/ld+json', false);
        $this->assertSame([$id], $applier->apply($m['json'], $m['sha256'], self::TEST_EDITOR, 'wave 1')['already'], 'applying twice publishes nothing twice');
    }

    public function test_a_changed_source_record_is_never_published_from_an_old_manifest(): void
    {
        $id = $this->rec('good', 'Almond Cake');
        $this->registry();
        $this->pipeline()->run(10, true, 'mock');
        $this->registry();
        $this->cycle();
        $m = WaveSelector::manifest((new WaveSelector(app(PublicationGate::class)))->select(10), ['created_at' => 'test']);
        $source = $this->makeSource(['title' => 'A Cookery Book', 'profile' => RightsDossier::PROFILE]);
        DB::table('archive_recipes')->where('id', $id)->update(['bibliographic_source_id' => $source->id, 'record_sha256' => str_repeat('b', 64)]);

        $r = app(WaveApplier::class)->apply($m['json'], $m['sha256'], self::TEST_EDITOR, 'wave 1');
        $this->assertSame('source_changed_since_manifest', $r['refused'][$id]);
        $this->assertSame(0, ArchiveRecipe::query()->visibleOnSite(PublicationPermission::SCOPE_WEB_PAGE)->count());
    }

    public function test_the_text_only_profile_still_requires_every_component_cleared_in_every_jurisdiction(): void
    {
        $id = $this->rec('good', 'Almond Cake');
        $source = $this->makeSource(['title' => 'A Cookery Book', 'profile' => RightsDossier::PROFILE, 'cleared' => false]);
        DB::table('archive_recipes')->where('id', $id)->update(['bibliographic_source_id' => $source->id]);
        $this->setPublishedStatus(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id);
        $reasons = app(PublicationGate::class)->evaluate(ArchiveRecipe::query()->findOrFail($id))->reasons;
        $this->assertContains('rights_not_cleared:original_text:EU', $reasons);
        $this->assertContains('rights_not_cleared:digital_edition:US', $reasons);
        $this->assertNotContains('required_component_missing:illustrations', $reasons, 'a text-only edition shows no illustrations');
    }
}
