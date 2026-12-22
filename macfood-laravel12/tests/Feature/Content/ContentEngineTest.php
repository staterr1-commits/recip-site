<?php

namespace Tests\Feature\Content;

use App\Content\Analysis\FieldStatus;
use App\Content\Analysis\NearDuplicateIndex;
use App\Content\Analysis\TopicClassifier;
use App\Content\Engine\ContentEngine;
use App\Content\Engine\Demand\DataForSeoDemandProvider;
use App\Content\Engine\Demand\MockDemandProvider;
use App\Content\Pipeline\BriefBuilder;
use App\Content\Pipeline\Checks\FactCheck;
use App\Content\Pipeline\Checks\SeoCheck;
use App\Content\Pipeline\ContentPipeline;
use App\Content\Pipeline\Generation\MockTextGenerator;
use App\Content\Pipeline\PageBuilder;
use App\Content\Pipeline\Serp\MockSerpProvider;
use App\Content\Pipeline\SourceSelector;
use App\Content\Registry\DemoKeys;
use App\Content\Registry\RegistryBuilder;
use App\Content\Registry\Sources\ArchiveSource;
use App\Content\Registry\Sources\GutenbergCandidateSource;
use App\Content\Registry\Sources\LegacyRecipeSource;
use App\Models\ArchiveRecipe;
use App\Models\ContentCluster;
use App\Models\ContentPipelineItem;
use App\Models\ContentPipelineRun;
use App\Models\ContentRegistryEntry as E;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use App\Models\RecipeEdition;
use App\Support\Publication\PublicationGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * E8.2: registry over every source, analysis stages, duplicates across
 * sources, resumable runs, and the SEO engine — with the proof that sources,
 * rights and publication stay untouched.
 */
class ContentEngineTest extends TestCase
{
    use MakesArchiveRecords;
    use ResetsDatabase;

    private ?string $dir = null;

    private const TEXT = [
        'ingredients' => '["five eggs","six ounces of flour","beaten almonds","thin slices of citron"]',
        'directions' => '["Beat well five eggs.","Add six ounces of flour.","Flavour with beaten almonds, and add, if liked, thin slices of citron.","Bake in a mould in a moderate oven for one hour."]',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            array_map('unlink', glob($this->dir.'/*') ?: []);
            rmdir($this->dir);
        }
        parent::tearDown();
    }

    private function builder(): RegistryBuilder
    {
        return new RegistryBuilder(config('content_pipeline'), app(PublicationGate::class));
    }

    private function archiveOnly(): array
    {
        return [new ArchiveSource(config('content_pipeline'))];
    }

    private function pipeline(): ContentPipeline
    {
        $cfg = config('content_pipeline');

        return new ContentPipeline($cfg, new SourceSelector($cfg), new BriefBuilder, new MockTextGenerator,
            new FactCheck, new SeoCheck(new MockSerpProvider, $cfg), new PageBuilder, app(PublicationGate::class));
    }

    private function entry(string $type, string $key): E
    {
        return E::query()->where('source_type', $type)->where('source_key', $key)->firstOrFail();
    }

    private function archiveFingerprint(): string
    {
        return md5(json_encode(DB::table('archive_recipes')->orderBy('id')->get()->all()));
    }

    public function test_every_archive_record_gets_a_status_with_source_id_checksum_and_reason(): void
    {
        $ready = $this->insertArchive(['source_slug' => 'ready', 'title' => 'Almond Cake'] + self::TEXT);
        $g2 = $this->insertArchive(['source_slug' => 'g2', 'rights_group' => 2, 'needs_review' => true, 'title' => 'Fish Soup', 'ingredients' => '["fish","water","salt"]', 'directions' => '["Boil the fish in the water with salt."]']);
        $meta = $this->insertArchive(['source_slug' => 'meta', 'rights_group' => 3, 'content_policy' => 'metadata_only']);
        $rev = $this->insertArchive(['source_slug' => 'rev', 'needs_review' => true, 'quality_flags' => '["very_short"]', 'title' => 'Beef Stew', 'ingredients' => '["beef","onions"]', 'directions' => '["Stew the beef with onions slowly."]']);
        $food = $this->insertArchive(['source_slug' => 'soap', 'exclusion_reason' => 'non_food']);
        $dup = $this->insertArchive(['source_slug' => 'dup', 'exclusion_reason' => 'exact_duplicate', 'duplicate_of_id' => $ready]);
        $thin = $this->insertArchive(['source_slug' => 'thin', 'ingredients' => '["salt"]', 'directions' => '[]']);
        $before = $this->archiveFingerprint();

        $r = $this->builder()->analyse($this->archiveOnly());
        $this->builder()->resolve();

        $this->assertSame(7, $r['analysed']);
        $expect = [$ready => E::READY, $g2 => E::RIGHTS_UNRESOLVED, $meta => E::RIGHTS_UNRESOLVED, $rev => E::NEEDS_REVIEW,
            $food => E::REJECTED, $dup => E::DUPLICATE, $thin => E::DATA_INCOMPLETE];
        foreach ($expect as $id => $status) {
            $e = $this->entry(E::ARCHIVE, (string) $id);
            $this->assertSame($status, $e->status, "record {$id}");
            $this->assertSame(ArchiveRecipe::find($id)->record_sha256, $e->checksum);
            $this->assertNotEmpty($e->origin);
            if ($status !== E::READY) {
                $this->assertNotEmpty($e->reasons, "record {$id} has no reason");
            }
        }
        $this->assertSame(['rights_group_2:eu_status_not_established'], $this->entry(E::ARCHIVE, (string) $g2)->reasons);
        $this->assertSame(['catalog_excluded:non_food'], $this->entry(E::ARCHIVE, (string) $food)->reasons);
        $this->assertContains('flag:very_short', $this->entry(E::ARCHIVE, (string) $rev)->reasons);
        // The sources were only read.
        $this->assertSame($before, $this->archiveFingerprint());
        $this->assertSame(0, RecipeEdition::query()->count());
        $this->assertSame(0, PublicationPermission::query()->count());
    }

    public function test_analysis_separates_stated_unresolved_not_provided_and_labels_the_proposal(): void
    {
        $id = $this->insertArchive(['source_slug' => 'cake', 'title' => 'Almond Cake'] + self::TEXT);
        $this->builder()->analyse($this->archiveOnly());
        $e = $this->entry(E::ARCHIVE, (string) $id);

        $f = $e->field_status;
        $this->assertSame(FieldStatus::STATED, $f['weight']['status']);       // six ounces
        $this->assertSame(FieldStatus::UNRESOLVED, $f['temperature']['status']); // "a moderate oven", no number
        $this->assertSame(FieldStatus::STATED, $f['time']['status']);         // one hour
        $this->assertSame(FieldStatus::NOT_PROVIDED, $f['servings']['status']);
        $this->assertSame(FieldStatus::NOT_VERIFIED, $f['bibliography']['edition']['status']);
        $this->assertSame(FieldStatus::NOT_VERIFIED, $f['bibliography']['year']['status']);

        $p = $e->analysis['proposal'];
        $this->assertSame(FieldStatus::AI_PROPOSAL, $p['label']);
        $this->assertSame('mock', $p['generator']);
        $this->assertTrue($p['fact_check']['text_passed']);
        $this->assertContains('1861', $p['forbidden_facts']);
        $this->assertNotEmpty($e->analysis['stages']['8_gate']['reasons']);
        $this->assertFalse($e->analysis['stages']['8_gate']['visible']);
        $this->assertSame('cake_dessert', $e->classification['category']);
        $this->assertSame('cake_dessert/lemon_orange', $e->cluster_key); // citron
    }

    public function test_building_twice_analyses_nothing_new_and_a_changed_source_is_analysed_again(): void
    {
        $a = $this->insertArchive(['source_slug' => 'a'] + self::TEXT);
        $this->insertArchive(['source_slug' => 'b']);
        $this->assertSame(2, $this->builder()->analyse($this->archiveOnly())['analysed']);

        $again = $this->builder()->analyse($this->archiveOnly());
        $this->assertSame(0, $again['analysed']);
        $this->assertSame(2, $again['skipped_unchanged']);

        DB::table('archive_recipes')->where('id', $a)->update(['record_sha256' => str_repeat('9', 64)]);
        $third = $this->builder()->analyse($this->archiveOnly());
        $this->assertSame(1, $third['analysed']);
        $this->assertSame(2, E::query()->count(), 'no second row for the same material');
    }

    public function test_a_build_cut_off_by_time_continues_where_it_stopped(): void
    {
        foreach (range(1, 5) as $i) {
            $this->insertArchive(['source_slug' => "r{$i}"]);
        }
        $first = $this->builder()->analyse($this->archiveOnly(), null, 0.0);
        $this->assertSame('max_seconds', $first['stopped_by']);
        $this->assertSame(1, $first['analysed']);
        $rest = $this->builder()->analyse($this->archiveOnly());
        $this->assertSame(4, $rest['analysed']);
        $this->assertSame(1, $rest['skipped_unchanged']);
        $this->assertSame(5, E::query()->whereNotNull('analysed_at')->count());
    }

    public function test_near_duplicates_keep_the_more_usable_record(): void
    {
        $text = ['title' => 'Almond Cake'] + self::TEXT;
        $first = $this->insertArchive(['source_slug' => 'first'] + $text);
        $second = $this->insertArchive(['source_slug' => 'second'] + $text);
        $g2 = $this->insertArchive(['source_slug' => 'g2-first', 'collection' => 'svenska-koket', 'rights_group' => 2, 'needs_review' => true, 'title' => 'Fish', 'ingredients' => '["a fish","salt","butter"]', 'directions' => '["Fry the fish in butter with salt until brown on both sides."]']);
        $g1 = $this->insertArchive(['source_slug' => 'g1-later', 'title' => 'Fish', 'ingredients' => '["a fish","salt","butter"]', 'directions' => '["Fry the fish in butter with salt until brown on both sides."]']);

        $this->builder()->analyse($this->archiveOnly());
        $this->builder()->resolve();

        $this->assertSame(E::READY, $this->entry(E::ARCHIVE, (string) $first)->status);
        $dup = $this->entry(E::ARCHIVE, (string) $second);
        $this->assertSame(E::DUPLICATE, $dup->status);
        $this->assertSame('exact_text_duplicate_of:archive_recipe:'.$first, $dup->reasons[0]);
        $this->assertContains('was:READY', $dup->reasons);
        // The later record has cleared rights, the earlier one does not: the later one is kept.
        $kept = $this->entry(E::ARCHIVE, (string) $g1);
        $this->assertSame(E::READY, $kept->status);
        $this->assertStringContainsString('the other is RIGHTS_UNRESOLVED', $kept->duplicate['kept_because']);
        $this->assertSame(E::RIGHTS_UNRESOLVED, $this->entry(E::ARCHIVE, (string) $g2)->status);

        // The pipeline does not draft the registered duplicate.
        $run = $this->pipeline()->run(10, true, 'mock');
        $this->assertEqualsCanonicalizing([$first, $g1], array_column($run['items'], 'archive_recipe_id'));
    }

    public function test_pipeline_results_feed_back_drafts_processed_refusals_needs_review(): void
    {
        $ok = $this->insertArchive(['source_slug' => 'ok', 'title' => 'Almond Cake'] + self::TEXT);
        // Passes the registry, refused by the pipeline (stage 1: too long for one draft).
        $long = $this->insertArchive(['source_slug' => 'x', 'title' => 'Long Pudding', 'ingredients' => '["suet","flour"]', 'directions' => json_encode([str_repeat('Stir the pudding again. ', 600)])]);
        $this->builder()->analyse($this->archiveOnly());
        $this->builder()->resolve();
        $this->assertSame(2, E::query()->where('status', E::READY)->count());

        $this->pipeline()->run(10, true, 'mock', [], null, null, ['batch' => 1]);
        $this->builder()->resolve();

        $p = $this->entry(E::ARCHIVE, (string) $ok);
        $this->assertSame(E::PROCESSED, $p->status);
        $this->assertSame(RecipeEdition::query()->where('archive_recipe_id', $ok)->value('id'), $p->recipe_edition_id);
        $this->assertSame(RecipeEdition::STATUS_DRAFT, RecipeEdition::find($p->recipe_edition_id)->status);
        $this->assertSame(ContentPipelineItem::STATUS_REJECTED, ContentPipelineItem::query()->where('archive_recipe_id', $long)->value('status'));
        $n = $this->entry(E::ARCHIVE, (string) $long);
        $this->assertSame(E::NEEDS_REVIEW, $n->status);
        $this->assertSame('pipeline:too_long', $n->reasons[0]);
        $this->assertSame(0, PublicationPermission::query()->count());
        $this->assertFalse(app(PublicationGate::class)->evaluate(ArchiveRecipe::find($ok))->allowed);
    }

    public function test_gutenberg_candidates_and_legacy_recipes_are_registered_and_never_drafted(): void
    {
        $this->dir = sys_get_temp_dir().'/mf-gb-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $row = fn (string $key, string $status, array $more = []) => json_encode($more + [
            'pg_id' => '6677', 'line_from' => (int) explode(':', $key)[1], 'line_to' => 9, 'title_original' => 'Apple Pudding',
            'ingredients' => ['six apples', 'a pound of flour'], 'ingredients_from_prose' => [], 'directions' => ['Boil the apples in a cloth.'],
            'span_sha256' => hash('sha256', $key), 'status' => $status, 'reject_reasons' => $status === 'reject' ? ['too_short'] : [],
            'review_flags' => [], 'key' => $key,
        ]);
        file_put_contents($this->dir.'/decisions.jsonl', implode("\n", [$row('g6677:1', 'accept'), $row('g6677:2', 'reject'), $row('g6677:3', 'duplicate'), $row('g6677:4', 'review', ['review_flags' => ['short']])])."\n");
        file_put_contents($this->dir.'/MANIFEST.json', json_encode([['pg_id' => '6677', 'sha256' => str_repeat('a', 64), 'catalog' => ['Title' => 'A Book'], 'pg_header' => ['author' => 'Someone']]]));
        $recipe = Recipe::create(['title' => 'Soup', 'slug' => 'soup', 'status' => 'draft', 'locale' => 'en', 'instructions' => "Boil it.\nServe."]);
        $recipe->ingredients()->createMany([['position' => 1, 'raw' => '1 onion', 'name' => 'onion'], ['position' => 2, 'raw' => '2 l water', 'name' => 'water']]);

        $sources = [new GutenbergCandidateSource($this->dir.'/decisions.jsonl', $this->dir.'/MANIFEST.json'), new LegacyRecipeSource];
        $r = $this->builder()->analyse($sources);
        $this->builder()->resolve();

        $this->assertSame(4, $r['sources'][E::GUTENBERG]['read']);
        $this->assertSame(E::RIGHTS_UNRESOLVED, $this->entry(E::GUTENBERG, 'g6677:1')->status);
        $this->assertContains('not_imported:R6_and_D-1_open', $this->entry(E::GUTENBERG, 'g6677:1')->reasons);
        $this->assertSame(['r4:too_short'], $this->entry(E::GUTENBERG, 'g6677:2')->reasons);
        $this->assertSame(E::DUPLICATE, $this->entry(E::GUTENBERG, 'g6677:3')->status);
        $this->assertSame(hash('sha256', 'g6677:1'), $this->entry(E::GUTENBERG, 'g6677:1')->checksum);
        $this->assertSame(['not_in_catalogue:import_R6_not_permitted'], $this->entry(E::GUTENBERG, 'g6677:1')->analysis['stages']['8_gate']['reasons']);
        // g6677:4 has the same text as g6677:1: duplicate across the corpus.
        $this->assertSame(E::DUPLICATE, $this->entry(E::GUTENBERG, 'g6677:4')->status);

        $legacy = $this->entry(E::LEGACY, (string) $recipe->id);
        $this->assertSame(E::RIGHTS_UNRESOLVED, $legacy->status);
        $this->assertContains('origin_not_verified:O-7', $legacy->reasons);
        $this->assertSame(0, RecipeEdition::query()->count());

        // A source that cannot be read is reported, not skipped silently.
        $missing = $this->builder()->analyse([new GutenbergCandidateSource($this->dir.'/missing.jsonl', null)]);
        $this->assertFalse($missing['sources'][E::GUTENBERG]['available']);
    }

    public function test_demo_records_from_the_pinned_key_list_are_rejected_and_never_drafted(): void
    {
        $demo = $this->insertArchive(['source_slug' => 'demo-cake', 'title' => 'Almond Cake'] + self::TEXT);
        $real = $this->insertArchive(['source_slug' => 'real', 'title' => 'Beef Stew', 'ingredients' => '["beef","onions"]', 'directions' => '["Stew the beef with onions slowly."]']);
        $this->dir = sys_get_temp_dir().'/mf-demo-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $csv = $this->dir.'/keys.csv';
        file_put_contents($csv, "n,key,collection,source_slug,record_sha256_in_import\n1,victorian-britain/demo-cake,victorian-britain,demo-cake,\n");
        $keys = DemoKeys::load($csv, hash_file('sha256', $csv), 1);
        $this->assertNull($keys->unavailable);
        $this->assertSame('SHA-256 differs from the pinned value', DemoKeys::load($csv, str_repeat('0', 64), 1)->unavailable);
        $this->assertSame('expected 196 keys, found 1', DemoKeys::load($csv, hash_file('sha256', $csv), 196)->unavailable);

        $out = $this->builder()->analyse([new ArchiveSource(config('content_pipeline'), $keys)], null, null, $keys);
        $this->builder()->resolve();
        $this->assertSame('available: 1 keys', $out['demo_keys']);
        $e = $this->entry(E::ARCHIVE, (string) $demo);
        $this->assertSame([E::REJECTED, ['demo_record:DEC-02', 'never_to_be_published']], [$e->status, $e->reasons]);
        $this->assertSame(E::READY, $this->entry(E::ARCHIVE, (string) $real)->status);

        $run = $this->pipeline()->run(10, true, 'mock');
        $this->assertSame([$real], array_column($run['items'], 'archive_recipe_id'));
    }

    public function test_an_interrupted_run_resumes_without_repeating_or_duplicating_work(): void
    {
        foreach (range(1, 6) as $i) {
            $this->insertArchive(['source_slug' => "c{$i}", 'title' => "Almond Cake Number {$i}", 'ingredients' => json_encode(["{$i} eggs", 'flour', 'almonds']), 'directions' => json_encode(["Beat {$i} eggs with flour and almonds.", 'Bake in a mould.'])]);
        }
        $n = 0;
        try {
            $this->pipeline()->run(10, true, 'mock', [], null, function () use (&$n) {
                if (++$n === 3) {
                    throw new RuntimeException('process killed');
                }
            }, ['batch' => 2]);
            $this->fail('the run was not interrupted');
        } catch (RuntimeException) {
        }
        $run = ContentPipelineRun::query()->sole();
        $this->assertSame('running', $run->status);
        $this->assertSame(3, ContentPipelineItem::query()->count());
        $this->assertNotNull($run->cursor);

        $resumed = $this->pipeline()->run(10, true, 'mock', [], null, null, ['resume' => $run]);
        $this->assertSame(3, $resumed['stats']['processed']);
        $run->refresh();
        $this->assertSame('completed', $run->status);
        $this->assertSame(6, $run->requested);
        $this->assertSame(6, ContentPipelineItem::query()->where('run_id', $run->id)->count());
        $this->assertSame(6, RecipeEdition::query()->distinct()->count('archive_recipe_id'));
        $this->assertSame(6, RecipeEdition::query()->count());

        // Nothing is left to do: a further run selects nothing.
        $this->assertSame(0, $this->pipeline()->run(10, true, 'mock')['stats']['processed']);
    }

    public function test_retry_errors_reprocesses_only_failed_items(): void
    {
        $a = $this->insertArchive(['source_slug' => 'a', 'title' => 'Almond Cake'] + self::TEXT);
        $b = $this->insertArchive(['source_slug' => 'b', 'title' => 'Ab', 'collection' => 'australian-table'] + self::TEXT);
        $run = ContentPipelineRun::create(['algorithm_version' => 'e8.1', 'mode' => 'mock', 'provider' => 'mock', 'serp_provider' => 'mock', 'models' => [], 'status' => 'completed']);
        ContentPipelineItem::create(['run_id' => $run->id, 'archive_recipe_id' => $a, 'based_on_sha256' => 'x', 'status' => 'rejected', 'stage' => 'generate', 'reasons' => ['error:RuntimeException:timeout']]);
        ContentPipelineItem::create(['run_id' => $run->id, 'archive_recipe_id' => $b, 'based_on_sha256' => 'x', 'status' => 'rejected', 'stage' => 'seo_check', 'reasons' => ['title_length:2']]);

        $this->assertSame(0, $this->pipeline()->run(10, true, 'mock')['stats']['processed'], 'refused records are not re-run by default');
        $retry = $this->pipeline()->run(10, true, 'mock', [], null, null, ['retry' => 'errors']);
        $this->assertSame([$a], array_column($retry['items'], 'archive_recipe_id'));
    }

    public function test_a_draft_whose_log_item_was_lost_is_recovered_once(): void
    {
        $id = $this->insertArchive(['source_slug' => 'o'] + self::TEXT);
        $run = ContentPipelineRun::create(['algorithm_version' => 'e8.1', 'mode' => 'mock', 'provider' => 'mock', 'serp_provider' => 'mock', 'models' => [], 'status' => 'running', 'started_at' => now()->subMinute()]);
        RecipeEdition::createFor(ArchiveRecipe::find($id), ['title' => 'x', 'ingredients' => ['a'], 'directions' => ['b'], 'editor_notes' => ContentPipeline::EDITOR_NOTE]);

        $this->assertSame(1, ContentPipeline::recoverOrphans());
        $this->assertSame(0, ContentPipeline::recoverOrphans());
        $item = ContentPipelineItem::query()->sole();
        $this->assertSame([$run->id, 'drafted', ['recovered_after_interruption']], [$item->run_id, $item->status, $item->reasons]);
    }

    public function test_draft_page_passes_the_e1_parser_as_noindex(): void
    {
        $this->insertArchive(['source_slug' => 'ok', 'title' => 'Almond Cake'] + self::TEXT);
        $item = $this->pipeline()->run(1, true, 'mock')['items'][0];
        $this->assertSame('drafted', $item['status']);
        $this->assertSame(['noindex' => true, 'titles' => 1, 'descriptions' => 1, 'h1' => 1], $item['page']['e1']);
    }

    public function test_near_duplicate_index_and_classifier_are_deterministic(): void
    {
        $idx = new NearDuplicateIndex(64, 16);
        $s1 = NearDuplicateIndex::shingles(['2 cups flour', '1 egg', 'salt'], ['Mix the flour with the egg and salt, knead well and bake.']);
        $this->assertSame($idx->signature($s1), (new NearDuplicateIndex(64, 16))->signature($s1));
        $this->assertSame(1.0, NearDuplicateIndex::similarity($idx->signature($s1), NearDuplicateIndex::unpack(NearDuplicateIndex::pack($idx->signature($s1)))));

        $c = new TopicClassifier;
        $this->assertSame('cake_dessert', $c->classify('Coffee Cake', [], [])['category']);
        $this->assertSame('poultry', $c->classify('Creamed Chicken', ['1 chicken', 'cream'], ['Stew it.'])['category']);
        $this->assertSame('other', $c->classify('Hominy Croquettes', ['hominy', 'bread crumbs', '1 egg'], ['Roll in bread crumbs and fry.'])['category']);
        $this->assertSame('title:cake', $c->classify('Coffee Cake', [], [])['evidence']['category']);
    }

    public function test_engine_builds_clusters_scores_and_waves_with_mock_labels(): void
    {
        foreach (['Almond Cake', 'Lemon Cake', 'Fish Soup', 'Beef Stew'] as $i => $title) {
            $this->insertArchive(['source_slug' => "e{$i}", 'title' => $title, 'ingredients' => json_encode(["{$i} pounds of beef", 'water', 'salt']), 'directions' => json_encode(["Stew {$i} hours slowly with water and salt."])]);
        }
        $this->insertArchive(['source_slug' => 'g2', 'rights_group' => 2, 'needs_review' => true, 'title' => 'Apple Cake', 'ingredients' => '["apples","flour"]', 'directions' => '["Bake the apples with flour."]']);
        $this->builder()->analyse($this->archiveOnly());
        $this->builder()->resolve();

        $cfg = config('content_pipeline');
        $cfg['engine']['waves'] = ['count' => 2, 'size' => 3];
        $out = (new ContentEngine($cfg, new MockDemandProvider, new MockSerpProvider, 10))->run();

        $this->assertSame('MOCK', $out['demand']['label']);
        $this->assertSame(0.0, $out['demand']['cost_usd']);
        $this->assertGreaterThan(0, $out['clusters']);
        $cluster = ContentCluster::query()->orderByDesc('opportunity_score')->first();
        $this->assertSame('MOCK', $cluster->demand['label']);
        $this->assertArrayHasKey('factors', $cluster->signals);
        $this->assertSame(5, array_sum(array_column($out['waves']['planned'], 'materials')));
        $this->assertSame(E::READY, array_key_first($out['waves']['planned'][0]['by_status']), 'draftable materials come first');
        $this->assertSame(['none: rights cleared; the pipeline can draft it now'], array_values(array_intersect_key(
            $out['waves']['planned'][0]['prerequisites'], [E::READY => 1])));
        $this->assertSame(5, E::query()->whereNotNull('wave')->count());
        $this->assertSame('historical berry cake and dessert recipes', ContentEngine::keyword('cake_dessert', 'berries'));
    }

    public function test_dataforseo_demand_request_shape_and_cost(): void
    {
        Http::fake(['api.dataforseo.com/*' => Http::response(['tasks' => [['cost' => 0.075, 'result' => [
            ['keyword' => 'historical rice recipes', 'search_volume' => 320, 'competition_index' => 40, 'cpc' => 0.5],
        ]]]])]);
        $p = new DataForSeoDemandProvider(['login' => 'l', 'password' => 'p', 'location_code' => 2840, 'language_code' => 'en'], ['usd_per_call' => 0.09, 'keywords_per_call' => 1000]);

        $out = $p->volumes(['historical rice recipes']);
        $this->assertSame(['volume' => 320, 'competition' => 0.4, 'cpc' => 0.5], $out['rows']['historical rice recipes']);
        $this->assertSame(0.075, $out['cost_usd']);
        $this->assertSame(0.18, $p->estimate(1500));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/v3/keywords_data/google_ads/search_volume/live')
            && $r[0]['keywords'] === ['historical rice recipes'] && $r->hasHeader('Authorization'));
    }

    public function test_commands_refuse_paid_calls_and_the_working_database(): void
    {
        Http::fake();
        $this->artisan('content:engine', ['--demand' => 'dataforseo'])->assertFailed();
        $this->artisan('content:engine', ['--estimate' => true, '--demand' => 'dataforseo', '--serp' => 'dataforseo'])->assertSuccessful();
        Http::assertNothingSent();

        $this->artisan('content:registry', ['--sources' => 'archive'])->assertSuccessful();
        $this->artisan('content:engine')->assertSuccessful();

        config(['database.connections.'.config('database.default').'.database' => '/x/macfood']);
        $this->artisan('content:registry')->assertFailed();
        $this->artisan('content:engine')->assertFailed();
    }
}
