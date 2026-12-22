<?php

namespace App\Console\Commands;

use App\Content\Cycle\CycleProcessor;
use App\Jobs\ContentCycleBatch;
use App\Models\ContentRegistryEntry as E;
use App\Support\Publication\PublicationGate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The full cycle of every registry material (E8.3), in batches.
 *
 *   content:cycle --status                show progress, open batches, errors
 *   content:cycle --dispatch              queue a batch job for every open material
 *   php artisan queue:work --queue=content-cycle --stop-when-empty   (workers)
 *   content:cycle --sync [--limit=N]      run in this process (test batches)
 *   content:cycle --retry-errors          open again the materials that failed
 *
 * Progress lives in content_registry (cycle_complete, cycle_version): a
 * killed worker or a repeated dispatch never redoes a complete material.
 * Nothing is published; nothing in a source record is changed.
 */
class ContentCycleCommand extends Command
{
    protected $signature = 'content:cycle
        {--status : Show the state of the cycle and of the queue}
        {--dispatch : Queue one job per batch of open materials}
        {--sync : Process open materials in this process}
        {--limit=0 : At most this many materials (0: all)}
        {--batch=500 : Materials per job}
        {--source= : Only this source type (archive_recipe, gutenberg_candidate, legacy_recipe)}
        {--retry-errors : Open again the materials whose last cycle failed}
        {--force : Dispatch even when jobs of this queue are still waiting}
        {--json= : Write the status as JSON to this path}';

    protected $description = 'Run the full processing cycle for every registry material (queue, resumable, idempotent)';

    public function handle(): int
    {
        $cfg = config('content_pipeline');
        $database = (string) config('database.connections.'.config('database.default').'.database');
        if (in_array(basename($database), $cfg['forbidden_databases'], true)) {
            $this->error("Refused: database \"{$database}\" is on the forbidden list.");

            return self::FAILURE;
        }

        if ($this->option('retry-errors')) {
            $n = E::query()->whereNotNull('cycle_error')->update(['cycle_complete' => false]);
            $this->info("Opened again: {$n} materials with a cycle error.");
        }

        $limit = (int) $this->option('limit');
        $batch = max(1, (int) $this->option('batch'));

        if ($this->option('dispatch')) {
            $waiting = DB::table('jobs')->where('queue', 'content-cycle')->count();
            if ($waiting > 0 && ! $this->option('force')) {
                $this->error("Refused: {$waiting} jobs of queue content-cycle are still waiting (use --force, or let the workers finish).");

                return self::FAILURE;
            }
            $jobs = 0;
            $ids = [];
            foreach ($this->open()->pluck('id') as $id) {
                $ids[] = (int) $id;
                if (count($ids) === $batch) {
                    ContentCycleBatch::dispatch($ids);
                    $jobs++;
                    $ids = [];
                }
                if ($limit > 0 && $jobs * $batch + count($ids) >= $limit) {
                    break;
                }
            }
            if ($ids !== []) {
                ContentCycleBatch::dispatch($ids);
                $jobs++;
            }
            $this->info("Queued {$jobs} batch jobs on queue content-cycle. Start workers: php artisan queue:work --queue=content-cycle --stop-when-empty --tries=3");
        }

        if ($this->option('sync')) {
            $t0 = microtime(true);
            $q = $this->open();
            if ($limit > 0) {
                $q->limit($limit);
            }
            $processor = new CycleProcessor(ContentCycleBatch::sources(), app(PublicationGate::class));
            $total = ['done' => 0, 'skipped' => 0, 'errors' => 0, 'by_result' => []];
            foreach ($q->pluck('id')->chunk($batch) as $chunk) {
                $r = $processor->process(E::query()->whereIn('id', $chunk->all())->orderBy('id')->cursor());
                foreach (['done', 'skipped', 'errors'] as $k) {
                    $total[$k] += $r[$k];
                }
                foreach ($r['by_result'] as $k => $v) {
                    $total['by_result'][$k] = ($total['by_result'][$k] ?? 0) + $v;
                }
                $this->line(sprintf('  batch: done %d, errors %d (%.1f s)', $r['done'], $r['errors'], microtime(true) - $t0));
            }
            $this->info(sprintf('Sync: done %d, skipped %d, errors %d, %.1f s', $total['done'], $total['skipped'], $total['errors'], microtime(true) - $t0));
        }

        $status = self::status();
        $this->table(['source', 'materials', 'complete', 'open', 'errors', 'edition_drafted', 'page_prepared', 'stopped'], array_map(fn ($s, $r) => [
            $s, $r['total'], $r['complete'], $r['open'], $r['errors'], $r['edition_drafted'], $r['page_prepared'], $r['stopped'],
        ], array_keys($status['by_source']), $status['by_source']));
        $this->line("queue content-cycle: waiting {$status['queue']['waiting']}, failed jobs {$status['queue']['failed']}");
        if ($path = $this->option('json')) {
            file_put_contents($path, json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        }

        return self::SUCCESS;
    }

    private function open()
    {
        $q = E::query()->where(fn ($w) => $w->where('cycle_complete', false)->orWhereNull('cycle_version')->orWhere('cycle_version', '<>', CycleProcessor::VERSION))
            ->where('cycle_attempts', '<', 3)->orderBy('id');
        if ($s = $this->option('source')) {
            $q->where('source_type', $s);
        }

        return $q;
    }

    /** @return array{by_source: array, stopped_by: array, queue: array} */
    public static function status(): array
    {
        $by = [];
        $rows = E::query()->toBase()->selectRaw('source_type, cycle_complete, cycle_result, (cycle_error is not null) as err, count(*) as n')
            ->groupBy('source_type', 'cycle_complete', 'cycle_result', 'err')->get();
        foreach ($rows as $r) {
            $s = $by[$r->source_type] ??= ['total' => 0, 'complete' => 0, 'open' => 0, 'errors' => 0, 'edition_drafted' => 0, 'page_prepared' => 0, 'stopped' => 0];
            $s['total'] += $r->n;
            $r->cycle_complete ? $s['complete'] += $r->n : $s['open'] += $r->n;
            if ($r->err) {
                $s['errors'] += $r->n;
            }
            if ($r->cycle_complete && $r->cycle_result) {
                $s[$r->cycle_result] += $r->n;
            }
            $by[$r->source_type] = $s;
        }
        $stopped = E::query()->toBase()->where('cycle_result', 'stopped')->selectRaw('source_type, cycle_stage, cycle_stop_reason, count(*) as n')
            ->groupBy('source_type', 'cycle_stage', 'cycle_stop_reason')->orderByDesc('n')->limit(60)->get()->map(fn ($r) => (array) $r)->all();

        return ['by_source' => $by, 'stopped_by' => $stopped, 'queue' => [
            'waiting' => DB::table('jobs')->where('queue', 'content-cycle')->count(),
            'failed' => DB::table('failed_jobs')->where('queue', 'content-cycle')->count(),
        ]];
    }
}
