<?php

namespace App\Content\Pipeline;

use App\Content\Pipeline\Checks\FactCheck;
use App\Content\Pipeline\Checks\SeoCheck;
use App\Content\Pipeline\Generation\TextGenerator;
use App\Models\ArchiveRecipe;
use App\Models\ContentPipelineItem;
use App\Models\ContentPipelineRun;
use App\Models\PublicationPermission;
use App\Models\RecipeEdition;
use App\Seo\Audit\HtmlPage;
use App\Support\Publication\DemoBlocklist;
use App\Support\Publication\PublicationGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * E8: the eight stages for one record, and a run over many.
 *
 *   1 source → 2 brief → 3 generate → 4 facts and provenance → 5 duplicates
 *   and SEO → 6 page → 7 hand-over to the publication gate → 8 draft edition
 *
 * The only writes are the run log, the page file and a RecipeEdition in
 * status "draft". Nothing is approved, granted or published here: an editor
 * approves the edition and, separately, the publication is decided as
 * before. With $persist = false (dry run) nothing is written at all.
 */
final class ContentPipeline
{
    public const EDITOR_NOTE = 'Prepared for reading from the original transcription with machine assistance and checked against it. The original text is kept unchanged below.';

    /** @var array<string, float> milliseconds per stage */
    private array $stageMs = [];

    public function __construct(
        private readonly array $cfg,
        private readonly SourceSelector $selector,
        private readonly BriefBuilder $briefs,
        private readonly TextGenerator $generator,
        private readonly FactCheck $facts,
        private readonly SeoCheck $seo,
        private readonly PageBuilder $pages,
        private readonly PublicationGate $gate,
    ) {}

    /**
     * A run over at most $limit records.
     *
     * Stored runs are resumable: the run is "running" until it ends; after
     * every record its cursor moves on, and every $options['batch'] records
     * the statistics so far are saved as a checkpoint. A run that was cut
     * off (process killed, error, --max-seconds) is continued with
     * $options['resume'] = the run: records that already have a draft are
     * never selected again (they have an edition), refused records are
     * skipped unless $options['retry'] is "errors" or "rejected", and an
     * item is updated, never duplicated, when it is processed again.
     *
     * @param  array{resume?: ?ContentPipelineRun, retry?: ?string, batch?: int, max_seconds?: ?float, sleep_ms?: int}  $options
     * @return array{run: ?ContentPipelineRun, items: list<array>, stats: array}
     */
    public function run(int $limit, bool $persist, string $mode, array $ids = [], ?string $collection = null, ?callable $progress = null, array $options = []): array
    {
        $this->stageMs = [];
        $started = microtime(true);
        $batch = max(1, (int) ($options['batch'] ?? 100));
        $maxSeconds = $options['max_seconds'] ?? null;
        $sleepMs = max(0, (int) ($options['sleep_ms'] ?? 0));
        $retry = $options['retry'] ?? null;

        $run = $options['resume'] ?? null;
        if ($run === null && $persist) {
            $run = ContentPipelineRun::create([
                'algorithm_version' => $this->cfg['algorithm_version'],
                'mode' => $mode,
                'provider' => $this->generator->name(),
                'serp_provider' => $this->cfg['serp']['provider'],
                'models' => collect($this->cfg['roles'])->map(fn ($r) => $this->generator->name() === 'mock' ? 'mock' : $r['model'])->all(),
                'started_at' => now(),
                'status' => 'running',
                'options' => ['limit' => $limit, 'ids' => $ids, 'collection' => $collection, 'retry' => $retry, 'batch' => $batch, 'max_seconds' => $maxSeconds, 'sleep_ms' => $sleepMs],
            ]);
        } elseif ($run !== null) {
            $run->update(['status' => 'running']);
        }
        $permissionsBefore = PublicationPermission::query()->count();
        $recovered = $persist ? self::recoverOrphans() : 0;

        $items = [];
        $counts = ['drafted' => 0, 'rejected' => 0, 'dry_run_ok' => 0];
        $tokens = ['writer_in' => 0, 'writer_out' => 0, 'reviewer_in' => 0, 'reviewer_out' => 0];
        $reasons = [];
        $serpCost = 0.0;
        $errors = 0;
        $stoppedBy = null;

        foreach ($this->selector->candidates($limit, $ids, $collection, $persist, $retry) as $recipe) {
            if ($maxSeconds !== null && microtime(true) - $started >= $maxSeconds) {
                $stoppedBy = 'max_seconds';
                break;
            }
            $item = $this->one($recipe, $run, $persist);
            $items[] = $item;
            $counts[$item['status']]++;
            foreach ($item['reasons'] as $r) {
                $k = explode(':', $r)[0];
                $reasons[$k] = ($reasons[$k] ?? 0) + 1;
                if ($k === 'error') {
                    $errors++;
                }
            }
            foreach ($tokens as $k => $_) {
                $tokens[$k] += $item['tokens'][$k] ?? 0;
            }
            $serpCost += (float) ($item['seo']['serp_cost_usd'] ?? 0);
            if ($run) {
                $run->forceFill(['cursor' => $recipe->id]);
                if (count($items) % $batch === 0) {
                    self::checkpoint($run);
                } else {
                    $run->save();
                }
            }
            if ($progress) {
                $progress($item);
            }
            if ($sleepMs > 0) {
                usleep($sleepMs * 1000);
            }
        }

        $seconds = microtime(true) - $started;
        arsort($reasons);
        $stats = [
            'processed' => count($items),
            'counts' => $counts,
            'reasons' => $reasons,
            'tokens' => $tokens,
            'tokens_estimated' => $this->generator->name() === 'mock',
            'serp_cost_usd' => round($serpCost, 6),
            'seconds' => round($seconds, 3),
            'per_second' => $seconds > 0 ? round(count($items) / $seconds, 2) : null,
            'stage_ms' => array_map(fn ($ms) => round($ms, 1), $this->stageMs),
            'errors' => $errors,
            'stopped_by' => $stoppedBy,
            'resumed' => isset($options['resume']),
            'recovered_orphans' => $recovered,
            'demo_blocklist_available' => DemoBlocklist::isAvailable(),
            'publication_permissions_changed' => PublicationPermission::query()->count() - $permissionsBefore,
        ];
        if ($run) {
            $history = (array) ($run->stats['sessions'] ?? []);
            $history[] = ['processed' => $stats['processed'], 'seconds' => $stats['seconds'], 'per_second' => $stats['per_second'], 'stopped_by' => $stoppedBy, 'at' => now()->toIso8601String()];
            self::checkpoint($run, $stats + ['sessions' => $history]);
            $run->update(['status' => $stoppedBy ? 'paused' : 'completed', 'finished_at' => $stoppedBy ? null : now(), 'checkpoint_at' => now()]);
        }

        return ['run' => $run, 'items' => $items, 'stats' => $stats];
    }

    /**
     * Drafts made by a run whose log item is missing (a process killed
     * between the two writes before they shared a transaction): logged now
     * against the run that made them, marked as recovered. Never creates
     * an edition.
     *
     * @return int items recovered
     */
    public static function recoverOrphans(): int
    {
        $n = 0;
        $orphans = RecipeEdition::query()->where('editor_notes', self::EDITOR_NOTE)
            ->whereNotIn('id', fn ($q) => $q->select('recipe_edition_id')->from('content_pipeline_items')->whereNotNull('recipe_edition_id'))
            ->orderBy('id')->get();
        foreach ($orphans as $edition) {
            $run = ContentPipelineRun::query()->where('started_at', '<=', $edition->created_at)->latest('started_at')->first();
            if ($run === null) {
                continue;
            }
            ContentPipelineItem::query()->updateOrCreate(['run_id' => $run->id, 'archive_recipe_id' => $edition->archive_recipe_id], [
                'based_on_sha256' => $edition->based_on_sha256, 'status' => ContentPipelineItem::STATUS_DRAFTED, 'stage' => 'draft',
                'reasons' => ['recovered_after_interruption'], 'recipe_edition_id' => $edition->id,
                'page_path' => Storage::disk('local')->exists($p = "content-pipeline/run-{$run->id}/{$edition->archive_recipe_id}.html") ? $p : null,
                'input_tokens' => 0, 'output_tokens' => 0, 'cost_usd' => 0, 'duration_ms' => 0,
            ]);
            if ($run->status === 'completed') {
                self::checkpoint($run);
            }
            $n++;
        }

        return $n;
    }

    /** Totals from the stored items (exact across sessions of a resumed run). */
    private static function checkpoint(ContentPipelineRun $run, ?array $stats = null): void
    {
        $by = ContentPipelineItem::query()->where('run_id', $run->id)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $errors = ContentPipelineItem::query()->where('run_id', $run->id)->where('reasons', 'like', '%"error:%')->count();
        $run->forceFill([
            'requested' => (int) $by->sum(), 'drafted' => (int) ($by['drafted'] ?? 0), 'rejected' => (int) ($by['rejected'] ?? 0),
            'errors' => $errors, 'checkpoint_at' => now(),
        ] + ($stats !== null ? ['stats' => $stats] : []))->save();
    }

    private function one(ArchiveRecipe $recipe, ?ContentPipelineRun $run, bool $persist): array
    {
        $t0 = microtime(true);
        $out = ['archive_recipe_id' => $recipe->id, 'title' => $recipe->title, 'status' => ContentPipelineItem::STATUS_REJECTED,
            'stage' => 'source', 'reasons' => [], 'tokens' => [], 'seo' => [], 'gate' => [], 'page' => null, 'edition_id' => null];

        try {
            // 1. Source.
            $refusals = $this->time('1_source', fn () => $this->selector->refusals($recipe));
            if ($refusals !== []) {
                $out['reasons'] = $refusals;

                return $this->finish($out, $recipe, $run, $t0, null, null, null);
            }

            // 2. Brief.
            $out['stage'] = 'brief';
            $brief = $this->time('2_brief', fn () => $this->briefs->build($recipe));

            // 3. Generation (writer).
            $out['stage'] = 'generate';
            $draft = $this->time('3_generate', fn () => $this->generator->write($brief));
            $out['tokens'] += ['writer_in' => $draft->inputTokens, 'writer_out' => $draft->outputTokens];

            // 4. Facts and provenance (rules + independent reviewer).
            $out['stage'] = 'fact_check';
            $review = $this->time('4a_review', fn () => $this->generator->review($brief, $draft));
            $out['tokens'] += ['reviewer_in' => $review['input_tokens'], 'reviewer_out' => $review['output_tokens']];
            $fresh = ArchiveRecipe::query()->findOrFail($recipe->id);
            $fact = $this->time('4b_facts', fn () => $this->facts->check($brief, $draft, $fresh, $review['unsupported'], $this->cfg['source']['rights_groups']));
            $out['fact_check'] = $fact;
            if (! $fact['passed']) {
                $out['reasons'] = $fact['problems'];

                return $this->finish($out, $recipe, $run, $t0, $brief, $draft, null);
            }

            // 5. Duplicates and SEO.
            $out['stage'] = 'seo_check';
            $seo = $this->time('5_seo', fn () => $this->seo->check($brief, $draft));
            $out['seo'] = $seo;
            if (! $seo['passed']) {
                $out['reasons'] = $seo['problems'];

                return $this->finish($out, $recipe, $run, $t0, $brief, $draft, null);
            }

            // 6. Page.
            $out['stage'] = 'page';
            $page = $this->time('6_page', fn () => $this->pages->build($fresh, $draft, $persist ? $run?->id : null));
            $out['page'] = ['path' => $page['path'], 'sha256' => $page['sha256'], 'bytes' => $page['bytes']];
            // E1 integration: the page is read by the E1 audit parser, as the
            // audit reads live pages. A draft page must say noindex and carry
            // one title, one description and one H1.
            $html = HtmlPage::parse($page['html']);
            $pageProblems = array_values(array_filter([
                ! $html->parsed ? 'page_not_parsed' : null,
                $html->parsed && ! $html->isNoindex() ? 'page_not_noindex' : null,
                $html->parsed && count($html->titles) !== 1 ? 'page_title_count:'.count($html->titles) : null,
                $html->parsed && count($html->descriptions) !== 1 ? 'page_description_count:'.count($html->descriptions) : null,
                $html->parsed && count($html->h1) !== 1 ? 'page_h1_count:'.count($html->h1) : null,
            ]));
            $out['page']['e1'] = ['noindex' => $html->parsed && $html->isNoindex(), 'titles' => count($html->titles), 'descriptions' => count($html->descriptions), 'h1' => count($html->h1)];
            if ($pageProblems !== []) {
                $out['reasons'] = $pageProblems;
                if ($page['path']) {
                    Storage::disk('local')->delete($page['path']);
                }

                return $this->finish($out, $recipe, $run, $t0, $brief, $draft, null);
            }

            // 7. Hand-over to the publication gate: ask, never change. The
            // record stays invisible until an editor approves the edition and
            // a publication permission is granted by the existing commands.
            $out['stage'] = 'gate';
            $gate = $this->time('7_gate', fn () => $this->gate->evaluate($fresh, PublicationPermission::SCOPE_WEB_PAGE));
            $out['gate'] = [
                'visible_now' => $gate->allowed,
                'gate_reasons' => $gate->reasons,
                'edition_status_after_handover' => RecipeEdition::STATUS_DRAFT,
                'next_steps' => ['editor approves or rejects the draft edition (admin catalog)', 'publication decided separately by the gate commands'],
            ];

            // 8. Draft edition. The edition and its log item are written in
            // one transaction: a process killed in between leaves neither.
            $out['stage'] = 'draft';
            $out['reasons'] = array_merge($fact['warnings'], $seo['warnings']);
            if (! $persist) {
                $out['status'] = ContentPipelineItem::STATUS_DRY_RUN_OK;

                return $this->finish($out, $recipe, $run, $t0, $brief, $draft, $out['gate']);
            }

            return DB::transaction(function () use ($out, $fresh, $draft, $recipe, $run, $t0, $brief) {
                $edition = $this->time('8_draft', fn () => RecipeEdition::createFor($fresh, [
                    'title' => $draft->title,
                    'ingredients' => $draft->ingredients,
                    'directions' => $draft->steps,
                    'editor_notes' => self::EDITOR_NOTE,
                ]));
                $out['edition_id'] = $edition->id;
                $out['status'] = ContentPipelineItem::STATUS_DRAFTED;

                return $this->finish($out, $recipe, $run, $t0, $brief, $draft, $out['gate']);
            });
        } catch (Throwable $e) {
            $out['reasons'] = ['error:'.class_basename($e).':'.mb_substr($e->getMessage(), 0, 200)];

            return $this->finish($out, $recipe, $run, $t0, $brief ?? null, $draft ?? null, null);
        }
    }

    private function finish(array $out, ArchiveRecipe $recipe, ?ContentPipelineRun $run, float $t0, ?ContentBrief $brief, $draft, ?array $gate): array
    {
        $out['duration_ms'] = (int) round((microtime(true) - $t0) * 1000);
        $in = ($out['tokens']['writer_in'] ?? 0) + ($out['tokens']['reviewer_in'] ?? 0);
        $outTok = ($out['tokens']['writer_out'] ?? 0) + ($out['tokens']['reviewer_out'] ?? 0);
        if ($run) {
            // Processed again (retry or resume): update the item, never add a second one.
            ContentPipelineItem::query()->updateOrCreate(['run_id' => $run->id, 'archive_recipe_id' => $recipe->id], [
                'based_on_sha256' => $recipe->record_sha256,
                'status' => $out['status'],
                'stage' => $out['stage'],
                'reasons' => $out['reasons'],
                'brief' => $brief?->toArray(),
                'generated' => $draft?->toArray(),
                'fact_check' => $out['fact_check'] ?? null,
                'seo_check' => $out['seo'] ?: null,
                'gate' => $gate,
                'page_path' => $out['page']['path'] ?? null,
                'page_sha256' => $out['page']['sha256'] ?? null,
                'recipe_edition_id' => $out['edition_id'],
                'input_tokens' => $in,
                'output_tokens' => $outTok,
                'cost_usd' => CostEstimator::item($this->generator->name(), $this->cfg, $out['tokens']) + (float) ($out['seo']['serp_cost_usd'] ?? 0),
                'duration_ms' => $out['duration_ms'],
            ]);
        }

        return $out;
    }

    private function time(string $stage, callable $fn): mixed
    {
        $t = hrtime(true);
        try {
            return $fn();
        } finally {
            $this->stageMs[$stage] = ($this->stageMs[$stage] ?? 0) + (hrtime(true) - $t) / 1e6;
        }
    }
}
