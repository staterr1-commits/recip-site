<?php

namespace App\Console\Commands;

use App\Content\Wave\RightsDossier;
use Illuminate\Console\Command;

class RightsDossierCommand extends Command
{
    protected $signature = 'rights:dossier
        {--wave= : A wave manifest, to count its records per book}
        {--json= : Write the dossier as JSON to this path}';

    protected $description = 'Rights dossier of the rights-group-1 books: audit statements, evidence, decisions a person must take (reads only)';

    public function handle(): int
    {
        $wave = [];
        if ($m = $this->option('wave')) {
            foreach ((array) (json_decode((string) file_get_contents($m), true)['items'] ?? []) as $i) {
                $wave[(int) $i['archive_recipe_id']] = true;
            }
        }
        $d = (new RightsDossier)->build($wave);
        if ($path = $this->option('json')) {
            file_put_contents($path, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        }
        $this->table(['book (archive claim)', 'collection', 'records', 'in wave', 'integrity ok', 'source', 'decisions needed'], array_map(fn ($b) => [
            mb_substr((string) $b['book'], 0, 50), $b['collection'], $b['records'], $b['wave_records'], $b['integrity_ok'],
            $b['bibliographic_source']['slug'] ?? '—', count($b['decisions_needed']),
        ], $d['books']));
        $this->line($d['note']);

        return self::SUCCESS;
    }
}
