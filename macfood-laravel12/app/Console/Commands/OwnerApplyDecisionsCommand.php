<?php

namespace App\Console\Commands;

use App\Models\BibliographicReview;
use App\Models\BibliographicSource;
use App\Models\RightsAssessment;
use App\Models\RightsComponent;
use App\Support\Attribution\BibliographicReviewer;
use App\Support\Attribution\RightsAssessor;
use App\Support\Owner\DecisionFiles;
use App\Support\Publication\ComponentProfiles;
use App\Support\Publication\DemoBlocklist;
use App\Support\Publication\PublicationGate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Applies the owner's signed decision files in one command. Only what the
 * owner wrote is applied; an empty row is skipped, a malformed row refuses
 * the whole run (nothing written).
 *
 * Books (books.csv), for every row with DECISION, DECIDED_BY and DECIDED_AT:
 *  - the bibliographic source of the book (found or created) is linked to
 *    its records; the number of records must equal records_in_catalog;
 *  - "cleared": the source gets the proposed component profile, recorded
 *    with who and when, and the edition year of the row as verified by the
 *    owner; every component of the profile is present;
 *  - every component gets the decision for every required jurisdiction
 *    (RightsAssessor; decided_by_type "person", decided_by = DECIDED_BY).
 * Demo list (demo_blocklist.json), when approved_by and approved_at are set:
 *  - every entry must be a record of the database; the file is copied to the
 *    configured path and its SHA-256 pinned in config/macfood.php.
 *
 * Nothing is published and no publication permission is granted: that stays
 * publication:apply-wave with its manifest.
 */
class OwnerApplyDecisionsCommand extends Command
{
    protected $signature = 'owner:apply-decisions
        {--books= : The signed books.csv}
        {--demo= : The signed demo_blocklist.json}
        {--dry-run : Check and apply in a transaction that is rolled back; no file is written}
        {--execute : Apply}
        {--database= : Required with --execute: the name of the current database}
        {--config-path= : config file holding the demo list hash (default config/macfood.php)}';

    protected $description = 'Apply the owner decision files (rights per book, demo list); publishes nothing';

    private BibliographicReviewer $reviewer;

    public function handle(RightsAssessor $assessor, BibliographicReviewer $reviewer): int
    {
        $this->reviewer = $reviewer;
        if ((bool) $this->option('dry-run') === (bool) $this->option('execute')) {
            $this->error('Give exactly one of --dry-run or --execute.');

            return self::FAILURE;
        }
        $database = (string) DB::connection()->getDatabaseName();
        if ($this->option('execute') && $this->option('database') !== $database) {
            $this->error("--execute needs --database={$database} (the current database) as a confirmation.");

            return self::FAILURE;
        }
        if (in_array(basename($database), (array) config('content_pipeline.forbidden_databases'), true)) {
            $this->error("Refused: database \"{$database}\" is on the forbidden list.");

            return self::FAILURE;
        }
        if (! $this->option('books') && ! $this->option('demo')) {
            $this->error('Give --books and/or --demo.');

            return self::FAILURE;
        }

        try {
            $demo = $this->option('demo') ? $this->checkDemo((string) $this->option('demo')) : null;
            $rows = $this->option('books') ? DecisionFiles::readCsv((string) $this->option('books')) : [];
            $booksSha = $this->option('books') ? hash_file('sha256', (string) $this->option('books')) : null;
            $signed = array_values(array_filter($rows, fn ($r) => $r['DECISION'] !== '' || $r['DECIDED_BY'] !== '' || $r['DECIDED_AT'] !== ''));
            foreach ($signed as $r) {
                $this->checkRow($r);
            }

            $report = [];
            DB::beginTransaction();
            try {
                foreach ($signed as $r) {
                    $report[] = $this->applyBook($r, $assessor, (string) $booksSha);
                }
                if ($this->option('dry-run')) {
                    DB::rollBack();
                } else {
                    DB::commit();
                }
            } catch (Throwable $e) {
                DB::rollBack();
                throw $e;
            }
        } catch (Throwable $e) {
            $this->error('Refused, nothing written: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->line(count($rows).' book rows read; '.count($signed).' signed; '.(count($rows) - count($signed)).' left empty (nothing applied).');
        if ($report !== []) {
            $this->table(['Book', 'Decision', 'By', 'Source', 'Records linked', 'Assessments'], array_map(fn ($x) => [
                Str::limit($x['book'], 50), $x['decision'], $x['by'], $x['slug'], $x['linked'], $x['assessments'],
            ], $report));
        }

        if ($demo !== null) {
            if ($this->option('dry-run')) {
                $this->line("Demo list: approved by {$demo['by']}, {$demo['count']} entries, sha256 {$demo['sha']} (dry run: not written, not pinned).");
            } else {
                $this->pinDemo($demo);
                $this->info("Demo list written to {$demo['path']} and sha256 {$demo['sha']} pinned in ".$this->configPath().'.');
            }
        }
        $this->info($this->option('dry-run') ? 'Dry run: rolled back, nothing written.' : 'Applied. Nothing is published; next: content:wave and publication:apply-wave.');

        return self::SUCCESS;
    }

    private function checkRow(array $r): void
    {
        $where = "book \"{$r['source_title']}\"";
        if (! in_array($r['DECISION'], (array) config('owner_decisions.decisions'), true)) {
            throw new RuntimeException("{$where}: DECISION must be one of ".implode(', ', (array) config('owner_decisions.decisions')).' (or leave the row empty).');
        }
        if ($r['DECIDED_BY'] === '' || preg_match('/pending|<|>|your|ваш/iu', $r['DECIDED_BY'])) {
            throw new RuntimeException("{$where}: DECIDED_BY must be the name of the person deciding.");
        }
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $r['DECIDED_AT'], $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || $r['DECIDED_AT'] > now()->toDateString()) {
            throw new RuntimeException("{$where}: DECIDED_AT must be a date YYYY-MM-DD, not in the future.");
        }
        if (! isset(ComponentProfiles::profiles()[$r['profile_proposed']])) {
            throw new RuntimeException("{$where}: unknown component profile \"{$r['profile_proposed']}\".");
        }
    }

    private function applyBook(array $r, RightsAssessor $assessor, string $booksSha): array
    {
        $records = fn () => DB::table('archive_recipes')->where('collection', $r['collection'])->where('source_title', $r['source_title']);
        $n = $records()->count();
        if ($n !== (int) $r['records_in_catalog']) {
            throw new RuntimeException("book \"{$r['source_title']}\": {$n} records in the catalog, the file says {$r['records_in_catalog']} (generate the files again).");
        }
        $source = BibliographicSource::query()->where('legacy_key', $r['book_key'])->first() ?? $this->createSource($r);
        $other = $records()->whereNotNull('bibliographic_source_id')->where('bibliographic_source_id', '!=', $source->id)->count();
        if ($other > 0) {
            throw new RuntimeException("book \"{$r['source_title']}\": {$other} records are linked to another source.");
        }
        $linked = $records()->whereNull('bibliographic_source_id')->update(['bibliographic_source_id' => $source->id]);

        $profile = $r['DECISION'] === RightsAssessment::CLEARED ? $r['profile_proposed'] : ($source->component_profile ?: $r['profile_proposed']);
        if ($r['DECISION'] === RightsAssessment::CLEARED) {
            $source->forceFill(['component_profile' => $profile, 'component_profile_decided_by' => $r['DECIDED_BY'],
                'component_profile_decided_at' => $r['DECIDED_AT'].' 00:00:00'])->save();
            // The owner signs the row with its edition year: that year is now
            // verified by a person and may be shown (AttributionPresenter).
            if (preg_match('/^\d{4}$/', $r['edition_year']) && ! ($source->edition_year_verified && (int) $source->edition_year === (int) $r['edition_year'])) {
                $this->reviewer->decide($source, 'edition_year', BibliographicReview::VERIFIED, $r['edition_year'],
                    "Edition year confirmed by the owner in the decision file (books.csv sha256 {$booksSha}).", [], $r['DECIDED_BY']);
            }
        }

        $text = "Owner decision file (books.csv sha256 {$booksSha}), {$r['DECIDED_AT']}. US: {$r['us_basis_proposed']}. EU: {$r['eu_basis_proposed']}."
            .($r['OWNER_NOTE'] !== '' ? " Note: {$r['OWNER_NOTE']}" : '');
        $made = 0;
        foreach (ComponentProfiles::components($profile) as $name) {
            $component = RightsComponent::query()->firstOrCreate(['source_id' => $source->id, 'component' => $name], ['present' => true]);
            if (! $component->present) {
                throw new RuntimeException("book \"{$r['source_title']}\": component {$name} is marked not present.");
            }
            foreach (PublicationGate::requiredJurisdictions() as $j) {
                $current = PublicationGate::currentAssessment($component->id, $j);
                if ($current && $current->status === $r['DECISION'] && $current->decided_by === $r['DECIDED_BY'] && $current->decided_by_type === 'person') {
                    continue;
                }
                $assessor->assess($component, $j, $r['DECISION'], $r['DECISION'] === RightsAssessment::CLEARED ? 'public_domain_assessed' : 'none',
                    $text, 'person', $r['DECIDED_BY']);
                $made++;
            }
        }

        return ['book' => $r['source_title'], 'decision' => $r['DECISION'], 'by' => $r['DECIDED_BY'], 'slug' => $source->slug, 'linked' => $linked, 'assessments' => $made];
    }

    private function createSource(array $r): BibliographicSource
    {
        $base = rtrim(Str::limit(Str::slug($r['collection'].' '.$r['source_title']), 110, ''), '-');
        $slug = $base;
        for ($i = 2; BibliographicSource::query()->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }
        $year = preg_match('/^\d{4}$/', $r['edition_year']) ? (int) $r['edition_year'] : null;

        return BibliographicSource::create([
            'slug' => $slug,
            'legacy_key' => $r['book_key'],
            'title_full' => $r['source_title'],
            'title_short' => Str::limit($r['source_title'], 250, ''),
            'title_source' => 'catalogue',
            'edition_year' => $year,
            'edition_year_status' => BibliographicSource::YEAR_UNVERIFIED,
            'language' => 'en',
            'transcription_layer' => $r['kind'],
            'legacy_values' => ['created_by' => 'owner:apply-decisions', 'author' => $r['author'], 'author_life' => $r['author_life']],
        ]);
    }

    /** @return array{path: string, sha: string, bytes: string, by: string, count: int} */
    private function checkDemo(string $path): array
    {
        $bytes = (string) @file_get_contents($path);
        $data = json_decode($bytes, true);
        if (! is_array($data) || ($data['format'] ?? null) !== DemoBlocklist::FORMAT || ! is_array($data['entries'] ?? null)) {
            throw new RuntimeException('demo list: not in format '.DemoBlocklist::FORMAT.'.');
        }
        $by = trim((string) ($data['approved_by'] ?? ''));
        $at = trim((string) ($data['approved_at'] ?? ''));
        if ($by === '' || $at === '' || preg_match('/pending|<|>/i', $by)) {
            throw new RuntimeException('demo list: approved_by and approved_at are not filled in by the owner.');
        }
        $expected = (int) config('macfood.publication.demo_blocklist.expected_entries');
        if (count($data['entries']) !== $expected) {
            throw new RuntimeException('demo list: '.count($data['entries'])." entries, expected {$expected}.");
        }
        foreach ($data['entries'] as $i => $e) {
            $found = DB::table('archive_recipes')->where('record_sha256', (string) ($e['record_sha256'] ?? ''))
                ->where('collection', (string) @hex2bin((string) ($e['collection_hex'] ?? '')))
                ->where('source_slug', (string) @hex2bin((string) ($e['source_slug_hex'] ?? '')))->exists();
            if (! $found) {
                throw new RuntimeException("demo list: entry {$i} ({$e['label']}) is not a record of this database.");
            }
        }

        return ['path' => (string) config('macfood.publication.demo_blocklist.path'), 'sha' => hash('sha256', $bytes), 'bytes' => $bytes, 'by' => $by, 'count' => count($data['entries'])];
    }

    private function configPath(): string
    {
        return (string) ($this->option('config-path') ?: config_path('macfood.php'));
    }

    private function pinDemo(array $demo): void
    {
        $cfg = $this->configPath();
        $php = (string) file_get_contents($cfg);
        $new = preg_replace("/('demo_blocklist'\s*=>\s*\[.*?'sha256'\s*=>\s*)(null|'[0-9a-f]{64}')/s", "\$1'{$demo['sha']}'", $php, 1, $count);
        if ($count !== 1 || $new === null) {
            throw new RuntimeException("demo list: the sha256 line of demo_blocklist was not found in {$cfg}.");
        }
        if (! is_dir(dirname($demo['path']))) {
            mkdir(dirname($demo['path']), 0775, true);
        }
        file_put_contents($demo['path'], $demo['bytes']);
        file_put_contents($cfg, $new);
    }
}
