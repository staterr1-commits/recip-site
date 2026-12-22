<?php

namespace App\Content\Wave;

use App\Content\Registry\SourceFields;
use App\Models\ArchiveRecipe;
use App\Models\BibliographicSource;
use App\Models\RightsComponent;
use App\Support\Publication\ComponentProfiles;
use App\Support\Publication\PublicationGate;

/**
 * The rights dossier of every book of rights group 1: what the rights audit
 * states (never a decision), which evidence files exist, what is already
 * recorded in the database, and the exact decisions a person still has to
 * take (as commands with a placeholder for their name). Reads only.
 */
final class RightsDossier
{
    public const PROFILE = 'archive_print_text_only';

    /** @param array<int, true> $wave archive ids of the wave */
    public function build(array $wave = []): array
    {
        $books = [];
        ArchiveRecipe::query()->where('rights_group', 1)->orderBy('id')->chunkById(2000, function ($chunk) use (&$books, $wave) {
            foreach ($chunk as $r) {
                $src = SourceFields::of($r);
                $basis = SourceFields::rightsBasis($r);
                $key = $r->collection.'|'.$src['title'];
                $b = $books[$key] ??= ['legacy_key' => $key, 'collection' => $r->collection, 'book' => $src['title'], 'records' => 0, 'wave_records' => 0,
                    'years_claimed' => [], 'authors_claimed' => [], 'hosts' => [], 'basis_us' => [], 'basis_eu' => [], 'layers' => [], 'integrity_ok' => 0, 'linked_source_ids' => []];
                $b['records']++;
                $b['wave_records'] += isset($wave[$r->id]) ? 1 : 0;
                $b['integrity_ok'] += $r->integrity_status === 'ok' ? 1 : 0;
                foreach (['years_claimed' => $src['year'], 'authors_claimed' => $src['author'], 'hosts' => parse_url((string) $src['url'], PHP_URL_HOST),
                    'basis_us' => $basis['us'], 'basis_eu' => $basis['eu'], 'layers' => $basis['layer'], 'linked_source_ids' => $r->bibliographic_source_id] as $k => $v) {
                    if ($v !== null && $v !== '' && ! in_array($v, $b[$k], true)) {
                        $b[$k][] = $v;
                    }
                }
                $books[$key] = $b;
            }
        });

        $evidence = glob(database_path('data/attribution_evidence/*/*')) ?: [];
        $components = ComponentProfiles::components(self::PROFILE);
        foreach ($books as &$b) {
            $source = BibliographicSource::query()->where('legacy_key', $b['legacy_key'])->first();
            $b['bibliographic_source'] = $source ? ['id' => $source->id, 'slug' => $source->slug, 'profile' => ComponentProfiles::profileOf($source->slug)] : null;
            $b['evidence_files'] = array_values(array_map('basename', array_filter($evidence, function ($f) use ($b) {
                return str_contains(strtolower(basename($f)), strtolower((string) $b['collection']));
            })));
            $b['rights_problems_now'] = $source ? PublicationGate::rightsProblems($source->id) : ['source_missing:run attribution:backfill'];
            $b['recorded_components'] = $source ? RightsComponent::query()->where('source_id', $source->id)->pluck('present', 'component')->all() : [];
            $slug = $source?->slug ?? '<slug after attribution:backfill>';
            $b['decisions_needed'] = [];
            if (($b['bibliographic_source']['profile'] ?? null) === null) {
                $b['decisions_needed'][] = "assign profile: config/macfood.php publication.source_profiles['{$slug}'] = '".self::PROFILE."'";
            }
            foreach ($components as $c) {
                foreach (PublicationGate::requiredJurisdictions() as $j) {
                    $b['decisions_needed'][] = sprintf('php artisan rights:assess %s %s %s --status="<YOUR DECISION>" --basis="<BASIS>" --basis-text="<your written reasoning>" --decided-by="<YOUR NAME>"', $slug, $c, $j);
                }
            }
        }
        unset($b);
        usort($books, fn ($a, $b) => $b['records'] <=> $a['records']);

        return ['profile' => self::PROFILE, 'components' => $components, 'jurisdictions' => PublicationGate::requiredJurisdictions(),
            'note' => 'The rights audit bases are statements of the audit, NOT decisions. Every cleared decision is taken by a person with rights:assess.',
            'books' => $books];
    }
}
