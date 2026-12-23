<?php

namespace App\Content\Registry;

use App\Content\Analysis\FieldStatus;
use App\Content\Analysis\NearDuplicateIndex;
use App\Content\Analysis\QualityAnalyzer;
use App\Content\Analysis\TopicClassifier;
use App\Content\Pipeline\BriefBuilder;
use App\Content\Pipeline\Checks\FactCheck;
use App\Content\Pipeline\Generation\MockTextGenerator;
use App\Content\Registry\Sources\Source;
use App\Models\ContentPipelineItem;
use App\Models\ContentRegistryEntry as E;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use App\Models\RecipeEdition;
use App\Seo\Audit\TextNormalizer;
use App\Support\Publication\PublicationGate;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Builds the content registry: one row per material of every source, with
 * its source id, origin, checksum, status and the reason for it.
 *
 * Pass 1 (per material, streamed, resumable): normalisation and source check,
 * provenance and rights, structure and quality, what the source states
 * (STATED / UNRESOLVED / NOT_PROVIDED / NOT_VERIFIED), topic, the content
 * brief, a MOCK editorial proposal (AI_PROPOSAL, never stored as an
 * edition) with its fact check against the source, SEO lengths, and what the
 * publication gate answers. A material whose checksum and rule version are
 * unchanged is not analysed again, so a cut-off build continues where it
 * stopped and a repeat build only does the changed materials.
 *
 * Pass 2 (whole corpus): exact and near duplicates across all sources, the
 * pipeline's results (drafts → PROCESSED, refusals → NEEDS_REVIEW), shared
 * titles, and the final status.
 *
 * Reads sources only. Writes only content_registry.
 */
final class RegistryBuilder
{
    /** Canonical order when two materials match: the archive first. */
    private const SOURCE_RANK = [E::ARCHIVE => 0, E::GUTENBERG => 1, E::LEGACY => 2];

    /** Which of two matching materials is kept as the original: the more usable one. */
    private const USABILITY = [E::PROCESSED => 0, E::READY => 1, E::NEEDS_REVIEW => 2, E::RIGHTS_UNRESOLVED => 3, E::DATA_INCOMPLETE => 4, E::DUPLICATE => 5, E::REJECTED => 6];

    private BriefBuilder $briefs;

    private MockTextGenerator $mock;

    private FactCheck $facts;

    private FieldStatus $fields;

    private QualityAnalyzer $quality;

    private TopicClassifier $topics;

    private NearDuplicateIndex $index;

    public function __construct(private readonly array $cfg, private readonly PublicationGate $gate)
    {
        $this->briefs = new BriefBuilder;
        $this->mock = new MockTextGenerator;
        $this->facts = new FactCheck;
        $this->fields = new FieldStatus;
        $this->quality = new QualityAnalyzer;
        $this->topics = new TopicClassifier;
        $nd = $cfg['engine']['near_duplicate'];
        $this->index = new NearDuplicateIndex($nd['hashes'], $nd['bands']);
    }

    /** Rules, classifier and demo list: a change of any one analyses everything again. */
    public function version(?DemoKeys $demo = null): string
    {
        return $this->cfg['engine']['algorithm_version'].'/'.TopicClassifier::VERSION.'/demo-'.substr((string) $demo?->sha256, 0, 8);
    }

    /**
     * @param  list<Source>  $sources
     * @return array{sources: array, analysed: int, skipped_unchanged: int, errors: int, seconds: float}
     */
    public function analyse(array $sources, ?callable $progress = null, ?float $maxSeconds = null, ?DemoKeys $demo = null): array
    {
        $t0 = microtime(true);
        $version = $this->version($demo);
        $out = ['sources' => [], 'analysed' => 0, 'skipped_unchanged' => 0, 'errors' => 0, 'stopped_by' => null,
            'demo_keys' => $demo === null ? 'not used' : ($demo->unavailable ?? 'available: '.$demo->count().' keys')];
        $batch = [];
        $size = (int) $this->cfg['engine']['batch_size'];

        foreach ($sources as $source) {
            $type = $source->type();
            if ($why = $source->unavailable()) {
                $out['sources'][$type] = ['available' => false, 'reason' => $why, 'read' => 0];

                continue;
            }
            $known = [];
            foreach (E::query()->where('source_type', $type)->whereNotNull('analysed_at')->toBase()->get(['source_key', 'checksum', 'algorithm_version']) as $k) {
                $known[$k->source_key] = $k->checksum.'|'.$k->algorithm_version;
            }
            $read = 0;
            foreach ($source->items() as $item) {
                $read++;
                if (($known[$item->sourceKey] ?? null) === $item->checksum.'|'.$version) {
                    $out['skipped_unchanged']++;

                    continue;
                }
                $batch[] = $this->row($item, $version, $out);
                $out['analysed']++;
                if (count($batch) >= $size) {
                    $this->flush($batch);
                    $batch = [];
                }
                if ($progress) {
                    $progress($type, $read);
                }
                if ($maxSeconds !== null && microtime(true) - $t0 >= $maxSeconds) {
                    $out['stopped_by'] = 'max_seconds';
                    break 2;
                }
            }
            $out['sources'][$type] = ['available' => true, 'read' => $read];
        }
        $this->flush($batch);
        $out['seconds'] = round(microtime(true) - $t0, 2);

        return $out;
    }

    private function row(SourceItem $item, string $version, array &$out): array
    {
        $base = [
            'source_type' => $item->sourceType, 'source_key' => $item->sourceKey,
            'archive_recipe_id' => $item->archiveRecipeId, 'recipe_id' => $item->recipeId,
            'collection' => $item->collection, 'origin' => mb_substr((string) $item->origin, 0, 255),
            'origin_url' => $item->sourceUrl, 'checksum' => $item->checksum,
            'title' => mb_substr($item->title, 0, 255), 'algorithm_version' => $version,
            'base_status' => $item->baseStatus, 'base_reasons' => json_encode($item->reasons, JSON_UNESCAPED_UNICODE),
            'analysed_at' => now(), 'updated_at' => now(), 'created_at' => now(),
            // Re-analysed (new checksum or rules): the full cycle runs again.
            'cycle_complete' => false,
        ];
        try {
            return $base + $this->analyseItem($item);
        } catch (Throwable $e) {
            $out['errors']++;

            return $base + [
                'status' => $item->baseStatus, 'reasons' => json_encode($item->reasons),
                'text_sha256' => null, 'field_status' => null, 'quality' => null, 'classification' => null,
                'duplicate' => null, 'analysis' => null, 'cluster_key' => null, 'minhash' => null,
                'last_error' => class_basename($e).': '.mb_substr($e->getMessage(), 0, 500),
                'analysed_at' => null, // analysed again on the next build
            ];
        }
    }

    private function analyseItem(SourceItem $item): array
    {
        $ing = $item->ingredients;
        $steps = $item->steps;
        $stages = [];

        // 1. Normalisation and source check.
        $normTitle = TextNormalizer::text($item->title);
        $normText = TextNormalizer::text(implode("\n", $ing))."\n".TextNormalizer::text(implode("\n", $steps));
        $textSha = trim($normText) === '' ? null : hash('sha256', $normText);
        $stages['1_normalise'] = ['title_key' => $normTitle, 'ingredients' => count($ing), 'steps' => count($steps), 'chars' => mb_strlen(implode('', $ing).implode('', $steps))];

        // 2. Provenance and rights.
        $record = $item->record();
        $src = $item->sourceType === E::ARCHIVE ? SourceFields::of($record) : ['year' => $item->extra['year'] ?? null, 'author' => $item->extra['author'] ?? null];
        $bibliography = [
            'title' => ['status' => trim((string) $item->origin) !== '' ? FieldStatus::STATED : FieldStatus::NOT_PROVIDED, 'value' => $item->origin, 'note' => 'as claimed by the source data'],
            'url' => ['status' => $item->sourceUrl ? FieldStatus::STATED : FieldStatus::NOT_PROVIDED, 'value' => $item->sourceUrl],
            'edition' => ['status' => $item->sourceType === E::ARCHIVE && $record->bibliographic_source_id ? FieldStatus::STATED : FieldStatus::NOT_VERIFIED, 'note' => 'no confirmed bibliographic record (bibliographic_sources)'],
            'year' => ['status' => trim((string) $src['year']) !== '' ? FieldStatus::NOT_VERIFIED : FieldStatus::NOT_PROVIDED, 'value' => $src['year']],
            'author' => ['status' => trim((string) $src['author']) !== '' ? FieldStatus::NOT_VERIFIED : FieldStatus::NOT_PROVIDED, 'value' => $src['author']],
        ];
        $stages['2_provenance'] = ['base_status' => $item->baseStatus, 'reasons' => $item->reasons, 'checksum' => $item->checksum] + array_filter(['lines' => $item->extra['lines'] ?? null, 'book_sha256' => $item->extra['book_sha256'] ?? null]);

        // 4. Structure and quality; what the source states.
        $fields = $this->fields->analyse($ing, $steps, $bibliography);
        $fields['title'] = ['status' => trim($item->title) !== '' ? FieldStatus::STATED : FieldStatus::NOT_PROVIDED];
        $fields['ingredients'] = ['status' => $ing ? FieldStatus::STATED : FieldStatus::NOT_PROVIDED, 'lines' => count($ing)];
        $fields['steps'] = ['status' => $steps ? FieldStatus::STATED : FieldStatus::NOT_PROVIDED, 'lines' => count($steps)];
        $quality = $this->quality->analyse($item->title, $ing, $steps, $fields, $item->reasons);
        $classification = $this->topics->classify($item->title, $ing, $steps);

        // 3. Near-duplicate signature (compared in pass 2).
        $sig = $ing || $steps ? NearDuplicateIndex::pack($this->index->signature(NearDuplicateIndex::shingles($ing, $steps))) : null;

        // 5–7. Brief, MOCK editorial proposal and its fact check — only where
        // there is a text to work from. Nothing here is stored as an edition.
        $proposal = null;
        if (count($ing) >= 2 && $steps !== []) {
            $brief = $this->briefs->build($record);
            $draft = $this->mock->write($brief);
            $review = $this->mock->review($brief, $draft);
            $fact = $this->facts->check($brief, $draft, $record, $review['unsupported'], $this->cfg['source']['rights_groups']);
            $rightsProblems = array_values(array_filter($fact['problems'], fn ($p) => str_starts_with($p, 'source_rights') || str_starts_with($p, 'provenance_') || str_starts_with($p, 'source_changed')));
            $textProblems = array_values(array_diff($fact['problems'], $rightsProblems));
            $tl = mb_strlen($draft->title);
            $dl = mb_strlen($draft->metaDescription);
            $seo = $this->cfg['seo'];
            $proposal = [
                'label' => FieldStatus::AI_PROPOSAL, 'generator' => 'mock', 'verified' => 'mock only (deterministic tidy, not a language model)',
                'title' => $draft->title, 'meta_description' => $draft->metaDescription,
                'keywords' => $brief->keywords, 'forbidden_facts' => $brief->forbidden,
                'fact_check' => ['text_passed' => $textProblems === [], 'text_problems' => $textProblems, 'rights_problems' => $rightsProblems, 'step_coverage' => $fact['step_coverage']],
                'seo' => [
                    'title_length' => $tl, 'title_ok' => $tl >= $seo['title_length']['min'] && $tl <= $seo['title_length']['max'],
                    'description_length' => $dl, 'description_ok' => $dl >= $seo['description_length']['min'] && $dl <= $seo['description_length']['max'],
                    'primary_keyword' => $brief->keywords[0] ?? $normTitle,
                ],
            ];
            $stages['5_brief'] = ['keywords' => count($brief->keywords), 'forbidden' => count($brief->forbidden)];
            $stages['7_fact_check'] = $proposal['fact_check'];
        }

        // 8. The publication gate's answer (asked, never changed).
        $gate = match ($item->sourceType) {
            E::ARCHIVE => $this->gate->evaluate($record, PublicationPermission::SCOPE_WEB_PAGE)->reasons,
            E::LEGACY => $this->gate->evaluate(Recipe::query()->findOrFail($item->recipeId), PublicationPermission::SCOPE_WEB_PAGE)->reasons,
            default => ['not_in_catalogue:import_R6_not_permitted'],
        };
        $stages['8_gate'] = ['visible' => $gate === [], 'reasons' => $gate];

        return [
            'status' => $item->baseStatus,
            'reasons' => json_encode($item->reasons, JSON_UNESCAPED_UNICODE),
            'text_sha256' => $textSha,
            'field_status' => json_encode($fields, JSON_UNESCAPED_UNICODE),
            'quality' => json_encode($quality, JSON_UNESCAPED_UNICODE),
            'classification' => json_encode($classification, JSON_UNESCAPED_UNICODE),
            'duplicate' => null,
            'analysis' => json_encode(['stages' => $stages, 'proposal' => $proposal], JSON_UNESCAPED_UNICODE),
            'minhash' => $sig,
            'cluster_key' => TopicClassifier::clusterKey($classification),
            'last_error' => null,
        ];
    }

    private function flush(array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $columns = array_keys($rows[0]);
        $update = array_values(array_diff($columns, ['source_type', 'source_key', 'created_at']));
        // Pass 2 owns these; a re-analysed row starts again from its base status.
        E::query()->upsert(array_map(fn ($r) => $r + ['wave' => null], $rows), ['source_type', 'source_key'], array_merge($update, ['wave']));
    }

    /**
     * Pass 2: duplicates across all sources and the final status.
     *
     * @return array{exact_groups: int, near_pairs: int, by_status: array, cross_source: array, seconds: float}
     */
    public function resolve(): array
    {
        $t0 = microtime(true);
        $nd = $this->cfg['engine']['near_duplicate'];
        $index = new NearDuplicateIndex($nd['hashes'], $nd['bands']);

        // Canonical order: archive (by id), Gutenberg, legacy.
        $rows = [];
        E::query()->toBase()->select(['id', 'source_type', 'source_key', 'archive_recipe_id', 'text_sha256', 'title', 'base_status', 'base_reasons', 'minhash'])
            ->orderBy('id')->chunkById(5000, function ($chunk) use (&$rows) {
                foreach ($chunk as $r) {
                    $rows[] = [
                        'id' => (int) $r->id, 'type' => $r->source_type, 'key' => $r->source_key, 'archive_id' => $r->archive_recipe_id,
                        'text' => $r->text_sha256, 'title' => TextNormalizer::text((string) $r->title),
                        'base' => $r->base_status, 'base_reasons' => (array) json_decode((string) $r->base_reasons, true), 'minhash' => $r->minhash,
                    ];
                }
            });
        usort($rows, fn ($a, $b) => [self::SOURCE_RANK[$a['type']], ctype_digit($a['key']) ? (int) $a['key'] : $a['id']] <=> [self::SOURCE_RANK[$b['type']], ctype_digit($b['key']) ? (int) $b['key'] : $b['id']]);
        $byId = [];
        foreach ($rows as $i => $r) {
            $byId[$r['id']] = $i;
        }

        // Exact text duplicates.
        $firstText = [];
        $exact = [];
        foreach ($rows as $r) {
            if ($r['text'] === null) {
                continue;
            }
            if (isset($firstText[$r['text']])) {
                $exact[$r['id']] = $firstText[$r['text']];
            } else {
                $firstText[$r['text']] = $r['id'];
            }
        }

        // Near duplicates.
        foreach ($rows as $r) {
            if ($r['minhash'] !== null) {
                $index->add((string) $r['id'], NearDuplicateIndex::unpack($r['minhash']));
            }
        }
        $matches = $index->bestMatches((float) $nd['variant']);

        // Titles shared across sources. A Gutenberg candidate never gets a
        // page of its own when it was imported into the catalog (the catalog
        // record is the same recipe) or refused (rejected or a duplicate in
        // R4): such candidates are not counted.
        $titles = [];
        foreach ($rows as $r) {
            $imported = array_filter((array) $r['base_reasons'], fn ($x) => str_starts_with((string) $x, 'imported_into_catalog:')) !== [];
            $neverAPage = $r['type'] === 'gutenberg_candidate'
                && ($imported || in_array($r['base'], [E::REJECTED, E::DUPLICATE], true));
            if ($r['title'] !== '' && ! $neverAPage) {
                $titles[$r['title']] = ($titles[$r['title']] ?? 0) + 1;
            }
        }

        // Pipeline results.
        $editions = RecipeEdition::query()->select(['archive_recipe_id', 'id', 'status'])->orderBy('id')->get()->keyBy('archive_recipe_id');
        $refused = ContentPipelineItem::query()->where('status', ContentPipelineItem::STATUS_REJECTED)
            ->orderBy('id')->get(['archive_recipe_id', 'reasons', 'run_id'])->keyBy('archive_recipe_id');
        $lastRun = ContentPipelineItem::query()->selectRaw('archive_recipe_id, max(run_id) as run_id')->groupBy('archive_recipe_id')->pluck('run_id', 'archive_recipe_id');

        $updates = [];
        $cross = [];
        $nearPairs = 0;
        foreach ($rows as $r) {
            $id = $r['id'];
            $status = $r['base'];
            $reasons = $r['base_reasons'];
            $dup = null;
            $canonical = $exact[$id] ?? null;
            $match = $matches[(string) $id] ?? null;
            if ($match !== null) {
                $mi = $byId[(int) $match['key']];
                $earlier = $mi < $byId[$id];
                $dup = ['similar_to' => $rows[$mi]['type'].':'.$rows[$mi]['key'], 'similarity' => $match['similarity'], 'method' => 'minhash word 3-grams (lexical proxy)', 'earlier' => $earlier];
                if ($earlier && $match['similarity'] >= (float) $nd['duplicate']) {
                    $canonical ??= $rows[$mi]['id'];
                    $nearPairs++;
                }
            }
            if ($canonical !== null) {
                $c = $rows[$byId[$canonical]];
                $dup = array_merge((array) $dup, ['duplicate_of' => $c['type'].':'.$c['key'], 'exact_text' => isset($exact[$id])]);
                if ($c['type'] !== $r['type']) {
                    $k = $r['type'].'→'.$c['type'];
                    $cross[$k] = ($cross[$k] ?? 0) + 1;
                }
            }
            if ($r['title'] !== '' && ($titles[$r['title']] ?? 0) > 1) {
                $dup = array_merge((array) $dup, ['title_shared_with' => $titles[$r['title']] - 1]);
            }

            $edition = $r['archive_id'] !== null ? ($editions[$r['archive_id']] ?? null) : null;
            if ($canonical !== null) {
                // Keep the more usable one: a READY record is not demoted
                // because the same text also exists without cleared rights.
                $c = $rows[$byId[$canonical]];
                $cBase = $c['archive_id'] !== null && isset($editions[$c['archive_id']]) ? E::PROCESSED : $c['base'];
                if (self::USABILITY[$cBase] > self::USABILITY[$status] || $cBase === E::REJECTED) {
                    $dup['kept_because'] = "this record is {$status}, the other is {$cBase}";
                    $canonical = null;
                }
            }
            if ($edition !== null && $status === E::REJECTED) {
                // A demonstration record drafted before the list was applied:
                // the draft stays a draft and is never publishable.
                $reasons = array_merge($reasons, ['draft_edition_exists:'.$edition->id.':'.$edition->status]);
            } elseif ($edition !== null) {
                $status = E::PROCESSED;
                $reasons = ['edition:'.$edition->id.':'.$edition->status, 'gate_still_refuses_until_approval_and_permission'];
            } elseif ($canonical !== null && in_array($status, [E::READY, E::NEEDS_REVIEW, E::RIGHTS_UNRESOLVED, E::DATA_INCOMPLETE], true)) {
                $reasons = array_merge([(isset($exact[$id]) ? 'exact_text_duplicate_of:' : 'near_duplicate_of:').$dup['duplicate_of'].(isset($exact[$id]) ? '' : ':'.($match['similarity'] ?? ''))], ['was:'.$status], $reasons);
                $status = E::DUPLICATE;
            } elseif ($status === E::READY && $r['archive_id'] !== null && isset($refused[$r['archive_id']])) {
                $status = E::NEEDS_REVIEW;
                $reasons = array_merge(array_map(fn ($x) => 'pipeline:'.$x, (array) $refused[$r['archive_id']]->reasons), ['run:'.$refused[$r['archive_id']]->run_id]);
            }
            $updates[] = [
                'id' => $id, 'status' => $status, 'reasons' => json_encode(array_values($reasons), JSON_UNESCAPED_UNICODE),
                'duplicate' => $dup === null ? null : json_encode($dup, JSON_UNESCAPED_UNICODE),
                'recipe_edition_id' => $edition?->id, 'last_run_id' => $r['archive_id'] !== null ? ($lastRun[$r['archive_id']] ?? null) : null,
                'processed_at' => $edition ? now() : null,
            ];
        }
        foreach (array_chunk($updates, 1000) as $chunk) {
            $this->applyUpdates($chunk);
        }

        $by = E::query()->selectRaw('source_type, status, count(*) n')->groupBy('source_type', 'status')->get()
            ->groupBy('source_type')->map(fn ($g) => $g->pluck('n', 'status')->all())->all();

        return ['exact_duplicates' => count($exact), 'near_duplicates' => $nearPairs, 'cross_source' => $cross, 'by_status' => $by, 'seconds' => round(microtime(true) - $t0, 2)];
    }

    private function applyUpdates(array $rows): void
    {
        DB::transaction(function () use ($rows) {
            foreach ($rows as $r) {
                $id = $r['id'];
                unset($r['id']);
                E::query()->whereKey($id)->update($r + ['updated_at' => now()]);
            }
        });
    }
}
