<?php

namespace App\Support\Attribution;

use App\Models\BibliographicReview;
use App\Models\BibliographicSource;
use App\Models\EvidenceItem;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Loads the V3 attribution evidence (plan 2.5 step 4): stores each evidence
 * file as an evidence item with its SHA-256 and records the V3 findings as
 * proposals of the process "v3-attribution-check". Proposals are always
 * "unverified": no source gets a verified year from this.
 *
 * archive.org records that name archive.org staff are stored in Git only as
 * redacted copies (rule r1, EvidenceRedaction). For them the evidence item
 * points to the redacted copy and its SHA-256; the original is checked only
 * when it is on disk. A missing original is "not_available", never success.
 */
final class EvidenceProposals
{
    public function __construct(private readonly BibliographicReviewer $reviewer) {}

    /**
     * @return array<string, mixed> report
     */
    public function run(string $file, bool $dryRun, bool $requireOriginals = false): array
    {
        AttributionBackfill::assertTestDatabase();
        $doc = json_decode((string) @file_get_contents($file), true);
        if (! is_array($doc) || ! isset($doc['process'], $doc['sources'], $doc['evidence_dir'])) {
            throw new RuntimeException("Not a proposals file: {$file}");
        }
        $process = (string) $doc['process'];
        $dir = dirname($file).'/'.$doc['evidence_dir'];

        if (BibliographicReview::query()->where('reviewer', $process)->exists()) {
            throw new RuntimeException("Proposals of \"{$process}\" are already recorded.");
        }

        // Every file must be present and match its checksum before anything is written.
        $redactions = EvidenceRedaction::loadPinnedManifests($dir);
        $stored = [];
        $originals = [];
        foreach ($doc['sources'] as $entry) {
            foreach ($entry['evidence'] as $ev) {
                $path = $dir.'/'.$ev['file'];
                $redaction = $redactions[$ev['file']] ?? null;
                if ($redaction === null) {
                    if (! is_file($path) || hash_file('sha256', $path) !== $ev['sha256']) {
                        throw new RuntimeException("Evidence file missing or changed: {$ev['file']}");
                    }
                    $stored[$ev['file']] = [$ev['file'], $ev['sha256']];

                    continue;
                }
                if ($redaction['original_sha256'] !== $ev['sha256']) {
                    throw new RuntimeException("Redaction manifest and proposals differ: {$ev['file']}");
                }
                EvidenceRedaction::checkCopy($dir, $redaction);
                $status = EvidenceRedaction::originalStatus($path, $redaction, $dir);
                if ($status === EvidenceRedaction::MISMATCH) {
                    throw new RuntimeException("Evidence original does not match its redacted copy: {$ev['file']}");
                }
                if ($status === EvidenceRedaction::NOT_AVAILABLE && $requireOriginals) {
                    throw new RuntimeException("Evidence original not available (NOT VERIFIED): {$ev['file']}");
                }
                $originals[$ev['file']] = $status;
                $stored[$ev['file']] = [$redaction['redacted_file'], $redaction['redacted_sha256']];
            }
        }

        $report = ['process' => $process, 'dry_run' => $dryRun, 'sources' => [], 'missing_sources' => [], 'originals' => $originals];

        DB::beginTransaction();
        try {
            foreach ($doc['sources'] as $entry) {
                $source = BibliographicSource::query()->where('legacy_key', $entry['legacy_key'])->first();
                if ($source === null) {
                    $report['missing_sources'][] = $entry['legacy_key'];

                    continue;
                }

                $evidenceIds = [];
                foreach ($entry['evidence'] as $ev) {
                    $evidenceIds[$ev['claim']][] = EvidenceItem::create([
                        'subject_type' => 'bibliographic_source',
                        'subject_id' => $source->id,
                        'claim' => $ev['claim'],
                        'claimed_value' => $ev['claim'] === 'edition_year' ? ($entry['proposals']['edition_year'] ?? null) : ($entry['proposals']['author'] ?? null),
                        'kind' => $ev['kind'],
                        'url' => $ev['url'],
                        'stored_path' => $doc['evidence_dir'].'/'.$stored[$ev['file']][0],
                        'stored_sha256' => $stored[$ev['file']][1],
                        'excerpt' => $ev['note'] ?? null,
                        'retrieved_at' => $ev['retrieved_at'] ?? null,
                        'collected_by_type' => 'process',
                        'collected_by' => $process,
                    ])->id;
                }
                $all = array_merge(...array_values($evidenceIds));

                $recorded = [];
                $rationale = 'V3 check: '.$entry['rationale'].' V3 status: '.$entry['v3_edition_status'].'. Proposal only — not a decision.';
                $recorded[] = $this->reviewer->propose($source, 'edition_year', $entry['proposals']['edition_year'] ?? null, $rationale, $all, $process)->id;
                foreach (['title_full', 'publisher'] as $field) {
                    if (($entry['proposals'][$field] ?? null) !== null) {
                        $recorded[] = $this->reviewer->propose($source, $field, $entry['proposals'][$field], 'V3 check: catalogue record or title page. Proposal only — not a decision.', $all, $process)->id;
                    }
                }
                if (($entry['proposals']['author'] ?? null) !== null) {
                    $recorded[] = $this->reviewer->propose($source, 'author', $entry['proposals']['author'],
                        'V3 check: suggested attribution status "'.($entry['author_attribution_status_suggested'] ?? 'unknown').'". '.($entry['author_dates_source'] ?? '').' Proposal only — not a decision.',
                        $all, $process)->id;
                }

                $source->refresh();
                $report['sources'][] = [
                    'legacy_key' => $entry['legacy_key'],
                    'evidence_items' => count($all),
                    'proposals' => count($recorded),
                    'proposed_edition_year' => $entry['proposals']['edition_year'] ?? null,
                    'edition_year_status_after' => $source->edition_year_status,
                    'edition_year_verified_after' => $source->edition_year_verified,
                ];
            }

            $verified = BibliographicSource::query()->where('edition_year_verified', true)->count();
            if ($verified !== 0) {
                throw new RuntimeException("Proposals must not verify anything ({$verified} verified).");
            }
            $report['verified_after'] = $verified;

            $dryRun ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $report;
    }
}
