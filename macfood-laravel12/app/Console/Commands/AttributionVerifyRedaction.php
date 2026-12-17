<?php

namespace App\Console\Commands;

use App\Support\Attribution\EvidenceRedaction;
use Illuminate\Console\Command;
use Throwable;

/**
 * Read-only check of the redacted archive.org evidence (rule r1).
 *
 * Without originals it checks the redacted copies, the pinned manifests and
 * the proposals file, and reports every original as "not_available" with a
 * separate exit code: an original that was not checked is never reported as
 * verified. With --originals=<dir> it reproduces each copy from its original.
 *
 * Exit codes: 0 all copies valid and all originals verified; 1 a copy, a
 * manifest or an original fails; 2 copies valid but originals not available.
 */
class AttributionVerifyRedaction extends Command
{
    public const NOT_VERIFIED = 2;

    protected $signature = 'attribution:verify-redaction
        {--originals= : Directory with the original archive.org files (kept outside Git)}
        {--file= : Proposals file (default: database/data/attribution_v3_proposals.json)}';

    protected $description = 'Check the redacted archive.org evidence copies and, with --originals, reproduce them from the originals (read only)';

    public function handle(): int
    {
        $file = $this->option('file') ?: database_path('data/attribution_v3_proposals.json');
        $doc = json_decode((string) @file_get_contents($file), true);
        if (! is_array($doc) || ! isset($doc['sources'], $doc['evidence_dir'])) {
            $this->error("Not a proposals file: {$file}");

            return self::FAILURE;
        }
        $dir = dirname($file).'/'.$doc['evidence_dir'];
        $originalsDir = $this->option('originals');
        if ($originalsDir !== null && ! is_dir($originalsDir)) {
            $this->error("Not a directory: {$originalsDir}");

            return self::FAILURE;
        }

        try {
            $entries = EvidenceRedaction::loadPinnedManifests($dir);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($entries === []) {
            $this->error('No pinned redaction manifest in '.$doc['evidence_dir']);

            return self::FAILURE;
        }

        $recorded = [];
        foreach ($doc['sources'] as $source) {
            foreach ($source['evidence'] as $ev) {
                $recorded[$ev['file']] = $ev['sha256'];
            }
        }

        $rows = [];
        $failed = 0;
        $counts = [EvidenceRedaction::VERIFIED => 0, EvidenceRedaction::MISMATCH => 0, EvidenceRedaction::NOT_AVAILABLE => 0];
        foreach ($entries as $original => $entry) {
            $copy = 'valid';
            try {
                EvidenceRedaction::checkCopy($dir, $entry);
                if (($recorded[$original] ?? null) !== $entry['original_sha256']) {
                    throw new \RuntimeException("Redaction manifest and proposals differ: {$original}");
                }
            } catch (Throwable $e) {
                $copy = 'FAIL';
                $failed++;
                $this->error($e->getMessage());
            }
            $status = $originalsDir === null
                ? EvidenceRedaction::NOT_AVAILABLE
                : EvidenceRedaction::originalStatus(rtrim($originalsDir, '/').'/'.$original, $entry, $dir);
            $counts[$status]++;
            $rows[] = [$entry['redacted_file'], $copy, $original, $status];
        }

        $this->table(['Redacted copy', 'Copy', 'Original', 'Original status'], $rows);
        $this->line(sprintf('Copies: %d, failed: %d. Originals: %d verified, %d mismatch, %d not_available.',
            count($rows), $failed, $counts['verified'], $counts['mismatch'], $counts['not_available']));

        if ($failed > 0 || $counts['mismatch'] > 0) {
            $this->error('FAIL: redacted evidence does not match.');

            return self::FAILURE;
        }
        if ($counts['not_available'] > 0) {
            $this->warn("NOT VERIFIED: originals not available ({$counts['not_available']} of ".count($rows).').');

            return self::NOT_VERIFIED;
        }
        $this->info('All '.count($rows).' originals verified; every copy reproduced byte for byte by rule r1.');

        return self::SUCCESS;
    }
}
