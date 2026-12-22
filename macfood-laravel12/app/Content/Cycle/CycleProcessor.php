<?php

namespace App\Content\Cycle;

use App\Content\Pipeline\BriefBuilder;
use App\Content\Pipeline\Generation\MockTextGenerator;
use App\Content\Pipeline\PageBuilder;
use App\Content\Registry\SourceItem;
use App\Content\Registry\Sources\Source;
use App\Models\ArchiveRecipe;
use App\Models\ContentPipelineItem;
use App\Models\ContentRegistryEntry as E;
use App\Models\PublicationPermission;
use App\Seo\Audit\HtmlPage;
use App\Support\Publication\PublicationGate;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The full cycle of one registry material, after the registry (stages 1–8 as
 * analysis) and the content pipeline (draft editions):
 *
 *  - a material with a draft edition: its pipeline page is checked (file
 *    present, same SHA-256, E1: noindex, one title/description/H1);
 *  - any other material with a text: a draft page is prepared from the
 *    unchanged source text with a MOCK proposal (AI_PROPOSAL, noindex),
 *    checked by E1 and stored on the private disk; nothing is published,
 *    nothing becomes an edition, nothing in the source is changed;
 *  - a material that cannot go further (duplicate, rejected, no text, text
 *    fact check failed) stops with the stage and the concrete reason.
 *
 * Every material ends with cycle_complete = true and one cycle_result:
 * edition_drafted | page_prepared | stopped. Idempotent: a material already
 * complete for the same version and checksum is left alone.
 */
final class CycleProcessor
{
    public const VERSION = 'cycle-1';

    private BriefBuilder $briefs;

    private MockTextGenerator $mock;

    private PageBuilder $pages;

    /** @param array<string, Source> $sources by source type */
    public function __construct(private readonly array $sources, private readonly PublicationGate $gate)
    {
        $this->briefs = new BriefBuilder;
        $this->mock = new MockTextGenerator;
        $this->pages = new PageBuilder;
    }

    /** @return array{done: int, skipped: int, errors: int, by_result: array<string, int>} */
    public function process(iterable $entries): array
    {
        $out = ['done' => 0, 'skipped' => 0, 'errors' => 0, 'by_result' => []];
        foreach ($entries as $e) {
            if ($e->cycle_complete && $e->cycle_version === self::VERSION && ($e->cycle['checksum'] ?? null) === $e->checksum) {
                $out['skipped']++;

                continue;
            }
            try {
                $r = $this->one($e);
                $e->forceFill($r + ['cycle_complete' => true, 'cycle_version' => self::VERSION, 'cycle_error' => null, 'cycled_at' => now()])->save();
                $out['done']++;
                $out['by_result'][$r['cycle_result']] = ($out['by_result'][$r['cycle_result']] ?? 0) + 1;
            } catch (Throwable $t) {
                $e->forceFill(['cycle_complete' => false, 'cycle_attempts' => $e->cycle_attempts + 1,
                    'cycle_error' => class_basename($t).': '.mb_substr($t->getMessage(), 0, 500)])->save();
                $out['errors']++;
            }
        }

        return $out;
    }

    private function one(E $e): array
    {
        $base = ['checksum' => $e->checksum, 'status_at_cycle' => $e->status];
        $stop = fn (string $stage, string $reason) => [
            'cycle_result' => 'stopped', 'cycle_stage' => $stage, 'cycle_stop_reason' => mb_substr($reason, 0, 255),
            'page_path' => null, 'page_sha256' => null, 'cycle' => $base,
        ];

        if ($e->last_error !== null || $e->analysed_at === null) {
            return $stop('1_normalise', 'registry_analysis_error');
        }
        if ($e->status === E::DUPLICATE) {
            return $stop('3_duplicates', (string) ($e->reasons[0] ?? 'duplicate'));
        }
        if ($e->status === E::REJECTED) {
            return $stop('2_provenance', (string) ($e->reasons[0] ?? 'rejected'));
        }

        // A record kept as metadata only has no full text to prepare a page
        // from, whatever its fields contain.
        foreach ((array) $e->base_reasons as $reason) {
            if (str_starts_with((string) $reason, 'metadata_only')) {
                return $stop('4_structure', 'no_full_text:metadata_only');
            }
        }

        // A draft edition from the content pipeline: check its page.
        if ($e->recipe_edition_id !== null) {
            $item = ContentPipelineItem::query()->where('recipe_edition_id', $e->recipe_edition_id)->orderByDesc('id')->first();
            $html = $item?->page_path ? Storage::disk('local')->get($item->page_path) : null;
            if ($item === null) {
                // An edition made outside the pipeline (by an editor): its
                // page is prepared below from the source like any other.
                $base['edition_id'] = $e->recipe_edition_id;
                $base['edition_origin'] = 'outside_pipeline';
            } elseif ($html === null) {
                return $stop('6_page', 'edition_page_missing');
            } elseif (hash('sha256', $html) !== $item->page_sha256) {
                return $stop('6_page', 'edition_page_changed');
            }
            if ($item !== null && ($problem = self::pageProblem($html)) !== null) {
                return $stop('6_page', $problem);
            }

            if ($item !== null) {
                return ['cycle_result' => 'edition_drafted', 'cycle_stage' => '8_handover', 'cycle_stop_reason' => null,
                    'page_path' => $item->page_path, 'page_sha256' => $item->page_sha256,
                    'cycle' => $base + ['edition_id' => $e->recipe_edition_id, 'run_id' => $item->run_id, 'gate' => $this->gateReasons($e)]];
            }
        }

        $proposal = $e->analysis['proposal'] ?? null;
        if ($proposal === null) {
            return $stop('4_structure', 'too_few_ingredients_or_steps');
        }
        if (! ($proposal['fact_check']['text_passed'] ?? false)) {
            return $stop('7_fact_check', (string) ($proposal['fact_check']['text_problems'][0] ?? 'fact_check_failed'));
        }

        // 6. Prepare the draft page from the unchanged source text.
        $item = $this->sourceItem($e);
        if ($item === null) {
            return $stop('1_normalise', 'source_record_not_found');
        }
        if ($item->checksum !== $e->checksum) {
            return $stop('1_normalise', 'source_changed_since_registry');
        }
        $record = $item->record();
        $brief = $this->briefs->build($record);
        $draft = $this->mock->write($brief);
        $page = $this->pages->build($record, $draft, null);
        if (($problem = self::pageProblem($page['html'])) !== null) {
            return $stop('6_page', $problem);
        }
        $path = sprintf('content-cycle/%s/%s/%s.html', $e->source_type, substr(hash('sha256', $e->source_key), 0, 2), preg_replace('/[^A-Za-z0-9_.-]/', '_', $e->source_key));
        Storage::disk('local')->put($path, $page['html']);

        return ['cycle_result' => 'page_prepared', 'cycle_stage' => '8_handover', 'cycle_stop_reason' => null,
            'page_path' => $path, 'page_sha256' => $page['sha256'],
            'cycle' => $base + ['bytes' => $page['bytes'], 'generator' => 'mock', 'label' => 'AI_PROPOSAL', 'gate' => $this->gateReasons($e)]];
    }

    /** E1 rules for a draft page: noindex, one title, one description, one H1. */
    public static function pageProblem(string $html): ?string
    {
        $p = HtmlPage::parse($html);

        return match (true) {
            ! $p->parsed => 'page_not_parsed',
            ! $p->isNoindex() => 'page_not_noindex',
            count($p->titles) !== 1 => 'page_title_count:'.count($p->titles),
            count($p->descriptions) !== 1 => 'page_description_count:'.count($p->descriptions),
            count($p->h1) !== 1 => 'page_h1_count:'.count($p->h1),
            default => null,
        };
    }

    /** @return list<string> the gate's current answer (asked, never changed) */
    private function gateReasons(E $e): array
    {
        if ($e->source_type === E::ARCHIVE && $e->archive_recipe_id) {
            $r = ArchiveRecipe::query()->find($e->archive_recipe_id);

            return $r ? $this->gate->evaluate($r, PublicationPermission::SCOPE_WEB_PAGE)->reasons : ['record_missing'];
        }

        return (array) ($e->analysis['stages']['8_gate']['reasons'] ?? []);
    }

    private function sourceItem(E $e): ?SourceItem
    {
        $source = $this->sources[$e->source_type] ?? null;

        return $source?->item($e->source_key);
    }
}
