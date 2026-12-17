<?php

namespace App\Console\Commands\Concerns;

use App\Models\BibliographicSource;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Shared behaviour of the decision commands: an identified person, an
 * explicit confirmation (or --yes) and a --dry-run that runs the decision in
 * a transaction which is always rolled back.
 */
trait DecisionCommand
{
    protected function requirePerson(string $option): ?string
    {
        $person = trim((string) $this->option($option));
        if ($person === '') {
            $this->error("--{$option} is required: decisions are recorded with the name of the person who makes them.");

            return null;
        }

        return $person;
    }

    protected function findSource(string $key): ?BibliographicSource
    {
        $source = ctype_digit($key)
            ? BibliographicSource::query()->find((int) $key)
            : BibliographicSource::query()->where('slug', $key)->first();
        if ($source === null) {
            $this->error("No bibliographic source \"{$key}\".");
        }

        return $source;
    }

    /**
     * @param  Closure(): string  $decision  performs the decision and returns a one-line summary
     */
    protected function runDecision(string $summary, Closure $decision): int
    {
        $this->line($summary);
        $dry = (bool) $this->option('dry-run');

        if (! $dry && ! $this->option('yes') && ! $this->confirm('Record this decision?', false)) {
            $this->warn('Nothing recorded.');

            return self::FAILURE;
        }

        DB::beginTransaction();
        try {
            $result = $decision();
            if ($dry) {
                DB::rollBack();
                $this->info('Dry run (rolled back): '.$result);
            } else {
                DB::commit();
                $this->info('Recorded: '.$result);
            }
        } catch (Throwable $e) {
            DB::rollBack();
            $this->error('Refused: '.$e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
