<?php

namespace Tests\Feature\Stage2;

use App\Console\Commands\AttributionVerifyRedaction;
use App\Models\BibliographicSource;
use App\Models\EvidenceItem;
use App\Support\Attribution\EvidenceRedaction;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * Variant 3, decision Р-A: archive.org evidence is kept in Git only as
 * redacted copies (rule r1) with a pinned manifest. Tests E-1 … E-12.
 *
 * The tests never need the real originals: "without originals" is a copy of
 * the evidence directory without them, and every check that needs an
 * original uses a fixture with invented data (@example.org).
 */
class EvidenceRedactionTest extends TestCase
{
    use MakesArchiveRecords;
    use ResetsDatabase;

    private const DIR = 'attribution_evidence/v3_2026-12-15';

    /** Sources whose evidence is an archive.org record. */
    private const IA_SOURCES = [
        ['australian-table', 'The English and Australian Cookery Book'],
        ['indian-kitchen', 'The Indian Cookery Book'],
        ['indian-kitchen', 'Culinary Jottings for Madras'],
        ['jewish-kitchen', 'An Easy and Economical Book of Jewish Cookery'],
        ['jewish-kitchen', 'The Jewish Manual'],
        ['louisiana-creole', 'La Cuisine Creole'],
        ['ottoman-turkish', 'A Turkish Cookery Book'],
    ];

    private array $temp = [];

    protected function tearDown(): void
    {
        foreach ($this->temp as $dir) {
            File::deleteDirectory($dir);
        }
        parent::tearDown();
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir().'/macfood_r1_'.bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);

        return $this->temp[] = $dir;
    }

    private function evidenceDir(): string
    {
        return database_path('data/'.self::DIR);
    }

    /** @return array<string, array<string, mixed>> */
    private function manifest(): array
    {
        return EvidenceRedaction::loadPinnedManifests($this->evidenceDir());
    }

    /** @return list<string> files of the evidence directory meant for Git (originals excluded) */
    private function gitFiles(): array
    {
        $originals = array_keys($this->manifest());

        return array_values(array_filter(array_map('basename', glob($this->evidenceDir().'/*')), fn ($f) => ! in_array($f, $originals, true)));
    }

    /** A copy of the proposals file and the evidence directory, as a clean checkout has them: without the 7 originals. */
    private function cleanCheckout(): string
    {
        $root = $this->tempDir();
        mkdir($root.'/'.self::DIR, 0700, true);
        copy(database_path('data/attribution_v3_proposals.json'), $root.'/attribution_v3_proposals.json');
        foreach ($this->gitFiles() as $file) {
            copy($this->evidenceDir().'/'.$file, $root.'/'.self::DIR.'/'.$file);
        }

        return $root;
    }

    /**
     * Fixture with invented data: one original, its r1 copy, manifest, pins
     * and a proposals file whose source is not in the database.
     *
     * @return array{root: string, ev: string, originals: string, file: string}
     */
    private function fixture(): array
    {
        $root = $this->tempDir();
        mkdir($root.'/ev');
        mkdir($root.'/originals');
        $original = json_encode(['result' => [
            'title' => 'A fixture cookery book',
            'creator' => 'Example, Author, 1800-1870',
            'uploader' => 'uploader-person@example.org',
            'operator' => 'operator-person@example.org',
            'curation' => '[curator]curator-person@example.org[/curator][date]20200101[/date]',
            'scanner' => 'scanner-person@example.org',
            'copyright-evidence' => 'Evidence reported by scanner-jane-q-example for item fixture on January 1, 2020: no visible notice of copyright.',
            'collection' => ['americana', 'cookbooks'],
            'notes' => 'No copyright page found.',
        ]], JSON_UNESCAPED_SLASHES);
        $name = 'ia_fixture01.json';
        file_put_contents($root.'/originals/'.$name, $original);
        $r = EvidenceRedaction::redact($original, $name);
        file_put_contents($root.'/ev/'.EvidenceRedaction::redactedName($name), $r['bytes']);
        $this->writeManifest($root.'/ev', [EvidenceRedaction::manifestEntry($name, hash('sha256', $original), $r['bytes'], $r['redacted_keys'], $r['redacted_fragments'])]);
        file_put_contents($root.'/proposals.json', json_encode([
            'process' => 'v3-attribution-check',
            'evidence_dir' => 'ev',
            'sources' => [[
                'legacy_key' => 'fixture|A fixture cookery book',
                'evidence' => [['file' => $name, 'kind' => 'catalogue_record', 'claim' => 'edition_year', 'url' => 'https://example.org/fixture', 'retrieved_at' => '2026-12-17', 'sha256' => hash('sha256', $original)]],
                'proposals' => [],
                'rationale' => 'Fixture.',
                'v3_edition_status' => 'none',
            ]],
        ]));

        return ['root' => $root, 'ev' => $root.'/ev', 'originals' => $root.'/originals', 'file' => $name];
    }

    private function writeManifest(string $dir, array $entries): void
    {
        $bytes = EvidenceRedaction::manifestBytes('ev', $entries);
        file_put_contents($dir.'/'.EvidenceRedaction::MANIFEST, $bytes);
        file_put_contents($dir.'/'.EvidenceRedaction::PINS, hash('sha256', $bytes).'  '.EvidenceRedaction::MANIFEST."\n");
    }

    private function backfillIaSources(): void
    {
        foreach (self::IA_SOURCES as $i => [$collection, $title]) {
            $this->insertArchive(['collection' => $collection, 'source_slug' => 'ia-'.$i, 'status' => 'draft', 'source_title' => $title]);
        }
        $this->assertSame(0, Artisan::call('attribution:backfill', ['--execute' => true, '--database' => DB::connection()->getDatabaseName()]));
    }

    private function iaEvidence(): \Illuminate\Support\Collection
    {
        $ids = BibliographicSource::query()->whereIn('legacy_key', array_map(fn ($s) => $s[0].'|'.$s[1], self::IA_SOURCES))->pluck('id');

        return EvidenceItem::query()->where('subject_type', 'bibliographic_source')->whereIn('subject_id', $ids)->get();
    }

    /** E-1: a clean checkout without the 7 originals records the evidence from the redacted copies. */
    public function test_e1_clean_checkout_without_originals_passes(): void
    {
        $root = $this->cleanCheckout();
        foreach (array_keys($this->manifest()) as $original) {
            $this->assertFileDoesNotExist($root.'/'.self::DIR.'/'.$original);
        }
        $this->backfillIaSources();

        $this->assertSame(0, Artisan::call('attribution:propose-from-evidence', ['--execute' => true, '--file' => $root.'/attribution_v3_proposals.json']));
        $output = Artisan::output();
        $this->assertStringContainsString('0 verified, 7 not_available', $output);
        $this->assertStringContainsString('NOT VERIFIED: originals not available', $output);

        $items = $this->iaEvidence();
        $this->assertCount(7, $items);
        foreach ($items as $item) {
            $this->assertSame($item->stored_sha256, hash_file('sha256', $root.'/'.$item->stored_path));
        }
    }

    /** E-2: the manifest matches the proposals file and the copies. */
    public function test_e2_manifest_matches_proposals_and_copies(): void
    {
        $recorded = [];
        foreach (json_decode(file_get_contents(database_path('data/attribution_v3_proposals.json')), true)['sources'] as $source) {
            foreach ($source['evidence'] as $ev) {
                if (str_starts_with($ev['file'], 'ia_')) {
                    $recorded[$ev['file']] = $ev['sha256'];
                }
            }
        }
        $manifest = $this->manifest();
        $this->assertCount(7, $manifest);
        $this->assertEqualsCanonicalizing(array_keys($recorded), array_keys($manifest));
        foreach ($manifest as $original => $entry) {
            $this->assertSame($recorded[$original], $entry['original_sha256'], $original);
            $this->assertSame($entry['redacted_sha256'], hash_file('sha256', $this->evidenceDir().'/'.$entry['redacted_file']));
            $this->assertSame(EvidenceRedaction::redactedName($original), $entry['redacted_file']);
            $this->assertSame('r1', $entry['rule_version']);
            $this->assertSame(EvidenceRedaction::ruleSha256(), $entry['rule_sha256']);
            $this->assertNotEmpty($entry['redacted_keys']);
        }
    }

    /** E-3: no e-mail address, staff login or r1 value in any evidence file meant for Git. */
    public function test_e3_no_personal_data_in_files_for_git(): void
    {
        $files = $this->gitFiles();
        $this->assertContains('REDACTION_MANIFEST.r1.json', $files);
        $this->assertCount(7 + 2 + 12, $files, '7 copies, manifest, pins, 12 Gutenberg files');
        foreach ($files as $file) {
            $bytes = file_get_contents($this->evidenceDir().'/'.$file);
            $this->assertDoesNotMatchRegularExpression(EvidenceRedaction::EMAIL, $bytes, $file);
            $this->assertDoesNotMatchRegularExpression(EvidenceRedaction::LOGIN, $bytes, $file);
        }
        $this->assertDoesNotMatchRegularExpression(EvidenceRedaction::EMAIL, file_get_contents(database_path('data/attribution_v3_proposals.json')));

        foreach ($this->manifest() as $entry) {
            $copy = json_decode(file_get_contents($this->evidenceDir().'/'.$entry['redacted_file']), true)['result'];
            foreach (EvidenceRedaction::KEYS as $key) {
                if (array_key_exists($key, $copy)) {
                    $this->assertSame(EvidenceRedaction::PLACEHOLDER, $copy[$key], "{$entry['redacted_file']}: {$key}");
                }
            }
            $this->assertSame(array_values(array_filter(array_keys($copy), fn ($k) => in_array($k, EvidenceRedaction::KEYS, true))),
                array_values(array_filter(array_map(fn ($p) => substr($p, 7), $entry['redacted_keys']), fn ($k) => in_array($k, EvidenceRedaction::KEYS, true))));
        }
        // The staff login inside copyright-evidence is replaced, the evidence text is kept.
        $jottings = json_decode(file_get_contents($this->evidenceDir().'/ia_culinaryjottings00kenn.r1.redacted.json'), true)['result']['copyright-evidence'];
        $this->assertStringStartsWith('Evidence reported by [REDACTED-r1] for item culinaryjottings00kenn', $jottings);
        $this->assertStringContainsString('no visible notice of copyright', $jottings);
    }

    /** E-4: every copy says it is not the original, and its name says so. */
    public function test_e4_copies_are_marked(): void
    {
        foreach ($this->manifest() as $original => $entry) {
            $this->assertStringEndsWith('.r1.redacted.json', $entry['redacted_file']);
            $doc = json_decode(file_get_contents($this->evidenceDir().'/'.$entry['redacted_file']), true);
            $this->assertSame(EvidenceRedaction::BLOCK, array_key_first($doc));
            $this->assertStringStartsWith('REDACTED COPY', $doc[EvidenceRedaction::BLOCK]['status']);
            $this->assertSame($original, $doc[EvidenceRedaction::BLOCK]['original_file']);
            $this->assertSame($entry['original_sha256'], $doc[EvidenceRedaction::BLOCK]['original_sha256']);
        }
    }

    /** E-5: one changed byte in a copy stops the run before anything is written. */
    public function test_e5_changed_copy_fails(): void
    {
        $root = $this->cleanCheckout();
        $copy = $root.'/'.self::DIR.'/ia_b21505524.r1.redacted.json';
        $bytes = file_get_contents($copy);
        file_put_contents($copy, substr($bytes, 0, -2).'X'.substr($bytes, -1));

        $this->assertSame(1, Artisan::call('attribution:propose-from-evidence', ['--dry-run' => true, '--file' => $root.'/attribution_v3_proposals.json']));
        $this->assertStringContainsString('Evidence file missing or changed: ia_b21505524.r1.redacted.json', Artisan::output());
        $this->assertSame(0, EvidenceItem::count());
    }

    /** E-6: an original on disk is checked: changed → error, correct → verified. */
    public function test_e6_original_present_is_checked(): void
    {
        $fx = $this->fixture();
        $file = $fx['root'].'/proposals.json';

        copy($fx['originals'].'/'.$fx['file'], $fx['ev'].'/'.$fx['file']);
        $this->assertSame(0, Artisan::call('attribution:propose-from-evidence', ['--dry-run' => true, '--file' => $file, '--require-originals' => true]));
        $this->assertStringContainsString('1 verified, 0 not_available', Artisan::output());

        file_put_contents($fx['ev'].'/'.$fx['file'], str_replace('fixture cookery', 'fixture cookerY', file_get_contents($fx['ev'].'/'.$fx['file'])));
        $this->assertSame(1, Artisan::call('attribution:propose-from-evidence', ['--dry-run' => true, '--file' => $file]));
        $this->assertStringContainsString('Evidence original does not match its redacted copy: '.$fx['file'], Artisan::output());
    }

    /** E-7: --require-originals without the originals is an error. */
    public function test_e7_require_originals_without_originals_fails(): void
    {
        $root = $this->cleanCheckout();
        $this->assertSame(1, Artisan::call('attribution:propose-from-evidence', ['--dry-run' => true, '--require-originals' => true, '--file' => $root.'/attribution_v3_proposals.json']));
        $this->assertStringContainsString('Evidence original not available (NOT VERIFIED)', Artisan::output());
        $this->assertSame(0, EvidenceItem::count());
    }

    /** E-8′: the 7 evidence items point to the redacted copies and their SHA-256. */
    public function test_e8_evidence_items_point_to_redacted_copies(): void
    {
        $this->backfillIaSources();
        $this->assertSame(0, Artisan::call('attribution:propose-from-evidence', ['--execute' => true]));

        $byCopy = [];
        foreach ($this->manifest() as $entry) {
            $byCopy[self::DIR.'/'.$entry['redacted_file']] = $entry['redacted_sha256'];
        }
        $items = $this->iaEvidence();
        $this->assertCount(7, $items);
        foreach ($items as $item) {
            $this->assertStringEndsWith('.r1.redacted.json', $item->stored_path);
            $this->assertSame($byCopy[$item->stored_path], $item->stored_sha256);
        }
        $originals = array_map(fn ($f) => self::DIR.'/'.$f, array_keys($this->manifest()));
        $this->assertSame(0, EvidenceItem::query()->whereIn('stored_path', $originals)->count());
    }

    /** E-9′: the released manifest is pinned; one changed byte fails both commands. */
    public function test_e9_manifest_is_pinned(): void
    {
        $pins = file_get_contents($this->evidenceDir().'/'.EvidenceRedaction::PINS);
        $this->assertSame(hash_file('sha256', $this->evidenceDir().'/'.EvidenceRedaction::MANIFEST).'  '.EvidenceRedaction::MANIFEST."\n", $pins);

        $root = $this->cleanCheckout();
        $manifest = $root.'/'.self::DIR.'/'.EvidenceRedaction::MANIFEST;
        file_put_contents($manifest, str_replace('"status": "Released', '"status": "released', file_get_contents($manifest)));

        $this->assertSame(1, Artisan::call('attribution:propose-from-evidence', ['--dry-run' => true, '--file' => $root.'/attribution_v3_proposals.json']));
        $this->assertStringContainsString('Redaction manifest missing or changed: REDACTION_MANIFEST.r1.json', Artisan::output());
        $this->assertSame(1, Artisan::call('attribution:verify-redaction', ['--file' => $root.'/attribution_v3_proposals.json']));
    }

    /** E-10: verify-redaction reproduces a copy from its original byte for byte. */
    public function test_e10_verify_redaction_reproduces_copies(): void
    {
        $fx = $this->fixture();
        $this->assertSame(0, Artisan::call('attribution:verify-redaction', ['--file' => $fx['root'].'/proposals.json', '--originals' => $fx['originals']]));
        $output = Artisan::output();
        $this->assertStringContainsString('1 verified, 0 mismatch, 0 not_available', $output);
        $this->assertStringNotContainsString('NOT VERIFIED', $output);

        $copy = file_get_contents($fx['ev'].'/ia_fixture01.r1.redacted.json');
        $this->assertSame(EvidenceRedaction::redact(file_get_contents($fx['originals'].'/'.$fx['file']), $fx['file'])['bytes'], $copy);
        $this->assertDoesNotMatchRegularExpression(EvidenceRedaction::EMAIL, $copy);
        $this->assertStringNotContainsString('jane-q-example', $copy);
        $doc = json_decode($copy, true);
        $this->assertSame(['result.uploader', 'result.operator', 'result.curation', 'result.scanner'], $doc[EvidenceRedaction::BLOCK]['redacted_keys']);
        $this->assertSame(['result.copyright-evidence'], $doc[EvidenceRedaction::BLOCK]['redacted_fragments']);
        $this->assertSame('Evidence reported by [REDACTED-r1] for item fixture on January 1, 2020: no visible notice of copyright.', $doc['result']['copyright-evidence']);
        $this->assertSame('A fixture cookery book', $doc['result']['title']);
        $this->assertSame(['americana', 'cookbooks'], $doc['result']['collection']);
    }

    /** E-11: without originals verify-redaction says NOT VERIFIED with its own exit code. */
    public function test_e11_verify_redaction_without_originals_is_not_verified(): void
    {
        $root = $this->cleanCheckout();
        $status = Artisan::call('attribution:verify-redaction', ['--file' => $root.'/attribution_v3_proposals.json']);
        $output = Artisan::output();

        $this->assertSame(AttributionVerifyRedaction::NOT_VERIFIED, $status);
        $this->assertNotSame(0, $status);
        $this->assertSame(7, preg_match_all('/\|\s*not_available\s*\|/', $output));
        $this->assertStringContainsString('Copies: 7, failed: 0. Originals: 0 verified, 0 mismatch, 7 not_available.', $output);
        $this->assertStringContainsString('NOT VERIFIED: originals not available (7 of 7)', $output);
        $this->assertDoesNotMatchRegularExpression('/\|\s*verified\s*\|/', $output);
    }

    /** E-12: a value changed outside the redacted keys is a mismatch, even with a consistent manifest. */
    public function test_e12_change_outside_redacted_keys_is_mismatch(): void
    {
        $fx = $this->fixture();
        $copyPath = $fx['ev'].'/ia_fixture01.r1.redacted.json';
        $changed = str_replace('"No copyright page found."', '"Copyright page found."', file_get_contents($copyPath));
        file_put_contents($copyPath, $changed);
        $original = file_get_contents($fx['originals'].'/'.$fx['file']);
        $r = EvidenceRedaction::redact($original, $fx['file']);
        $this->writeManifest($fx['ev'], [EvidenceRedaction::manifestEntry($fx['file'], hash('sha256', $original), $changed, $r['redacted_keys'], $r['redacted_fragments'])]);

        // Without the original the copy looks consistent: only NOT VERIFIED.
        $this->assertSame(AttributionVerifyRedaction::NOT_VERIFIED, Artisan::call('attribution:verify-redaction', ['--file' => $fx['root'].'/proposals.json']));
        // With the original the rule exposes the change.
        $this->assertSame(1, Artisan::call('attribution:verify-redaction', ['--file' => $fx['root'].'/proposals.json', '--originals' => $fx['originals']]));
        $this->assertStringContainsString('0 verified, 1 mismatch', Artisan::output());
        $entry = EvidenceRedaction::loadPinnedManifests($fx['ev'])[$fx['file']];
        $this->assertSame(EvidenceRedaction::MISMATCH, EvidenceRedaction::originalStatus($fx['originals'].'/'.$fx['file'], $entry, $fx['ev']));
    }
}
