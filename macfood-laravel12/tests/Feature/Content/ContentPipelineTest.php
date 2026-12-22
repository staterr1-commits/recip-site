<?php

namespace Tests\Feature\Content;

use Anthropic\Client;
use App\Content\Pipeline\BriefBuilder;
use App\Content\Pipeline\Checks\FactCheck;
use App\Content\Pipeline\Checks\SeoCheck;
use App\Content\Pipeline\ContentPipeline;
use App\Content\Pipeline\CostEstimator;
use App\Content\Pipeline\Generation\AnthropicTextGenerator;
use App\Content\Pipeline\Generation\GeneratedDraft;
use App\Content\Pipeline\Generation\MockTextGenerator;
use App\Content\Pipeline\Generation\TextGenerator;
use App\Content\Pipeline\PageBuilder;
use App\Content\Pipeline\Serp\MockSerpProvider;
use App\Content\Pipeline\Serp\SerpProvider;
use App\Content\Pipeline\SourceSelector;
use App\Models\ArchiveRecipe;
use App\Models\ContentPipelineItem;
use App\Models\ContentPipelineRun;
use App\Models\PublicationPermission;
use App\Models\RecipeEdition;
use App\Support\Publication\PublicationGate;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * E8: the eight stages on archive records, from source to draft edition,
 * with the proof that nothing is published, granted or changed.
 */
class ContentPipelineTest extends TestCase
{
    use MakesArchiveRecords;
    use ResetsDatabase;

    private const CAKE = [
        'title' => 'A Cake without Butter', 'source_slug' => 'cake', 'culture' => 'australia',
        'ingredients' => '["five eggs","six ounces of flour","beaten almonds","thin slices of citron"]',
        'directions' => '["Beat well five eggs.","Add six ounces of flour.","Flavour with beaten almonds, and add, if liked, thin slices of citron.","Bake in a mould in a moderate oven."]',
        'source_author' => 'Edward Abbott', 'source_year' => '1864',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function pipeline(?TextGenerator $gen = null, ?SerpProvider $serp = null): ContentPipeline
    {
        $cfg = config('content_pipeline');

        return new ContentPipeline($cfg, new SourceSelector($cfg), new BriefBuilder, $gen ?? new MockTextGenerator,
            new FactCheck, new SeoCheck($serp ?? new MockSerpProvider, $cfg), new PageBuilder, app(PublicationGate::class));
    }

    private function cake(array $extra = []): int
    {
        return $this->insertArchive(array_merge(self::CAKE, $extra));
    }

    public function test_stage_1_selects_only_rights_cleared_reviewed_unique_records_without_an_edition(): void
    {
        $ok = $this->cake();
        $this->insertArchive(['source_slug' => 'g2', 'rights_group' => 2]);
        $this->insertArchive(['source_slug' => 'meta', 'content_policy' => 'metadata_only']);
        $this->insertArchive(['source_slug' => 'rev', 'needs_review' => true]);
        $this->insertArchive(['source_slug' => 'ex', 'exclusion_reason' => 'non_food']);
        $this->insertArchive(['source_slug' => 'dup', 'duplicate_of_id' => $ok]);
        $edited = $this->insertArchive(['source_slug' => 'ed']);
        RecipeEdition::createFor(ArchiveRecipe::find($edited), ['title' => 'x', 'ingredients' => ['a'], 'directions' => ['b']]);

        $ids = (new SourceSelector(config('content_pipeline')))->query()->pluck('id')->all();
        $this->assertSame([$ok], $ids);
    }

    public function test_full_cycle_saves_a_draft_edition_and_publishes_nothing(): void
    {
        $id = $this->cake();
        $before = (array) DB::table('archive_recipes')->find($id);
        $permissions = PublicationPermission::query()->count();

        $result = $this->pipeline()->run(10, true, 'mock');

        $item = $result['items'][0];
        $this->assertSame('drafted', $item['status'], json_encode($item['reasons']));
        $this->assertSame('draft', $item['stage']);

        // 8. A draft edition tied to the exact source version.
        $edition = RecipeEdition::query()->findOrFail($item['edition_id']);
        $this->assertSame(RecipeEdition::STATUS_DRAFT, $edition->status);
        $this->assertSame($before['record_sha256'], $edition->based_on_sha256);
        $this->assertNull($edition->approved_at);
        $this->assertSame(['Five eggs', 'Six ounces of flour', 'Beaten almonds', 'Thin slices of citron'], $edition->ingredients);

        // 7. The gate was asked, not changed: still invisible, nothing granted.
        $this->assertFalse($item['gate']['visible_now']);
        $this->assertContains('permission_missing', $item['gate']['gate_reasons']);
        $this->assertSame($permissions, PublicationPermission::query()->count());
        $this->assertSame(0, $result['stats']['publication_permissions_changed']);
        $this->assertSame($before, (array) DB::table('archive_recipes')->find($id), 'the archive record must not change');
        $this->assertFalse(app(PublicationGate::class)->evaluate(ArchiveRecipe::find($id))->allowed);

        // 6. The page: noindex, marked as a draft, credits the source, keeps the original.
        $html = Storage::disk('local')->get($item['page']['path']);
        $this->assertSame($item['page']['sha256'], hash('sha256', $html));
        $this->assertStringContainsString('<meta name="robots" content="noindex,nofollow">', $html);
        $this->assertStringContainsString('Draft · not published', $html);
        $this->assertStringContainsString('Original text, unchanged', $html);
        $this->assertStringContainsString('The source edition has not been confirmed yet', $html); // credit only through AttributionPresenter

        // Run log with every stage.
        $row = ContentPipelineItem::query()->sole();
        $this->assertSame($edition->id, $row->recipe_edition_id);
        foreach (['brief', 'generated', 'fact_check', 'seo_check', 'gate'] as $col) {
            $this->assertNotEmpty($row->{$col}, $col);
        }
        $this->assertTrue($row->fact_check['passed']);
        $this->assertSame(1, ContentPipelineRun::query()->sole()->drafted);

        // The public page shows approved editions only, so a draft changes nothing there.
        $this->assertSame(0, RecipeEdition::query()->where('status', RecipeEdition::STATUS_APPROVED)->count());
    }

    public function test_second_run_skips_the_record_that_already_has_a_draft(): void
    {
        $this->cake();
        $this->pipeline()->run(10, true, 'mock');
        $this->assertSame(0, $this->pipeline()->run(10, true, 'mock')['stats']['processed']);
        $this->assertSame(1, RecipeEdition::query()->count());
    }

    public function test_dry_run_runs_every_stage_and_writes_nothing(): void
    {
        $this->cake();
        $result = $this->pipeline()->run(10, false, 'dry_run');

        $this->assertSame('dry_run_ok', $result['items'][0]['status']);
        $this->assertNull($result['items'][0]['page']['path']);
        $this->assertSame(0, RecipeEdition::query()->count());
        $this->assertSame(0, ContentPipelineRun::query()->count());
        $this->assertSame(0, ContentPipelineItem::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /**
     * @dataProvider faults
     */
    public function test_stage_4_rejects_what_the_source_does_not_say(string $fault, string $reason): void
    {
        $this->cake();
        $result = $this->pipeline(new MockTextGenerator([$fault]))->run(10, true, 'mock');

        $item = $result['items'][0];
        $this->assertSame('rejected', $item['status']);
        $this->assertSame('fact_check', $item['stage']);
        $this->assertNotEmpty(array_filter($item['reasons'], fn ($r) => str_starts_with($r, $reason)), json_encode($item['reasons']));
        $this->assertSame(0, RecipeEdition::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public static function faults(): array
    {
        return [
            'added ingredient' => ['add_ingredient', 'ingredient_count_changed'],
            'invented year' => ['add_year', 'names_unverified_fact:1864'],
            'invented time and temperature' => ['add_time', 'number_not_in_source'],
            'dropped step' => ['drop_step', 'steps_lost_content'],
        ];
    }

    public function test_stage_4_rejects_a_record_that_changed_after_the_brief(): void
    {
        $id = $this->cake();
        $gen = new class(fn () => DB::table('archive_recipes')->where('id', $id)->update(['record_sha256' => str_repeat('f', 64)])) implements TextGenerator
        {
            public function __construct(private $sideEffect) {}

            public function name(): string
            {
                return 'mock';
            }

            public function write($brief): GeneratedDraft
            {
                ($this->sideEffect)();

                return (new MockTextGenerator)->write($brief);
            }

            public function review($brief, $draft): array
            {
                return (new MockTextGenerator)->review($brief, $draft);
            }
        };

        $item = $this->pipeline($gen)->run(10, true, 'mock')['items'][0];
        $this->assertContains('source_changed_since_brief', $item['reasons']);
        $this->assertSame(0, RecipeEdition::query()->count());
    }

    public function test_stage_5_refuses_a_second_page_for_the_same_recipe(): void
    {
        $first = $this->cake();
        $twin = $this->cake(['source_slug' => 'cake-2', 'record_sha256' => str_repeat('b', 64)]);

        // Dry run: nothing is stored, so the twin is caught inside the run.
        $dry = collect($this->pipeline()->run(10, false, 'dry_run')['items'])->keyBy('archive_recipe_id');
        $this->assertSame('dry_run_ok', $dry[$first]['status']);
        $this->assertSame('rejected', $dry[$twin]['status']);
        $this->assertSame(["duplicate_of_run_draft:{$first}"], $dry[$twin]['reasons']);

        // Stored run: the first draft is saved, the twin is refused against it.
        $byId = collect($this->pipeline()->run(10, true, 'mock')['items'])->keyBy('archive_recipe_id');
        $this->assertSame('drafted', $byId[$first]['status']);
        $this->assertSame('rejected', $byId[$twin]['status']);
        $this->assertContains("duplicate_of_edited_record:{$first}", $byId[$twin]['reasons']);
        $this->assertSame(1, RecipeEdition::query()->count());
    }

    public function test_stage_5_flags_a_title_copied_from_a_ranking_page(): void
    {
        $this->cake();
        $serp = new MockSerpProvider(['a cake without butter' => [['title' => 'A Cake Without Butter', 'url' => 'https://example.org/x']]]);

        $item = $this->pipeline(null, $serp)->run(10, true, 'mock')['items'][0];
        $this->assertContains('title_close_to_serp:1.00', $item['reasons']);
        $this->assertSame(1.0, $item['seo']['serp_closest_title']);
    }

    public function test_claude_adapter_sends_structured_requests_through_the_official_sdk(): void
    {
        $this->cake();
        $history = [];
        $writer = json_encode(['title' => 'A Cake without Butter', 'intro' => 'A plain cake made with eggs, flour and almonds instead of butter.',
            'ingredients' => ['Five eggs', 'Six ounces of flour', 'Beaten almonds', 'Thin slices of citron'],
            'steps' => ['Beat five eggs well.', 'Add six ounces of flour.', 'Flavour with beaten almonds and, if liked, add thin slices of citron.', 'Bake in a mould in a moderate oven.'],
            'meta_description' => 'A Cake without Butter: an old recipe made with eggs, flour, beaten almonds and citron, baked in a moderate oven.']);
        $stack = HandlerStack::create(new MockHandler([
            $this->apiMessage($writer, 900, 300),
            $this->apiMessage('{"unsupported":[]}', 1200, 20),
        ]));
        $stack->push(Middleware::history($history));
        $client = new Client(apiKey: 'test-key', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0]);

        $item = $this->pipeline(new AnthropicTextGenerator($client, config('content_pipeline.roles')))->run(10, true, 'live')['items'][0];

        $this->assertSame('drafted', $item['status'], json_encode($item['reasons']));
        $this->assertSame(['writer_in' => 900, 'writer_out' => 300, 'reviewer_in' => 1200, 'reviewer_out' => 20], $item['tokens']);
        $this->assertCount(2, $history);
        $body = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertSame('claude-opus-5-6', $body['model']);
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
        $this->assertSame('medium', $body['output_config']['effort']);
        $this->assertSame('default', $body['fallbacks']);
        $this->assertStringContainsString('server-side-fallback-2026-07-01', $history[0]['request']->getHeaderLine('anthropic-beta'));
        $this->assertStringContainsString('Never add an ingredient', $body['system'][0]['text']);
        $this->assertGreaterThan(0, ContentPipelineItem::query()->sole()->cost_usd);
    }

    public function test_claude_adapter_refuses_an_answer_that_did_not_finish(): void
    {
        $this->cake();
        $stack = HandlerStack::create(new MockHandler([$this->apiMessage('{"title":', 900, 4000, 'max_tokens')]));
        $client = new Client(apiKey: 'test-key', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0]);

        $item = $this->pipeline(new AnthropicTextGenerator($client, config('content_pipeline.roles')))->run(10, true, 'live')['items'][0];
        $this->assertSame('rejected', $item['status']);
        $this->assertStringContainsString('stop reason max_tokens', $item['reasons'][0]);
        $this->assertSame(0, RecipeEdition::query()->count());
    }

    public function test_command_guards(): void
    {
        $this->cake();
        config(['content_pipeline.enabled' => false]);
        $this->artisan('content:pipeline', ['--limit' => 5])->assertFailed();
        $this->artisan('content:pipeline', ['--provider' => 'anthropic', '--dry-run' => true])->assertFailed();
        $this->artisan('content:pipeline', ['--serp' => 'dataforseo', '--dry-run' => true])->assertFailed();
        $this->assertSame(0, ContentPipelineRun::query()->count());

        config(['database.connections.'.config('database.default').'.database' => '/x/macfood']);
        $this->artisan('content:pipeline', ['--dry-run' => true])->assertFailed();
    }

    public function test_command_dry_run_and_mock_run(): void
    {
        $this->cake();
        $this->artisan('content:pipeline', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, RecipeEdition::query()->count());

        config(['content_pipeline.enabled' => true]);
        $this->artisan('content:pipeline', ['--limit' => 5])->assertSuccessful();
        $this->assertSame(1, RecipeEdition::query()->where('status', 'draft')->count());
    }

    public function test_short_source_title_gets_a_descriptor_not_a_rejection(): void
    {
        $this->insertArchive(['title' => 'Absinthe', 'source_slug' => 'abs', 'ingredients' => '["wormwood","spirit"]', 'directions' => '["Steep the wormwood in the spirit."]']);
        $item = $this->pipeline()->run(10, true, 'mock')['items'][0];
        $this->assertSame('drafted', $item['status'], json_encode($item['reasons']));
        $this->assertSame('Absinthe (historical recipe)', RecipeEdition::query()->sole()->title);
    }

    public function test_cost_projection(): void
    {
        $cfg = config('content_pipeline');
        $avg = ['writer_in' => 1000, 'writer_out' => 500, 'reviewer_in' => 1500, 'reviewer_out' => 50];
        $p = CostEstimator::project($cfg, $avg, 1000, ['writer' => 'claude-opus-5-6', 'reviewer' => 'claude-opus-5-6'], false, 1.0, 'standard');
        // (1000*4 + 500*20 + 1500*4 + 50*20) per item / 1M * 1000 items = 21.00
        $this->assertSame(21.0, $p['ai_usd']);
        $this->assertSame(0.6, $p['serp_usd']);
        $this->assertSame(10.5, CostEstimator::project($cfg, $avg, 1000, ['writer' => 'claude-opus-5-6', 'reviewer' => 'claude-opus-5-6'], true, 1.0, 'none')['ai_usd']);
    }

    private function apiMessage(string $text, int $in, int $out, string $stop = 'end_turn'): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-6',
            'content' => [['type' => 'text', 'text' => $text]],
            'stop_reason' => $stop, 'stop_sequence' => null,
            'usage' => ['input_tokens' => $in, 'output_tokens' => $out, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0],
        ]));
    }
}
