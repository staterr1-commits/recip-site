<?php

namespace App\Console\Commands;

use App\Content\Titles\TitleSuffixer;
use Illuminate\Console\Command;

class ContentTitleSuffixesCommand extends Command
{
    protected $signature = 'content:title-suffixes
        {--dry-run : Compute and show, write nothing}
        {--json= : Write the result as JSON to this path}';

    protected $description = 'Add book and year to the public title of records whose title another record shares (editorial; source titles unchanged)';

    public function handle(TitleSuffixer $suffixer): int
    {
        $database = (string) config('database.connections.'.config('database.default').'.database');
        if (in_array(basename($database), (array) config('content_pipeline.forbidden_databases'), true)) {
            $this->error("Refused: database \"{$database}\" is on the forbidden list.");

            return self::FAILURE;
        }
        $r = $suffixer->run(! $this->option('dry-run'));
        $this->table(['In scope', 'Shared titles (suffix)', 'Numbered in one book', 'Set', 'Cleared', 'Unchanged'],
            [[$r['scope'], $r['shared'], $r['numbered'], $r['set'], $r['cleared'], $r['unchanged']]]);
        foreach (array_slice($r['changes'], 0, 10) as $c) {
            $this->line("  #{$c['id']} {$c['title']} → ".($c['suffix'] ?? '(no suffix)'));
        }
        if ($path = $this->option('json')) {
            file_put_contents($path, json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n");
        }
        $this->info($this->option('dry-run') ? 'Dry run: nothing written.' : 'Written: archive_recipes.title_suffix only.');

        return self::SUCCESS;
    }
}
