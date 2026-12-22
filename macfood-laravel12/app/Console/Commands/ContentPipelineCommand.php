<?php

namespace App\Console\Commands;

use Anthropic\Client;
use App\Content\Pipeline\BriefBuilder;
use App\Content\Pipeline\Checks\FactCheck;
use App\Content\Pipeline\Checks\SeoCheck;
use App\Content\Pipeline\ContentPipeline;
use App\Content\Pipeline\Generation\AnthropicTextGenerator;
use App\Content\Pipeline\Generation\MockTextGenerator;
use App\Content\Pipeline\PageBuilder;
use App\Content\Pipeline\Serp\DataForSeoSerpProvider;
use App\Content\Pipeline\Serp\MockSerpProvider;
use App\Content\Pipeline\Serp\NullSerpProvider;
use App\Content\Pipeline\SourceSelector;
use App\Models\ContentPipelineRun;
use App\Support\Publication\PublicationGate;
use Illuminate\Console\Command;

/**
 * E8 content pipeline. Drafts only; see config/content_pipeline.php.
 *
 *   php artisan content:pipeline --dry-run --limit=20      (writes nothing)
 *   php artisan content:pipeline --limit=20                 (mock; drafts + log)
 *   php artisan content:pipeline --provider=anthropic --allow-paid --limit=5
 */
class ContentPipelineCommand extends Command
{
    protected $signature = 'content:pipeline
        {--limit=10 : Most records to process}
        {--dry-run : Run every stage but write nothing}
        {--ids= : Comma-separated archive record ids}
        {--collection= : Only this collection}
        {--provider= : mock or anthropic (default from config)}
        {--serp= : none, mock or dataforseo (default from config)}
        {--allow-paid : Allow calls that cost money (Claude API, DataForSEO)}
        {--json= : Also write the full result as JSON to this path}
        {--resume= : Continue a cut-off run: its id, or "last"}
        {--retry= : Process again records refused before: "errors" or "rejected"}
        {--batch=100 : Save a checkpoint every N records}
        {--max-seconds= : Stop cleanly after this many seconds (resume later)}
        {--sleep-ms=0 : Pause between records (load control)}
        {--recover-only : Only log drafts whose log item was lost in an interruption}';

    protected $description = 'Turn rights-cleared archive records into draft editions (never publishes)';

    public function handle(): int
    {
        $cfg = config('content_pipeline');
        $dry = (bool) $this->option('dry-run');
        $connection = config('database.default');
        $database = (string) config("database.connections.{$connection}.database");
        if (in_array(basename($database), $cfg['forbidden_databases'], true)) {
            $this->error("Refused: database \"{$database}\" is on the forbidden list.");

            return self::FAILURE;
        }
        if (! $dry && ! $cfg['enabled']) {
            $this->error('Refused: CONTENT_PIPELINE_ENABLED is off. Use --dry-run, or enable it for this environment.');

            return self::FAILURE;
        }
        $limit = max(1, min((int) $this->option('limit'), (int) $cfg['max_items']));
        if ($this->option('recover-only')) {
            $this->line('Recovered log items: '.ContentPipeline::recoverOrphans());

            return self::SUCCESS;
        }

        $provider = $this->option('provider') ?: $cfg['provider'];
        $serpName = $this->option('serp') ?: $cfg['serp']['provider'];
        $paid = (bool) $this->option('allow-paid');
        if (($provider === 'anthropic' || $serpName === 'dataforseo') && ! $paid) {
            $this->error('Refused: this provider costs money. Add --allow-paid to confirm.');

            return self::FAILURE;
        }

        $generator = match ($provider) {
            'mock' => new MockTextGenerator,
            'anthropic' => new AnthropicTextGenerator(app()->bound(Client::class) ? app(Client::class) : new Client, $cfg['roles']),
            default => null,
        };
        $serp = match ($serpName) {
            'none' => new NullSerpProvider,
            'mock' => new MockSerpProvider,
            'dataforseo' => (! empty($cfg['serp']['dataforseo']['login']) && ! empty($cfg['serp']['dataforseo']['password']))
                ? new DataForSeoSerpProvider($cfg['serp']['dataforseo']) : null,
            default => null,
        };
        if ($generator === null || $serp === null) {
            $this->error("Refused: provider \"{$provider}\" or SERP \"{$serpName}\" is unknown or has no credentials.");

            return self::FAILURE;
        }

        $pipeline = new ContentPipeline(
            $cfg, new SourceSelector($cfg), new BriefBuilder, $generator, new FactCheck,
            new SeoCheck($serp, $cfg), new PageBuilder, app(PublicationGate::class),
        );
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) $this->option('ids')))));
        $mode = $dry ? 'dry_run' : ($provider === 'mock' ? 'mock' : 'live');

        $retry = $this->option('retry') ?: null;
        if ($retry !== null && ! in_array($retry, ['errors', 'rejected'], true)) {
            $this->error('Refused: --retry must be "errors" or "rejected".');

            return self::FAILURE;
        }
        $resume = null;
        if ($want = $this->option('resume')) {
            if ($dry) {
                $this->error('Refused: a dry run writes nothing, so there is nothing to resume.');

                return self::FAILURE;
            }
            $resume = $want === 'last'
                ? ContentPipelineRun::query()->whereIn('status', ['running', 'paused'])->latest('id')->first()
                : ContentPipelineRun::query()->find((int) $want);
            if ($resume === null || $resume->status === 'completed') {
                $this->error('Refused: no unfinished run to resume.');

                return self::FAILURE;
            }
            if ($resume->mode !== $mode) {
                $this->error("Refused: run {$resume->id} was a {$resume->mode} run; resume it with the same provider.");

                return self::FAILURE;
            }
            $o = (array) $resume->options;
            $ids = $ids ?: (array) ($o['ids'] ?? []);
            if (! $this->input->hasParameterOption('--limit') && isset($o['limit'])) {
                $limit = max(1, (int) $o['limit'] - (int) $resume->requested); // what the run still had to do
            }
        }
        $options = [
            'resume' => $resume, 'retry' => $retry, 'batch' => (int) $this->option('batch'),
            'max_seconds' => $this->option('max-seconds') !== null ? (float) $this->option('max-seconds') : null,
            'sleep_ms' => (int) $this->option('sleep-ms'),
        ];

        $this->line("content:pipeline mode={$mode} provider={$provider} serp={$serpName} limit={$limit} db=".basename($database));
        $bar = $this->output->createProgressBar($limit);
        $result = $pipeline->run($limit, ! $dry, $mode, $ids, $this->option('collection') ?: ($resume?->options['collection'] ?? null), fn () => $bar->advance(), $options);
        $bar->finish();
        $this->newLine();

        $s = $result['stats'];
        $this->table(['metric', 'value'], [
            ['run id', $result['run']?->id ?? '— (dry run, nothing written)'],
            ['run status', $result['run']?->status ?? '—'],
            ['stopped by', $s['stopped_by'] ?? '—'],
            ['errors', $s['errors']],
            ['processed', $s['processed']],
            ['drafted', $s['counts']['drafted']],
            ['passed (dry run)', $s['counts']['dry_run_ok']],
            ['rejected', $s['counts']['rejected']],
            ['seconds', $s['seconds']],
            ['records per second', $s['per_second']],
            ['tokens in/out'.($s['tokens_estimated'] ? ' (estimated)' : ''), ($s['tokens']['writer_in'] + $s['tokens']['reviewer_in']).' / '.($s['tokens']['writer_out'] + $s['tokens']['reviewer_out'])],
            ['publication permissions changed', $s['publication_permissions_changed']],
        ]);
        foreach (array_slice($s['reasons'], 0, 10, true) as $reason => $n) {
            $this->line("  {$reason}: {$n}");
        }
        if ($path = $this->option('json')) {
            file_put_contents($path, json_encode($result['stats'] + ['items' => $result['items'], 'run_id' => $result['run']?->id], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->line("JSON: {$path}");
        }

        return self::SUCCESS;
    }
}
