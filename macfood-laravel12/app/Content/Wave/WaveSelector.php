<?php

namespace App\Content\Wave;

use App\Content\Registry\DemoKeys;
use App\Models\ArchiveRecipe;
use App\Models\ContentCluster;
use App\Models\ContentRegistryEntry as E;
use App\Models\PublicationPermission;
use App\Support\Archive\CatalogRecord;
use App\Support\Publication\PublicationGate;

/**
 * The first public wave: the best materials that passed every technical stage
 * (registry, pipeline, full cycle) and whose only remaining gate reasons are
 * decisions that a person must take. Reads only; it decides nothing.
 *
 * Technical requirements (all must hold):
 *  - archive record, registry PROCESSED, cycle complete with a checked page;
 *  - rights group in content_pipeline.wave.rights_groups (1: archive category A,
 *    4: Project Gutenberg books; US/EU basis documented, not decided);
 *  - full text, review closed, not excluded, not a duplicate, integrity "ok";
 *  - not a demonstration record (registry REJECTED demo_record:DEC-02);
 *  - quality grade at least content_pipeline.wave.min_quality_grade, fact
 *    check passed, SEO title and description in range;
 *  - title not shared with another material, unless the record carries a
 *    title_suffix (book and year) that makes its public title unique.
 *
 * The gate is asked for each candidate; the wave may only contain records
 * whose remaining reasons are all in HUMAN_DECISIONS.
 */
final class WaveSelector
{
    /** Gate reasons that only a person can lift (never lifted here). */
    public const HUMAN_DECISIONS = [
        'demo_blocklist_unavailable',     // owner approves the demo list and pins its SHA-256
        'editorial_status_not_published', // editor publishes (editorial:publish / publication:apply-wave)
        'permission_missing', 'permission_not_requested', 'permission_pending',
        'source_missing',                 // bibliographic source linked (attribution:backfill)
        'component_profile_unknown',      // owner assigns the source a component profile
        'rights_components_missing',
    ];

    /** Prefixes of gate reasons that only a person can lift. */
    public const HUMAN_PREFIXES = ['rights_not_cleared:', 'required_component_missing:'];

    public function __construct(private readonly PublicationGate $gate, private ?DemoKeys $demo = null) {}

    /**
     * The 196 demonstration records (DEC-02), checked here on their own and
     * not only through the registry label: a registry built without the key
     * list must not let a demonstration record into a wave.
     */
    public function demoKeys(): DemoKeys
    {
        $dk = (array) config('content_pipeline.engine.demo_keys');

        return $this->demo ??= DemoKeys::load($dk['path'] ?? null, $dk['sha256'] ?? null, (int) ($dk['expected'] ?? 196));
    }

    private const GRADES = ['A' => 4, 'B' => 3, 'C' => 2, 'D' => 1];

    public static function minGrade(): string
    {
        $g = (string) config('content_pipeline.wave.min_quality_grade', 'A');

        return isset(self::GRADES[$g]) ? $g : 'A';
    }

    public static function gradeAllowed(?string $grade): bool
    {
        return $grade !== null && isset(self::GRADES[$grade]) && self::GRADES[$grade] >= self::GRADES[self::minGrade()];
    }

    /** @return list<int> */
    public static function rightsGroups(): array
    {
        return array_values(array_map('intval', (array) config('content_pipeline.wave.rights_groups', [1])));
    }

    /** @return array{items: list<array>, considered: int, refused: array<string, int>} */
    public function select(int $size, int $perCluster = 0): array
    {
        $scores = ContentCluster::query()->pluck('opportunity_score', 'cluster_key')->all();
        $refused = [];
        $pool = [];
        $considered = 0;
        $refuse = function (string $why) use (&$refused) {
            $refused[$why] = ($refused[$why] ?? 0) + 1;
        };

        // Fail closed: without the demonstration key list no record is chosen.
        $demo = $this->demoKeys();
        if ($demo->unavailable !== null) {
            return ['items' => [], 'considered' => 0, 'refused' => ['demo_keys_unavailable: '.$demo->unavailable => 1]];
        }

        $q = E::query()->where('source_type', E::ARCHIVE)->where('status', E::PROCESSED)->orderBy('id');
        foreach ($q->cursor() as $e) {
            $considered++;
            if (! $e->cycle_complete || $e->cycle_result !== 'edition_drafted') {
                $refuse('cycle_not_complete_with_page');

                continue;
            }
            if (! self::gradeAllowed($e->quality['grade'] ?? null)) {
                $refuse('quality_below_'.self::minGrade());

                continue;
            }
            $p = $e->analysis['proposal'] ?? null;
            if (! ($p['fact_check']['text_passed'] ?? false)) {
                $refuse('fact_check_not_passed');

                continue;
            }
            if (! ($p['seo']['title_ok'] ?? false) || ! ($p['seo']['description_ok'] ?? false)) {
                $refuse('seo_length_out_of_range');

                continue;
            }
            $r = ArchiveRecipe::query()->find($e->archive_recipe_id);
            if (! empty($e->duplicate['duplicate_of']) || (! empty($e->duplicate['title_shared_with']) && ! $r?->title_suffix)) {
                $refuse('duplicate_or_shared_title');

                continue;
            }
            $problem = match (true) {
                $r === null => 'record_missing',
                $demo->matches((string) $r->collection, (string) $r->source_slug, (string) $r->record_sha256) => 'demo_record:DEC-02',
                ! in_array((int) $r->rights_group, self::rightsGroups(), true) => 'rights_group_not_allowed',
                $r->content_policy !== CatalogRecord::FULL_TEXT => 'not_full_text',
                (bool) $r->needs_review => 'needs_review_open',
                $r->exclusion_reason !== null || $r->duplicate_of_id !== null => 'excluded_or_duplicate',
                $r->integrity_status !== 'ok' => 'integrity_not_ok',
                $r->record_sha256 !== $e->checksum => 'source_changed_since_registry',
                default => null,
            };
            if ($problem !== null) {
                $refuse($problem);

                continue;
            }
            $reasons = $this->gate->evaluate($r, PublicationPermission::SCOPE_WEB_PAGE)->reasons;
            $technical = array_values(array_filter($reasons, fn ($x) => ! self::isHumanDecision($x)));
            if ($technical !== []) {
                $refuse('gate:'.$technical[0]);

                continue;
            }
            $pool[] = [
                'archive_recipe_id' => $r->id,
                'record_sha256' => $r->record_sha256,
                'title' => $r->publicTitle(),
                'origin_type' => $r->origin_type,
                'collection' => $e->collection,
                'origin' => $e->origin,
                'cluster_key' => $e->cluster_key,
                'quality' => (int) ($e->quality['score'] ?? 0),
                'opportunity' => (float) ($scores[$e->cluster_key] ?? 0),
                'edition_id' => $e->recipe_edition_id,
                'page_sha256' => $e->page_sha256,
                'seo_title' => $r->publicTitle((string) $p['title']),
                'meta_description' => $p['meta_description'],
                'remaining_human_decisions' => $reasons,
            ];
        }

        // Best first: cluster opportunity, then quality, then id; spread over
        // clusters (round robin) so one topic cannot fill the wave.
        usort($pool, fn ($a, $b) => [$b['opportunity'], $b['quality'], $a['archive_recipe_id']] <=> [$a['opportunity'], $a['quality'], $b['archive_recipe_id']]);
        $byCluster = [];
        foreach ($pool as $it) {
            $byCluster[$it['cluster_key'] ?? 'other'][] = $it;
        }
        $items = [];
        while (count($items) < $size && $byCluster !== []) {
            foreach (array_keys($byCluster) as $k) {
                $taken = count(array_filter($items, fn ($i) => ($i['cluster_key'] ?? 'other') === $k));
                if ($byCluster[$k] === [] || ($perCluster > 0 && $taken >= $perCluster)) {
                    unset($byCluster[$k]);

                    continue;
                }
                $items[] = array_shift($byCluster[$k]);
                if (count($items) >= $size) {
                    break;
                }
            }
        }
        usort($items, fn ($a, $b) => $a['archive_recipe_id'] <=> $b['archive_recipe_id']);

        return ['items' => $items, 'considered' => $considered, 'eligible' => count($pool), 'refused' => $refused];
    }

    public static function isHumanDecision(string $reason): bool
    {
        if (in_array($reason, self::HUMAN_DECISIONS, true)) {
            return true;
        }
        foreach (self::HUMAN_PREFIXES as $p) {
            if (str_starts_with($reason, $p)) {
                return true;
            }
        }

        return false;
    }

    /** Canonical manifest and its SHA-256 (the apply step must quote it). */
    public static function manifest(array $selection, array $meta): array
    {
        $doc = ['format' => 'macfood-publication-wave/v1'] + $meta + [
            'count' => count($selection['items']),
            'items' => array_map(fn ($i) => [
                'archive_recipe_id' => $i['archive_recipe_id'], 'record_sha256' => $i['record_sha256'], 'title' => $i['title'],
                'collection' => $i['collection'], 'origin' => $i['origin'], 'cluster_key' => $i['cluster_key'],
                'quality' => $i['quality'], 'edition_id' => $i['edition_id'], 'page_sha256' => $i['page_sha256'],
                'remaining_human_decisions' => $i['remaining_human_decisions'],
            ], $selection['items']),
        ];
        $json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";

        return ['json' => $json, 'sha256' => hash('sha256', $json)];
    }
}
