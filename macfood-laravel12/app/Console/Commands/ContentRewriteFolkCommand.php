<?php

namespace App\Console\Commands;

use Anthropic\Client;
use App\Content\Folk\AnthropicFolkRewriter;
use App\Content\Folk\FolkRewriter;
use App\Content\Folk\MockFolkRewriter;
use App\Content\Folk\TextSimilarity;
use App\Models\ArchiveRecipe;
use App\Support\Archive\CatalogRecord;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Editorial re-telling of folk recipes and translations of unknown origin
 * (second queue, rights group 2, audit categories C, D, E). For each record
 * only free facts are taken (the dish name and the ingredient list); a new
 * neutral method is written from them by the rewriter, which never sees the
 * source or translation text. The new method is then compared with that text
 * (TextSimilarity); one above the limits is refused.
 *
 * Writes a JSONL report only: nothing goes to the database, nothing is
 * published. The mock rewriter (default) proves the pipeline; its steps are
 * placeholders and never publishable. --provider=anthropic needs --allow-paid.
 */
class ContentRewriteFolkCommand extends Command
{
    protected $signature = 'content:rewrite-folk
        {--categories=C,D,E : Audit categories of config/second_queue.php}
        {--sample=100 : How many records (spread over the books)}
        {--seed=20261223 : Sample seed}
        {--provider=mock : mock (offline) or anthropic (paid)}
        {--allow-paid : Allow calls that cost money}
        {--out= : JSONL report path (required)}';

    protected $description = 'Re-tell folk recipes from free facts only (dish + ingredients), with a similarity check (report only; no database writes)';

    public function handle(): int
    {
        $out = (string) $this->option('out');
        if ($out === '') {
            $this->error('--out is required.');

            return self::FAILURE;
        }
        $provider = (string) $this->option('provider');
        if ($provider === 'anthropic' && ! $this->option('allow-paid')) {
            $this->error('Refused: this provider costs money. Add --allow-paid to confirm.');

            return self::FAILURE;
        }
        $cfg = (array) config('content_pipeline.folk_rewrite');
        $rewriter = match ($provider) {
            'mock' => new MockFolkRewriter,
            'anthropic' => new AnthropicFolkRewriter(app()->bound(Client::class) ? app(Client::class) : new Client, (array) $cfg['model']),
            default => null,
        };
        if (! $rewriter instanceof FolkRewriter) {
            $this->error("Unknown provider \"{$provider}\".");

            return self::FAILURE;
        }

        $cats = array_map('trim', explode(',', (string) $this->option('categories')));
        $books = array_keys(array_filter((array) config('second_queue'), fn ($b) => in_array($b['category'], $cats, true)));
        $sample = max(1, (int) $this->option('sample'));
        $seed = (string) $this->option('seed');

        // Deterministic sample spread over the books: order by a seeded hash.
        $base = fn () => ArchiveRecipe::query()->where('rights_group', 2)->whereIn('source_title', $books)
            ->where('content_policy', CatalogRecord::FULL_TEXT)->whereNull('exclusion_reason')->whereNull('duplicate_of_id');
        $ids = DB::connection()->getDriverName() === 'sqlite'
            ? $base()->pluck('record_sha256', 'id')->sortBy(fn ($sha) => hash('sha256', $seed.$sha))->keys()->take($sample * 3)
            : $base()->orderByRaw('sha2(concat(?, record_sha256), 256)', [$seed])->limit($sample * 3)->pluck('id');

        $fh = fopen($out, 'wb');
        $sum = ['records' => 0, 'rewritten' => 0, 'insufficient_facts' => 0, 'too_few_ingredients' => 0, 'refused_similarity' => 0, 'errors' => 0];
        $maxContain = (float) $cfg['max_containment'];
        $maxRun = (int) $cfg['max_common_run'];
        foreach ($ids as $id) {
            if ($sum['records'] >= $sample) {
                break;
            }
            $r = ArchiveRecipe::query()->find($id);
            $ingredients = array_values(array_filter(array_map('trim', $r->ingredientLines())));
            if (count($ingredients) < 2) {
                $sum['too_few_ingredients']++;

                continue;
            }
            $sum['records']++;
            $row = ['archive_recipe_id' => $r->id, 'record_sha256' => $r->record_sha256, 'book' => $r->source_title,
                'category' => config('second_queue')[$r->source_title]['category'] ?? null, 'dish' => $r->displayTitle(), 'ingredients' => $ingredients];
            try {
                $res = $rewriter->rewrite($r->displayTitle(), $ingredients);
            } catch (Throwable $e) {
                $sum['errors']++;
                fwrite($fh, json_encode($row + ['result' => 'error', 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE)."\n");

                continue;
            }
            if ($res['insufficient'] || $res['steps'] === []) {
                $sum['insufficient_facts']++;
                fwrite($fh, json_encode($row + ['result' => 'insufficient_facts', 'provider' => $rewriter->name()], JSON_UNESCAPED_UNICODE)."\n");

                continue;
            }
            $sourceText = implode(' ', $r->directionSteps()).' '.(string) $r->body_markdown;
            $sim = TextSimilarity::compare(implode(' ', $res['steps']), $sourceText, $ingredients);
            $ok = $sim['containment'] <= $maxContain && $sim['longest_common_run'] <= $maxRun;
            $sum[$ok ? 'rewritten' : 'refused_similarity']++;
            fwrite($fh, json_encode($row + [
                'result' => $ok ? 'rewritten' : 'refused_similarity', 'provider' => $rewriter->name(), 'model' => $res['model'],
                'publishable' => $ok && $res['publishable'], 'steps' => $res['steps'], 'similarity' => $sim,
                'limits' => ['max_containment' => $maxContain, 'max_common_run' => $maxRun],
                'tokens' => ['in' => $res['input_tokens'], 'out' => $res['output_tokens']],
            ], JSON_UNESCAPED_UNICODE)."\n");
        }
        fclose($fh);

        $this->table(array_keys($sum), [array_values($sum)]);
        $this->info("Report: {$out} (".hash_file('sha256', $out).'). Nothing written to the database; nothing published.');
        if ($rewriter->name() === 'mock') {
            $this->warn('Mock rewriter: the steps are placeholders that prove the pipeline; they are never publishable.');
        }

        return self::SUCCESS;
    }
}
