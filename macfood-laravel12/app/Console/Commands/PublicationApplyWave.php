<?php

namespace App\Console\Commands;

use App\Support\Publication\WaveApplier;
use Illuminate\Console\Command;

/**
 * A person publishes a reviewed wave: permission granted and editorial
 * publication for every record of the manifest, through the gate-checked
 * services. Refused per record unless rights were cleared by a person.
 */
class PublicationApplyWave extends Command
{
    protected $signature = 'publication:apply-wave
        {manifest : Path of the wave manifest written by content:wave}
        {--sha256= : SHA-256 of the manifest, quoted by the person approving it (required)}
        {--by= : Name of the person deciding (required)}
        {--reason= : Why (required)}
        {--dry-run : Check every record in a transaction that is rolled back}
        {--yes : Do not ask for confirmation}';

    protected $description = 'Publish a reviewed wave (by a person; each record gate-checked; dry run available)';

    public function handle(WaveApplier $applier): int
    {
        $path = (string) $this->argument('manifest');
        if (! is_readable($path)) {
            $this->error('Manifest not readable.');

            return self::FAILURE;
        }
        foreach (['sha256', 'by', 'reason'] as $o) {
            if (trim((string) $this->option($o)) === '') {
                $this->error("--{$o} is required.");

                return self::FAILURE;
            }
        }
        $dry = (bool) $this->option('dry-run');
        if (! $dry && ! $this->option('yes') && ! $this->confirm('Publish every record of this manifest as '.$this->option('by').'?')) {
            return self::FAILURE;
        }
        try {
            $r = $applier->apply((string) file_get_contents($path), (string) $this->option('sha256'), (string) $this->option('by'), (string) $this->option('reason'), $dry);
        } catch (\Throwable $e) {
            $this->error('Refused, nothing applied: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->info(sprintf('%s: %d published, %d already published, %d refused.', $dry ? 'Dry run (rolled back)' : 'Applied', count($r['published']), count($r['already']), count($r['refused'])));
        $reasons = [];
        foreach ($r['refused'] as $why) {
            $reasons[$why] = ($reasons[$why] ?? 0) + 1;
        }
        arsort($reasons);
        $this->table(['refused because', 'records'], array_map(fn ($k, $v) => [mb_substr($k, 0, 120), $v], array_keys(array_slice($reasons, 0, 15, true)), array_slice($reasons, 0, 15, true)));

        return $r['refused'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
