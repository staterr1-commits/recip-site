<?php

namespace App\Console\Commands;

use App\Content\Wave\WaveSelector;
use App\Models\ArchiveRecipe;
use App\Support\Archive\CatalogRecord;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * The editor's review of records that wait for it (needs_review = true) in
 * the books of the wave (rights groups 1 and 4).
 *
 *  --export=<csv>: one row per record with its flags, the text to check and
 *    an empty VERDICT / REVIEWED_BY / REVIEWED_AT;
 *  --apply=<csv>: applies the rows the editor filled in: "approve" closes the
 *    review (needs_review = false), "reject" excludes the record
 *    (exclusion_reason = editor_rejected). A row whose record changed since
 *    the export (record_sha256) refuses the whole run;
 *  --triage=<csv> --out=<csv> --by= --date=: fills VERDICT "approve" only in
 *    rows whose every flag is a minor one (content_pipeline.review.minor_flags:
 *    a format or metadata nuance, not a defect of the text); every other row
 *    stays empty for a person, with its critical flags named in NOTE. Writes
 *    nothing to the database: the filled sheet is applied with --apply.
 */
class ContentReviewSheetCommand extends Command
{
    public const COLUMNS = ['id', 'record_sha256', 'book', 'year', 'title', 'flags', 'ingredients', 'steps', 'text_start', 'admin_url',
        'VERDICT', 'REVIEWED_BY', 'REVIEWED_AT', 'NOTE'];

    protected $signature = 'content:review-sheet
        {--export= : Write the review sheet (CSV) to this path}
        {--apply= : Apply a filled-in review sheet}
        {--dry-run : With --apply: check and roll back}
        {--triage= : Fill an exported sheet by the minor-flag rule (writes --out, not the database)}
        {--out= : With --triage: where to write the filled sheet}
        {--by= : With --triage: who made the rule (written to REVIEWED_BY)}
        {--date= : With --triage: date of the rule (YYYY-MM-DD)}';

    protected $description = 'Export or apply the editor review of records waiting for review (wave books only)';

    public function handle(): int
    {
        $database = (string) config('database.connections.'.config('database.default').'.database');
        if (in_array(basename($database), (array) config('content_pipeline.forbidden_databases'), true)) {
            $this->error("Refused: database \"{$database}\" is on the forbidden list.");

            return self::FAILURE;
        }
        if ($path = $this->option('export')) {
            return $this->export((string) $path);
        }
        if ($path = $this->option('apply')) {
            return $this->apply((string) $path);
        }
        if ($path = $this->option('triage')) {
            return $this->triage((string) $path);
        }
        $this->error('Give --export, --triage or --apply.');

        return self::FAILURE;
    }

    private function export(string $path): int
    {
        $fh = fopen($path, 'wb');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, self::COLUMNS, ',', '"', '');
        $n = 0;
        $byFlag = [];
        $q = ArchiveRecipe::query()->whereIn('rights_group', WaveSelector::rightsGroups())->where('needs_review', true)
            ->where('content_policy', CatalogRecord::FULL_TEXT)->whereNull('exclusion_reason')->whereNull('duplicate_of_id')->orderBy('id');
        foreach ($q->lazyById(500) as $r) {
            $flags = array_map(fn ($f) => is_string($f) ? $f : json_encode($f), (array) $r->quality_flags);
            foreach ($flags as $f) {
                $byFlag[$f] = ($byFlag[$f] ?? 0) + 1;
            }
            fputcsv($fh, [$r->id, $r->record_sha256, $r->source_title, $r->source_year, $r->displayTitle(), implode('; ', $flags),
                count($r->ingredientLines()), count($r->directionSteps()),
                mb_substr((string) preg_replace('/\s+/u', ' ', (string) $r->body_markdown), 0, 300),
                url('/admin/catalog/'.$r->id), '', '', '', ''], ',', '"', '');
            $n++;
        }
        fclose($fh);
        arsort($byFlag);
        $this->info("{$n} records to review written to {$path} (".hash_file('sha256', $path).').');
        $this->table(['Flag', 'Records'], array_map(fn ($k, $v) => [$k, $v], array_keys(array_slice($byFlag, 0, 12, true)), array_slice($byFlag, 0, 12, true)));

        return self::SUCCESS;
    }

    private function apply(string $path): int
    {
        try {
            $raw = (string) file_get_contents($path);
            $raw = str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw;
            $fh = fopen('php://memory', 'w+b');
            fwrite($fh, $raw);
            rewind($fh);
            if (fgetcsv($fh, null, ',', '"', '') !== self::COLUMNS) {
                throw new RuntimeException('The sheet does not have the expected columns.');
            }
            $done = ['approve' => 0, 'reject' => 0, 'empty' => 0];
            DB::beginTransaction();
            while (($row = fgetcsv($fh, null, ',', '"', '')) !== false) {
                if ($row === [null]) {
                    continue;
                }
                $r = array_combine(self::COLUMNS, array_map(fn ($x) => trim((string) $x), $row));
                $v = mb_strtolower($r['VERDICT']);
                if ($v === '' && $r['REVIEWED_BY'] === '') {
                    $done['empty']++;

                    continue;
                }
                if (! in_array($v, ['approve', 'reject'], true) || $r['REVIEWED_BY'] === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $r['REVIEWED_AT'])) {
                    throw new RuntimeException("record {$r['id']}: VERDICT must be approve or reject, with REVIEWED_BY and REVIEWED_AT (YYYY-MM-DD).");
                }
                $rec = ArchiveRecipe::query()->find((int) $r['id']);
                if (! $rec || $rec->record_sha256 !== $r['record_sha256']) {
                    throw new RuntimeException("record {$r['id']}: missing or changed since the sheet was made.");
                }
                $flags = array_merge((array) $rec->quality_flags, ["editor_review:{$v}:{$r['REVIEWED_AT']}:".mb_substr($r['REVIEWED_BY'], 0, 80)]);
                $set = $v === 'approve' ? ['needs_review' => false] : ['exclusion_reason' => 'editor_rejected'];
                DB::table('archive_recipes')->where('id', $rec->id)->update($set + ['quality_flags' => json_encode($flags, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
                $done[$v]++;
            }
            fclose($fh);
            $this->option('dry-run') ? DB::rollBack() : DB::commit();
        } catch (Throwable $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $this->error('Refused, nothing written: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->table(['Approved', 'Rejected', 'Left empty'], [[$done['approve'], $done['reject'], $done['empty']]]);
        $this->info($this->option('dry-run') ? 'Dry run: rolled back.' : 'Applied. Run content:registry and content:cycle again for these records.');

        return self::SUCCESS;
    }

    /** @return list<string> */
    public static function flagsOf(string $cell): array
    {
        return array_values(array_filter(array_map('trim', explode(';', $cell)), fn ($f) => $f !== ''));
    }

    /** @return list<string> the flags of a row that are not minor (empty: the row may be approved by the rule) */
    public static function criticalFlags(string $cell): array
    {
        $minor = (array) config('content_pipeline.review.minor_flags', []);

        return array_values(array_diff(self::flagsOf($cell), $minor));
    }

    private function triage(string $path): int
    {
        $out = (string) $this->option('out');
        $by = trim((string) $this->option('by'));
        $date = (string) $this->option('date');
        if ($out === '' || $by === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $this->error('--triage needs --out, --by and --date=YYYY-MM-DD.');

            return self::FAILURE;
        }
        $raw = (string) file_get_contents($path);
        $raw = str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw;
        $in = fopen('php://memory', 'w+b');
        fwrite($in, $raw);
        rewind($in);
        if (fgetcsv($in, null, ',', '"', '') !== self::COLUMNS) {
            $this->error('The sheet does not have the expected columns.');

            return self::FAILURE;
        }
        $fh = fopen($out, 'wb');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, self::COLUMNS, ',', '"', '');
        $approved = $left = 0;
        $why = [];
        while (($row = fgetcsv($in, null, ',', '"', '')) !== false) {
            if ($row === [null]) {
                continue;
            }
            $r = array_combine(self::COLUMNS, $row);
            $critical = self::criticalFlags((string) $r['flags']);
            if ($critical === [] && self::flagsOf((string) $r['flags']) !== []) {
                [$r['VERDICT'], $r['REVIEWED_BY'], $r['REVIEWED_AT']] = ['approve', $by, $date];
                $r['NOTE'] = 'auto-triage: only minor flags ('.$r['flags'].')';
                $approved++;
            } else {
                $r['NOTE'] = 'needs a person: '.($critical === [] ? 'no flags' : implode(', ', $critical));
                foreach ($critical as $f) {
                    $why[$f] = ($why[$f] ?? 0) + 1;
                }
                $left++;
            }
            fputcsv($fh, array_values($r), ',', '"', '');
        }
        fclose($fh);
        arsort($why);
        $this->info("Approved by the rule: {$approved}; left for a person: {$left}. Written to {$out} (".hash_file('sha256', $out).').');
        $this->table(['Critical flag', 'Records'], array_map(fn ($k, $v) => [$k, $v], array_keys($why), $why));
        $this->line('Nothing written to the database. Apply with: content:review-sheet --apply='.$out);

        return self::SUCCESS;
    }
}
