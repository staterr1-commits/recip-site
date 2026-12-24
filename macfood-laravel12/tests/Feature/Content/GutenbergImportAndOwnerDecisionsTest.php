<?php

namespace Tests\Feature\Content;

use App\Content\Registry\Sources\GutenbergCandidateSource;
use App\Content\Titles\TitleSuffixer;
use App\Content\Wave\WaveSelector;
use App\Models\ArchiveRecipe;
use App\Models\BibliographicReview;
use App\Models\BibliographicSource;
use App\Models\ContentRegistryEntry as E;
use App\Models\RightsAssessment;
use App\Support\Attribution\BibliographicReviewer;
use App\Support\Gutenberg\GutenbergRecord;
use App\Support\Owner\DecisionFiles;
use App\Support\Publication\ComponentProfiles;
use App\Support\Publication\DemoBlocklist;
use App\Support\Publication\PublicationGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * Project Gutenberg import (text, checksums, no licence or trademark text,
 * honest attribution), title suffixes for shared titles, quality grade B in
 * the wave, the editor review sheet and the owner decision files: generated
 * empty, applied only when signed, publishing nothing.
 */
class GutenbergImportAndOwnerDecisionsTest extends TestCase
{
    use MakesArchiveRecords;
    use ResetsDatabase;

    private string $dir;

    /** A one-key demonstration list (DEC-02), pinned as the wave requires. */
    private function pinDemoKeys(string $collection = 'nowhere', string $slug = 'no-demo'): void
    {
        $csv = tempnam(sys_get_temp_dir(), 'mf-demo-');
        $this->beforeApplicationDestroyed(fn () => @unlink($csv));
        file_put_contents($csv, "n,key,collection,source_slug,record_sha256_in_import\n1,{$collection}/{$slug},{$collection},{$slug},\n");
        config(['content_pipeline.engine.demo_keys' => ['path' => $csv, 'sha256' => hash_file('sha256', $csv), 'expected' => 1]]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->pinDemoKeys();
        $this->dir = sys_get_temp_dir().'/mf-gb-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/txt', 0775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    private const BOOK = [
        'The Project Gutenberg eBook of A Test Cook Book',            // 1 licence header (never copied)
        '',
        'BOILED CUSTARD.',                                             // 3
        '',
        'One quart of milk, four eggs, sugar to taste.',
        '[Illustration: A custard cup]',
        'Boil the milk, beat in the eggs and stir till thick.',        // 7
        '',
        'APPLE PIE.',                                                  // 9
        '',
        'Six apples, a crust of paste.',
        'Line the dish, fill with apples and bake one hour.',          // 12
        '',
        'Rice Pudding',                                                // 14
        'A cup of rice, a quart of milk.',
        'Bake slowly two hours.',                                      // 16
        '',
        'End of the Project Gutenberg eBook',                          // 18
    ];

    private function row(string $key, int $from, int $to, string $status, array $o = []): array
    {
        $span = implode("\n", array_slice(self::BOOK, $from - 1, $to - $from + 1));

        return $o + ['pg_id' => '999', 'key' => $key, 'line_from' => $from, 'line_to' => $to, 'title_original' => self::BOOK[$from - 1],
            'ingredients' => ['One quart of milk', 'four eggs'], 'ingredients_from_prose' => [], 'directions' => ['Boil the milk and stir.'],
            'span_text' => $span, 'span_sha256' => hash('sha256', $span), 'status' => $status, 'reject_reasons' => [], 'review_flags' => []];
    }

    /** @return array{0: string, 1: string} manifest, decisions */
    private function frozen(array $rows): array
    {
        file_put_contents($this->dir.'/txt/pg999.txt', implode("\n", self::BOOK));
        $manifest = [['pg_id' => '999', 'file' => 'pg999.txt', 'sha256' => hash_file('sha256', $this->dir.'/txt/pg999.txt'),
            'catalog' => ['Title' => 'A Test Cook Book', 'Authors' => 'Cook, Ann, 1820-1890', 'Subjects' => 'Cooking, American'],
            'pg_header' => ['author' => 'Ann Cook'], 'e0c' => ['death_max' => 1890, 'fm_year_max' => 1885]]];
        file_put_contents($m = $this->dir.'/MANIFEST.json', json_encode($manifest));
        file_put_contents($d = $this->dir.'/decisions.jsonl', implode("\n", array_map('json_encode', $rows))."\n");

        return [$m, $d];
    }

    private function import(array $rows, array $extra = []): PendingCommand
    {
        [$m, $d] = $this->frozen($rows);

        return $this->artisan('content:gutenberg-import', $extra + ['books' => $this->dir.'/txt', '--manifest' => $m, '--decisions' => $d,
            '--tar-sha256' => str_repeat('a', 64), '--confirm' => 'IMPORT-GUTENBERG-DRAFTS']);
    }

    private function standardRows(): array
    {
        $bad = $this->row('g999:9', 9, 12, 'accept', ['title_original' => 'APPLE PIE.', 'ingredients' => ['six apples', 'paste'], 'directions' => ['Bake one hour.']]);
        $bad['span_text'] .= ' (changed)';
        $bad['span_sha256'] = hash('sha256', $bad['span_text']);

        return [
            $this->row('g999:3', 3, 7, 'accept'),
            $bad,                                                                    // not the book's text
            $this->row('g999:14', 14, 16, 'review', ['ingredients' => ['rice', 'milk'], 'directions' => ['Bake slowly two hours.']]),
            $this->row('g999:1', 1, 1, 'accept', ['ingredients' => ['a', 'b']]),    // mentions Gutenberg
            $this->row('g999:9b', 9, 12, 'reject'),
        ];
    }

    public function test_gutenberg_recipes_are_imported_as_drafts_with_their_text_checksums_and_attribution(): void
    {
        [$m, $d] = $this->frozen($this->standardRows());
        $this->artisan('content:gutenberg-import', ['books' => $this->dir.'/txt', '--manifest' => $m, '--decisions' => $d, '--tar-sha256' => str_repeat('a', 64)])
            ->assertFailed(); // no confirmation word
        $this->artisan('content:gutenberg-import', ['books' => $this->dir.'/txt', '--manifest' => $m, '--decisions' => $d, '--tar-sha256' => str_repeat('a', 64), '--dry-run' => true])
            ->assertSuccessful();
        $this->assertSame(0, ArchiveRecipe::query()->count(), 'dry run writes nothing');

        $this->import($this->standardRows())->assertSuccessful();
        $all = ArchiveRecipe::query()->orderBy('jsonl_line')->get();
        $this->assertSame(['g999:3', 'g999:14'], $all->pluck('source_locator')->all());

        $custard = $all[0];
        $this->assertSame([ArchiveRecipe::ORIGIN_GUTENBERG, GutenbergRecord::COLLECTION, 4, 'draft'], [$custard->origin_type, $custard->collection, (int) $custard->rights_group, $custard->status]);
        $this->assertSame(['BOILED CUSTARD.', 'Boiled Custard', 'Boiled Custard'], [$custard->title_original, $custard->title, $custard->displayTitle()]);
        $this->assertSame(hash('sha256', implode("\n", array_slice(self::BOOK, 2, 5))), $custard->record_sha256, 'checksum of the exact span of the book');
        $this->assertStringNotContainsString('Illustration', (string) $custard->body_markdown);
        $this->assertStringContainsString('Boil the milk, beat in the eggs', (string) $custard->body_markdown);
        $this->assertSame("Bake it.\n\n", GutenbergRecord::stripIllustrations("Bake it.\n\n[Illustration: A PIE (SEE PAGE 8.)"), 'a marker cut off by the span end is removed too');
        $this->assertSame(['Ann Cook', 'A Test Cook Book', '1885'], [$custard->source_author, $custard->source_title, $custard->source_year]);
        $this->assertStringContainsString('Author died 1890', $custard->rights_basis_eu);
        foreach (['license_claimed', 'text_layer', 'editor_credit', 'body_markdown', 'title'] as $col) {
            $this->assertDoesNotMatchRegularExpression('/gutenberg/i', (string) $custard->{$col}, "{$col} carries no Project Gutenberg licence or trademark text");
        }
        $this->assertFalse($custard->needs_review);
        $this->assertTrue($all[1]->needs_review, 'an R4 "review" candidate waits for the editor');
        $this->assertSame(0, ArchiveRecipe::query()->where('status', 'published')->count());

        $this->import($this->standardRows())->assertFailed(); // never a second import
        $this->assertSame(2, ArchiveRecipe::query()->count());
    }

    public function test_integrity_compares_every_imported_record_with_the_frozen_book(): void
    {
        $this->import($this->standardRows())->assertSuccessful();
        $args = ['type' => 'gutenberg', 'path' => $this->dir.'/txt', '--manifest' => $this->dir.'/MANIFEST.json', '--decisions' => $this->dir.'/decisions.jsonl', '--write' => true];
        $this->artisan('integrity:check', $args)->assertSuccessful();
        $this->assertSame(['ok'], ArchiveRecipe::query()->distinct()->pluck('integrity_status')->all());

        DB::table('archive_recipes')->where('source_locator', 'g999:3')->update(['body_markdown' => 'Something else.', 'updated_at' => now()->addSecond()]);
        $this->artisan('integrity:check', $args)->assertFailed();
        $this->assertSame('failed', ArchiveRecipe::query()->where('source_locator', 'g999:3')->value('integrity_status'));

        // A changed book file refuses the whole check.
        file_put_contents($this->dir.'/txt/pg999.txt', 'changed');
        $this->artisan('integrity:check', $args)->assertFailed();
    }

    public function test_an_imported_candidate_is_not_counted_twice_in_the_registry(): void
    {
        $this->import($this->standardRows())->assertSuccessful();
        $src = new GutenbergCandidateSource($this->dir.'/decisions.jsonl', $this->dir.'/MANIFEST.json');
        $items = collect($src->items())->keyBy('sourceKey');
        $id = ArchiveRecipe::query()->where('source_locator', 'g999:3')->value('id');
        $this->assertSame(E::DUPLICATE, $items['g999:3']->baseStatus);
        $this->assertSame(['imported_into_catalog:archive_recipe:'.$id], $items['g999:3']->reasons);
        $this->assertNotSame(E::DUPLICATE, $items['g999:9']->baseStatus, 'a candidate that was not imported keeps its own status');
    }

    public function test_shared_titles_get_book_and_year_and_out_of_scope_records_do_not(): void
    {
        $a = $this->insertArchive(['source_slug' => 'a', 'title' => 'Apple Pie', 'title_original' => 'Apple Pie', 'source_title' => 'The Boston Cooking-School Cook Book', 'source_year' => '1896', 'source_year_num' => 1896]);
        $b = $this->insertArchive(['source_slug' => 'b', 'title' => 'APPLE PIE', 'title_original' => 'APPLE PIE.', 'source_title' => 'Common Sense in the Household', 'source_year' => '1871', 'source_year_num' => 1871]);
        $c = $this->insertArchive(['source_slug' => 'c', 'title' => 'Apple pie', 'title_original' => 'Apple pie', 'source_title' => 'Common Sense in the Household', 'source_year' => '1871', 'source_year_num' => 1871]);
        $other = $this->insertArchive(['source_slug' => 'd', 'title' => 'Apple Pie', 'title_original' => 'Apple Pie', 'rights_group' => 2]);
        $alone = $this->insertArchive(['source_slug' => 'e', 'title' => 'Rice Pudding', 'title_original' => 'Rice Pudding']);
        $before = DB::table('archive_recipes')->orderBy('id')->get(['title', 'title_original', 'record_sha256'])->toJson();

        $dry = app(TitleSuffixer::class)->run(false);
        $this->assertSame(3, $dry['shared']);
        $this->assertSame(0, ArchiveRecipe::query()->whereNotNull('title_suffix')->count(), 'dry run writes nothing');

        app(TitleSuffixer::class)->run(true);
        $s = fn (int $id) => ArchiveRecipe::query()->findOrFail($id);
        $this->assertSame('Apple Pie (Boston Cooking-School Cook Book)', $s($a)->publicTitle(), 'no unverified year on the page');
        $src = BibliographicSource::create(['slug' => 'boston', 'title_full' => 'The Boston Cooking-School Cook Book', 'title_short' => 'The Boston Cooking-School Cook Book', 'legacy_values' => []]);
        app(BibliographicReviewer::class)->decide($src, 'edition_year', BibliographicReview::VERIFIED, '1896', 'test', [], 'Test Owner');
        DB::table('archive_recipes')->where('id', $a)->update(['bibliographic_source_id' => $src->id]);
        $this->assertSame('Apple Pie (Boston Cooking-School Cook Book, 1896)', $s($a)->publicTitle(), 'a verified year is shown');
        $this->assertSame('Common Sense in the Household#1', $s($b)->title_suffix);
        // A heading set in capitals is shown in normal case (PublicText::title); title_original keeps it as printed.
        $this->assertSame('Apple Pie. (Common Sense in the Household, no. 1)', $s($b)->publicTitle());
        $this->assertSame('APPLE PIE.', $s($b)->title_original);
        $this->assertSame('Common Sense in the Household#2', $s($c)->title_suffix);
        $this->assertNull($s($other)->title_suffix, 'records outside the wave books keep their titles');
        $this->assertNull($s($alone)->title_suffix);
        $this->assertSame('Apple Pie', $s($a)->displayTitle(), 'the source title is unchanged');
        $this->assertSame($before, DB::table('archive_recipes')->orderBy('id')->get(['title', 'title_original', 'record_sha256'])->toJson());
        $this->assertSame(['set' => 0, 'cleared' => 0], array_intersect_key(app(TitleSuffixer::class)->run(true), ['set' => 1, 'cleared' => 1]), 'idempotent');
    }

    public function test_the_wave_accepts_quality_grade_b_only_when_configured(): void
    {
        config()->set('content_pipeline.wave.min_quality_grade', 'A');
        $this->assertFalse(WaveSelector::gradeAllowed('B'));
        config()->set('content_pipeline.wave.min_quality_grade', 'B');
        $this->assertTrue(WaveSelector::gradeAllowed('A'));
        $this->assertTrue(WaveSelector::gradeAllowed('B'));
        $this->assertFalse(WaveSelector::gradeAllowed('C'));
        $this->assertFalse(WaveSelector::gradeAllowed(null));
        $this->assertSame([1, 4], WaveSelector::rightsGroups());
    }

    public function test_the_review_sheet_applies_only_what_the_editor_filled_in(): void
    {
        $a = $this->insertArchive(['source_slug' => 'a', 'needs_review' => true]);
        $b = $this->insertArchive(['source_slug' => 'b', 'needs_review' => true]);
        $c = $this->insertArchive(['source_slug' => 'c', 'needs_review' => true]);
        $this->insertArchive(['source_slug' => 'z', 'needs_review' => true, 'rights_group' => 2]);
        $sheet = $this->dir.'/review.csv';
        $this->artisan('content:review-sheet', ['--export' => $sheet])->assertSuccessful();
        $lines = array_map(fn ($l) => str_getcsv($l, ',', '"', ''), array_values(array_filter(explode("\n", substr((string) file_get_contents($sheet), 3)))));
        $this->assertCount(4, $lines, 'header + 3 records of the wave books');
        $this->assertSame(['', '', '', ''], array_slice($lines[1], 10), 'decision columns are empty');

        $lines[1][10] = 'approve';
        $lines[1][11] = 'Test Editor';
        $lines[1][12] = '2026-12-23';
        $lines[2][10] = 'reject';
        $lines[2][11] = 'Test Editor';
        $lines[2][12] = '2026-12-23';
        $write = fn (array $ls) => file_put_contents($sheet, implode("\n", array_map(function ($l) {
            $fh = fopen('php://memory', 'w+');
            fputcsv($fh, $l, ',', '"', '');
            rewind($fh);

            return rtrim((string) stream_get_contents($fh), "\n");
        }, $ls))."\n");
        $write($lines);

        $this->artisan('content:review-sheet', ['--apply' => $sheet, '--dry-run' => true])->assertSuccessful();
        $this->assertTrue(ArchiveRecipe::query()->findOrFail($a)->needs_review, 'dry run rolled back');
        $this->artisan('content:review-sheet', ['--apply' => $sheet])->assertSuccessful();
        $this->assertFalse(ArchiveRecipe::query()->findOrFail($a)->needs_review);
        $this->assertSame('editor_rejected', ArchiveRecipe::query()->findOrFail($b)->exclusion_reason);
        $this->assertTrue(ArchiveRecipe::query()->findOrFail($c)->needs_review, 'an empty row changes nothing');

        $lines[3][10] = 'approve';
        $lines[3][11] = 'Test Editor';
        $lines[3][12] = '2026-12-23';
        $lines[3][1] = str_repeat('0', 64); // record changed since the sheet
        $write($lines);
        $this->artisan('content:review-sheet', ['--apply' => $sheet])->assertFailed();
        $this->assertTrue(ArchiveRecipe::query()->findOrFail($c)->needs_review);
    }

    private function books(): string
    {
        $this->artisan('owner:decision-files', ['--out' => $this->dir.'/owner'])->assertSuccessful();

        return $this->dir.'/owner/books.csv';
    }

    private function sign(string $csv, string $title, array $set): void
    {
        $rows = DecisionFiles::readCsv($csv);
        foreach ($rows as &$r) {
            if ($r['source_title'] === $title) {
                $r = array_merge($r, $set);
            }
        }
        unset($r);
        DecisionFiles::writeCsv($csv, $rows);
    }

    public function test_owner_book_decisions_are_generated_empty_and_applied_only_when_signed(): void
    {
        $id = $this->insertArchive(['source_slug' => 'a', 'source_title' => 'The Boston Cooking-School Cook Book']);
        $this->insertArchive(['source_slug' => 'b', 'source_title' => 'The Jewish Manual']);
        $csv = $this->books();
        $rows = DecisionFiles::readCsv($csv);
        $this->assertCount(2, $rows);
        foreach ($rows as $r) {
            $this->assertSame(['', '', ''], [$r['DECISION'], $r['DECIDED_BY'], $r['DECIDED_AT']], 'nothing is decided in a generated file');
        }
        $boston = collect($rows)->firstWhere('source_title', 'The Boston Cooking-School Cook Book');
        $this->assertSame(['1857–1915', '1915', '1'], [$boston['author_life'], $boston['author_death_year'], $boston['records_in_catalog']]);

        $db = DB::connection()->getDatabaseName();
        $this->artisan('owner:apply-decisions', ['--books' => $csv, '--execute' => true, '--database' => $db])->assertSuccessful();
        $this->assertSame(0, BibliographicSource::query()->count(), 'an unsigned file applies nothing');

        $this->sign($csv, 'The Boston Cooking-School Cook Book', ['DECISION' => 'cleared', 'DECIDED_BY' => '<your name>', 'DECIDED_AT' => '2026-12-23']);
        $this->artisan('owner:apply-decisions', ['--books' => $csv, '--execute' => true, '--database' => $db])->assertFailed();
        $this->sign($csv, 'The Boston Cooking-School Cook Book', ['DECIDED_BY' => 'Test Owner', 'DECIDED_AT' => '2999-01-01']);
        $this->artisan('owner:apply-decisions', ['--books' => $csv, '--execute' => true, '--database' => $db])->assertFailed();
        $this->sign($csv, 'The Boston Cooking-School Cook Book', ['DECIDED_AT' => '2026-12-23']);
        $this->artisan('owner:apply-decisions', ['--books' => $csv, '--execute' => true])->assertFailed(); // no --database confirmation

        $this->artisan('owner:apply-decisions', ['--books' => $csv, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, BibliographicSource::query()->count(), 'dry run rolled back');

        $this->artisan('owner:apply-decisions', ['--books' => $csv, '--execute' => true, '--database' => $db])->assertSuccessful();
        $source = BibliographicSource::query()->sole();
        $this->assertSame(['archive_print_text_only', 'Test Owner'], [$source->component_profile, $source->component_profile_decided_by]);
        $this->assertSame([1861, true], [$source->edition_year, $source->edition_year_verified], 'the signed edition year is verified by the owner');
        $this->assertSame($source->id, (int) ArchiveRecipe::query()->findOrFail($id)->bibliographic_source_id);
        $this->assertSame('archive_print_text_only', ComponentProfiles::profileOf($source->slug));
        $this->assertSame([], PublicationGate::rightsProblems($source->id), 'every component cleared in US and EU by the person');
        $this->assertSame(8, RightsAssessment::query()->where('decided_by_type', 'person')->where('decided_by', 'Test Owner')->where('status', 'cleared')->count());
        $this->assertNull(ArchiveRecipe::query()->where('source_title', 'The Jewish Manual')->value('bibliographic_source_id'), 'the unsigned book is untouched');
        $this->assertSame(0, DB::table('publication_permissions')->where('status', 'granted')->count(), 'nothing is granted or published');
        $this->assertSame('published', ArchiveRecipe::query()->findOrFail($id)->status); // fixture status, unchanged

        // Applying again adds nothing.
        $this->artisan('owner:apply-decisions', ['--books' => $csv, '--execute' => true, '--database' => $db])->assertSuccessful();
        $this->assertSame(8, RightsAssessment::query()->where('decided_by_type', 'person')->count());

        // A changed number of records refuses the file.
        $this->insertArchive(['source_slug' => 'c', 'source_title' => 'The Boston Cooking-School Cook Book']);
        $this->artisan('owner:apply-decisions', ['--books' => $csv, '--execute' => true, '--database' => $db])->assertFailed();
    }

    public function test_the_demo_list_is_pinned_only_when_the_owner_approved_it(): void
    {
        $this->insertArchive(['source_slug' => 'demo-one']);
        $proposal = ['format' => DemoBlocklist::FORMAT, 'decision_ref' => 'test', 'entries' => [[
            'collection_hex' => bin2hex('victorian-britain'), 'source_slug_hex' => bin2hex('demo-one'),
            'record_sha256' => hash('sha256', 'victorian-britaindemo-one'), 'label' => 'victorian-britain/demo-one',
        ]]];
        file_put_contents($p = $this->dir.'/proposal.json', json_encode($proposal));
        $this->artisan('owner:decision-files', ['--out' => $this->dir.'/owner', '--demo-proposal' => $p])->assertSuccessful();
        $demo = $this->dir.'/owner/demo_blocklist.json';
        $this->assertSame(['', ''], [json_decode(file_get_contents($demo), true)['approved_by'], json_decode(file_get_contents($demo), true)['approved_at']]);

        $cfg = $this->dir.'/macfood.php';
        file_put_contents($cfg, "<?php\nreturn ['publication' => [\n    'demo_blocklist' => [\n        'path' => 'x',\n        'sha256' => null,\n        'expected_entries' => 1,\n    ],\n]];\n");
        config()->set('macfood.publication.demo_blocklist', ['path' => $this->dir.'/approved/blocklist.json', 'sha256' => null, 'expected_entries' => 1]);
        $db = DB::connection()->getDatabaseName();
        $args = ['--demo' => $demo, '--execute' => true, '--database' => $db, '--config-path' => $cfg];

        $this->artisan('owner:apply-decisions', $args)->assertFailed(); // not approved
        $this->assertFileDoesNotExist($this->dir.'/approved/blocklist.json');

        $data = json_decode(file_get_contents($demo), true);
        $data['approved_by'] = 'Test Owner';
        $data['approved_at'] = '2026-12-23';
        file_put_contents($demo, json_encode($data));
        $this->artisan('owner:apply-decisions', $args)->assertSuccessful();
        $sha = hash_file('sha256', $demo);
        $this->assertSame($sha, hash_file('sha256', $this->dir.'/approved/blocklist.json'));
        $this->assertStringContainsString("'sha256' => '{$sha}'", (string) file_get_contents($cfg));

        // An entry that is not a record of the database refuses the list.
        $data['entries'][0]['source_slug_hex'] = bin2hex('no-such-record');
        file_put_contents($demo, json_encode($data));
        $this->artisan('owner:apply-decisions', $args)->assertFailed();
    }
}
