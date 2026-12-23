<?php

namespace App\Console\Commands;

use App\Support\Owner\DecisionFiles;
use Illuminate\Console\Command;

/**
 * Writes the owner's decision files with every decision field EMPTY:
 *  - books.csv: one row per book of rights groups 1 and 4 (facts, proposed
 *    US/EU basis, open questions; DECISION / DECIDED_BY / DECIDED_AT empty);
 *  - demo_blocklist.json: the 196 demonstration records (DEC-02) with
 *    approved_by / approved_at empty.
 * Decides nothing and writes nothing to the database.
 */
class OwnerDecisionFilesCommand extends Command
{
    protected $signature = 'owner:decision-files
        {--out= : Directory to write the files to}
        {--demo-proposal= : The demo list proposal (format macfood-publication-blocklist/v1)}
        {--second-queue= : Instead: books of rights group 2 of these audit categories (e.g. B), to books_queue2.csv}
        {--basis-note= : With --second-queue: the basis the owner named, shown as an open question to confirm}';

    protected $description = 'Write the owner decision files (books and demo list) with empty decision fields';

    public function handle(): int
    {
        $out = rtrim((string) $this->option('out'), '/');
        if ($out === '' || (! is_dir($out) && ! mkdir($out, 0775, true))) {
            $this->error('--out must be a writable directory.');

            return self::FAILURE;
        }
        if ($cats = $this->option('second-queue')) {
            $rows = DecisionFiles::secondQueueRows(array_map('trim', explode(',', (string) $cats)), (string) $this->option('basis-note'));
            DecisionFiles::writeCsv($out.'/books_queue2.csv', $rows);
            $this->info(count($rows).' books ('.array_sum(array_column($rows, 'records_full_text')).' full-text records) written to '.$out.'/books_queue2.csv ('.hash_file('sha256', $out.'/books_queue2.csv').')');
            $this->line('Nothing is decided: DECISION, DECIDED_BY and DECIDED_AT are empty.');

            return self::SUCCESS;
        }
        $rows = DecisionFiles::bookRows();
        DecisionFiles::writeCsv($out.'/books.csv', $rows);
        $this->info(count($rows).' books written to '.$out.'/books.csv ('.hash_file('sha256', $out.'/books.csv').')');

        if ($p = $this->option('demo-proposal')) {
            $proposal = json_decode((string) @file_get_contents($p), true);
            if (! is_array($proposal) || count((array) ($proposal['entries'] ?? [])) === 0) {
                $this->error('The demo proposal cannot be read.');

                return self::FAILURE;
            }
            $json = json_encode(DecisionFiles::demoTemplate($proposal), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
            file_put_contents($out.'/demo_blocklist.json', $json);
            $this->info(count($proposal['entries']).' demo entries written to '.$out.'/demo_blocklist.json');
        }
        $this->line('Nothing is decided: DECISION, DECIDED_BY, DECIDED_AT and approved_by / approved_at are empty.');

        return self::SUCCESS;
    }
}
