<?php

namespace App\Console\Commands;

use App\Seo\Search\SearchExportImporter;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use InvalidArgumentException;

class SeoSearchImport extends Command
{
    protected $signature = 'seo:search:import
        {file : Search Console export (.zip with Queries.csv/Pages.csv, or one CSV), or a Bing Webmaster CSV}
        {--from= : First day of the period the export covers (YYYY-MM-DD)}
        {--to= : Last day of the period (YYYY-MM-DD)}
        {--source=gsc : gsc or bing}';

    protected $description = 'Import search performance (queries and pages: clicks, impressions, CTR, position) from a Search Console or Bing export';

    public function handle(SearchExportImporter $importer): int
    {
        try {
            $from = CarbonImmutable::createFromFormat('!Y-m-d', (string) $this->option('from'));
            $to = CarbonImmutable::createFromFormat('!Y-m-d', (string) $this->option('to'));
            if (! $from || ! $to) {
                throw new InvalidArgumentException('Give the period: --from=YYYY-MM-DD --to=YYYY-MM-DD (as chosen in the export).');
            }
            $stats = $importer->import((string) $this->argument('file'), (string) $this->option('source'), $from, $to);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info(sprintf('Imported %d rows (%s) for %s – %s from %s; %d empty rows skipped.',
            $stats['rows'], json_encode($stats['by_dimension']), $from->toDateString(), $to->toDateString(), implode(', ', $stats['files']), $stats['skipped']));
        $this->line('Next: php artisan seo:opportunities');

        return self::SUCCESS;
    }
}
