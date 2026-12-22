<?php

namespace App\Console\Commands;

use App\Content\Wave\WaveSelector;
use App\Support\Publication\PublicationGate;
use Illuminate\Console\Command;

/**
 * Selects the first public wave and writes its manifest. Reads only:
 * nothing is approved, granted or published here.
 */
class ContentWaveCommand extends Command
{
    protected $signature = 'content:wave
        {--size=2500 : Most records in the wave}
        {--per-cluster=0 : Most records per topic cluster (0: no limit)}
        {--manifest= : Write the manifest (JSON) to this path}';

    protected $description = 'Select the best fully processed records for the first public wave (manifest only; decides nothing)';

    public function handle(): int
    {
        $cfg = config('content_pipeline');
        $database = (string) config('database.connections.'.config('database.default').'.database');
        if (in_array(basename($database), $cfg['forbidden_databases'], true)) {
            $this->error("Refused: database \"{$database}\" is on the forbidden list.");

            return self::FAILURE;
        }
        $t0 = microtime(true);
        $sel = (new WaveSelector(app(PublicationGate::class)))->select(max(1, (int) $this->option('size')), (int) $this->option('per-cluster'));
        $m = WaveSelector::manifest($sel, ['created_at' => now()->toIso8601String(), 'database' => basename($database),
            'criteria' => 'registry PROCESSED; cycle edition_drafted with checked page; rights group 1; full text; review closed; integrity ok; not demo; quality A; fact check passed; SEO lengths ok; no duplicate or shared title; only human decisions left',
            'considered' => $sel['considered'], 'eligible' => $sel['eligible'], 'refused' => $sel['refused']]);
        if ($path = $this->option('manifest')) {
            file_put_contents($path, $m['json']);
        }
        $this->info(sprintf('Considered %d, eligible %d, in wave %d (%.1f s).', $sel['considered'], $sel['eligible'], count($sel['items']), microtime(true) - $t0));
        arsort($sel['refused']);
        $this->table(['not eligible because', 'records'], array_map(fn ($k, $v) => [$k, $v], array_keys($sel['refused']), $sel['refused']));
        $this->line('Manifest SHA-256: '.$m['sha256']);
        $this->line('Nothing was approved or published. To publish, a person reviews the manifest and runs publication:apply-wave with this SHA-256.');

        return self::SUCCESS;
    }
}
