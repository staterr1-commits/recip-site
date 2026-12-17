<?php

namespace App\Support\Attribution;

use App\Models\ArchiveRecipe;
use App\Models\BibliographicSource;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use App\Models\RightsAssessment;
use App\Models\RightsComponent;
use App\Support\Publication\ComponentProfiles;
use App\Support\Publication\PublicationGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Stage 2 data migration (plan 2.5), lossless and additive:
 *
 * - one bibliographic_sources row per (collection, source_title) of
 *   archive_recipes as the database compares them, with edition_year = null,
 *   status "unverified", and every legacy value copied byte for byte into
 *   legacy_values: distinct values are collected in PHP by exact bytes, so
 *   values the database collation treats as equal (letter case, trailing
 *   spaces, accents) are all kept, including every spelling of the
 *   collection and source title (collection_variants, source_title_variants);
 * - one source for the legacy MacFood recipes (year "not_applicable"): when
 *   all of them name TheMealDB as their source it is recorded as TheMealDB
 *   (slug themealdb-via-legacy-macfood), otherwise as an unidentified legacy
 *   source with no component profile;
 * - every rights component the source type can require (component profiles,
 *   config macfood.publication.component_profiles), present, with an
 *   "undetermined" assessment for every required jurisdiction; the legacy
 *   rights strings go into notes, marked "legacy claim, not a decision".
 *   No component profile is assigned to any archive book: that is a person's
 *   decision, and until then the gate refuses the source;
 * - a "not_requested" publication permission for every record;
 * - only the new columns of archive_recipes / recipes are written.
 *
 * Before and after it takes counts and byte-exact SHA-256 checksums of every
 * pre-existing column, and it fails (rolling everything back) unless they are
 * identical and there are 0 verified years, 0 cleared rights, 0 granted
 * permissions, 0 decisions in a person's name, 0 visible pages and no change
 * of any editorial status. A dry run does the same inside a transaction that is
 * always rolled back.
 */
final class AttributionBackfill
{
    public const PROCESS = 'attribution:backfill';

    /** Legacy source whose origin is not established: it gets no component profile. */
    public const LEGACY_SOURCE_SLUG = 'macfood-legacy-recipe-database';

    /** Legacy source when every legacy recipe names TheMealDB as its source. */
    public const THEMEALDB_SOURCE_SLUG = 'themealdb-via-legacy-macfood';

    public const THEMEALDB = 'TheMealDB';

    /** Archive books get the components of every archive profile, so whichever profile a person assigns, they exist. */
    public const ARCHIVE_PROFILES = ['archive_print_original', 'archive_print_translation'];

    public const LEGACY_PROFILE = 'legacy_themealdb';

    /** Legacy archive columns copied into legacy_values, per source. */
    public const LEGACY_COLUMNS = [
        'source_year', 'source_author', 'source_url', 'license_claimed', 'rights_group',
        'rights_basis_us', 'rights_basis_eu', 'text_layer', 'editor_credit',
    ];

    /** Columns added by stage 2; every other column is checksummed. */
    private const NEW_COLUMNS = [
        'archive_recipes' => ['bibliographic_source_id', 'source_locator', 'recipe_year', 'recipe_year_status', 'integrity_status', 'integrity_checked_at'],
        'recipes' => ['bibliographic_source_id', 'origin_kind', 'integrity_status', 'integrity_checked_at'],
        'recipe_ingredients' => [],
    ];

    private const LEGACY_CLAIM = 'Legacy claim, not a decision';

    public function __construct(
        private readonly RightsAssessor $assessor,
    ) {}

    /**
     * Refuses anything but SQLite or a server database whose name contains "test".
     */
    public static function assertTestDatabase(): void
    {
        $connection = DB::connection();
        $name = (string) $connection->getDatabaseName();
        if (! self::isAllowedDatabase($connection->getDriverName(), $name)) {
            throw new RuntimeException("Refusing to run on database \"{$name}\": stage 2 allows this only on SQLite or on a MariaDB/MySQL test database (name containing \"test\").");
        }
    }

    public static function isAllowedDatabase(string $driver, string $name): bool
    {
        return $driver === 'sqlite'
            || (in_array($driver, ['mysql', 'mariadb'], true) && str_contains(strtolower($name), 'test'));
    }

    /**
     * @return array<string, mixed> report
     */
    public function run(bool $dryRun): array
    {
        self::assertTestDatabase();
        if (BibliographicSource::query()->exists()) {
            throw new RuntimeException('bibliographic_sources is not empty: the backfill has already run.');
        }
        if (PublicationPermission::query()->exists()) {
            throw new RuntimeException('publication_permissions is not empty: the backfill has already run.');
        }

        $report = ['dry_run' => $dryRun, 'database' => DB::connection()->getDatabaseName(), 'started_at' => now()->toIso8601String()];
        $report['before'] = $this->snapshot();
        $statusBefore = self::statusCounts();

        DB::beginTransaction();
        try {
            $report['sources'] = $this->createArchiveSources();
            $report['legacy_source'] = $this->createLegacySource();
            $report['permissions_created'] = $this->createPermissions();
            $report['after'] = $this->snapshot();
            $report['sources_without_component_profile'] = BibliographicSource::query()->orderBy('slug')->pluck('slug')
                ->filter(fn (string $slug) => ComponentProfiles::profileOf($slug) === null)->values()->all();
            $report['checks'] = $this->checks($report['before'], $report['after'], $statusBefore,
                (int) collect($report['sources'])->sum('records'));

            $failed = array_keys(array_filter($report['checks'], fn (array $c) => ! $c['pass']));
            if ($failed !== []) {
                throw new RuntimeException('Backfill checks failed: '.implode(', ', $failed));
            }

            if ($dryRun) {
                DB::rollBack();
                $report['result'] = 'dry run: all checks passed, everything rolled back';
            } else {
                DB::commit();
                $report['result'] = 'committed: all checks passed';
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $report['finished_at'] = now()->toIso8601String();

        return $report;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function createArchiveSources(): array
    {
        $pairs = DB::table('archive_recipes')->select('collection', 'source_title')->distinct()
            ->orderBy('collection')->orderBy('source_title')->get();
        $components = self::archiveComponents();

        $out = [];
        $usedSlugs = [];
        foreach ($pairs as $pair) {
            $where = fn () => DB::table('archive_recipes')->where('collection', $pair->collection)->where('source_title', $pair->source_title);

            $legacy = ['collection' => $pair->collection, 'source_title' => $pair->source_title]
                + self::legacyValuesOf($where()->select(array_merge(['id', 'collection', 'source_title'], self::LEGACY_COLUMNS))->orderBy('id')->get());
            $legacy['note'] = self::LEGACY_CLAIM.': values copied unchanged from archive_recipes by '.self::PROCESS.'.';

            $slug = Str::limit(Str::slug($pair->collection.' '.$pair->source_title), 110, '');
            $base = $slug;
            for ($i = 2; isset($usedSlugs[$slug]); $i++) {
                $slug = $base.'-'.$i;
            }
            $usedSlugs[$slug] = true;

            $urls = array_values(array_filter($legacy['source_url'], fn ($u) => is_string($u) && preg_match('#^https://[^\s"<>]+$#i', $u)));
            [$provider, $identifier] = count($urls) === 1 ? self::digitalCopy($urls[0]) : [null, null];

            $source = BibliographicSource::create([
                'slug' => $slug,
                'legacy_key' => $pair->collection.'|'.$pair->source_title,
                'title_full' => $pair->source_title,
                'title_short' => Str::limit($pair->source_title, 250, ''),
                'title_source' => 'unknown',
                'edition_year' => null,
                'edition_year_status' => BibliographicSource::YEAR_UNVERIFIED,
                'language' => $pair->collection === 'hollandse-keuken' ? 'nl' : 'en',
                'digital_copy_provider' => $provider,
                'digital_copy_identifier' => $identifier,
                'digital_copy_url' => count($urls) === 1 ? $urls[0] : null,
                'transcription_layer' => 'arranged into an ingredient list and numbered steps by open-recipe-archive',
                'legacy_values' => $legacy,
            ]);

            $this->createComponents($source, $components, [
                'original_text' => self::LEGACY_CLAIM.' — rights_basis_us: '.implode(' | ', $legacy['rights_basis_us']).'; rights_basis_eu: '.implode(' | ', $legacy['rights_basis_eu']),
                'editorial_additions' => self::LEGACY_CLAIM.' — license_claimed: '.implode(' | ', $legacy['license_claimed']).'; editor_credit: '.implode(' | ', $legacy['editor_credit']).'; text_layer: '.implode(' | ', $legacy['text_layer']),
                'translation' => 'Not yet assessed whether the book is a translation or adaptation. No rights decision recorded.',
                'notes' => 'Transcriber, editor and licence notes of the digital edition not assessed. No rights decision recorded.',
                'illustrations' => 'Illustrations or engravings of the book not assessed. No rights decision recorded.',
                'digital_edition' => 'No rights decision recorded for the scan, transcription or OCR layer, nor for the open-recipe-archive arrangement.',
                'metadata' => 'Catalogue data and categorisation of the records not assessed. No rights decision recorded.',
            ]);

            $linked = $where()->update(['bibliographic_source_id' => $source->id]);

            $out[] = [
                'source_id' => $source->id,
                'slug' => $slug,
                'legacy_key' => $source->legacy_key,
                'records' => $linked,
                'old' => [
                    'source_year' => $legacy['source_year'],
                    'source_author' => $legacy['source_author'],
                    'source_url' => $legacy['source_url'],
                    'rights_basis_us' => $legacy['rights_basis_us'],
                    'rights_basis_eu' => $legacy['rights_basis_eu'],
                ],
                'new' => [
                    'edition_year' => null,
                    'edition_year_status' => BibliographicSource::YEAR_UNVERIFIED,
                    'edition_year_verified' => false,
                    'author_shown' => null,
                    'language' => $source->language,
                    'digital_copy' => $source->digital_copy_url,
                    'rights' => 'undetermined ('.implode(', ', $components).' × '.implode(', ', PublicationGate::requiredJurisdictions()).')',
                    'component_profile' => ComponentProfiles::profileOf($slug),
                ],
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function createLegacySource(): ?array
    {
        $count = DB::table('recipes')->count();
        if ($count === 0) {
            return null;
        }

        $rows = DB::table('recipes')->select('id', 'source_name', 'source_url', 'license', 'image_url', 'image_credit', 'image_license')->orderBy('id')->get();
        $names = self::byteDistinct($rows->pluck('source_name'));
        $themealdb = $names === [self::THEMEALDB];
        $imageHosts = self::hostCounts($rows->pluck('image_url'));
        $withImage = $rows->filter(fn ($r) => $r->image_url !== null && $r->image_url !== '')->count();
        $hosts = $imageHosts === [] ? 'none' : implode(', ', array_keys($imageHosts));

        $source = BibliographicSource::create([
            'slug' => $themealdb ? self::THEMEALDB_SOURCE_SLUG : self::LEGACY_SOURCE_SLUG,
            'legacy_key' => null,
            'title_full' => $themealdb ? 'TheMealDB (recipes imported into the legacy MacFood recipe database)' : 'Legacy MacFood recipe database (source not identified)',
            'title_short' => $themealdb ? 'TheMealDB' : 'Legacy MacFood recipe database',
            'title_source' => 'unknown',
            'edition_year' => null,
            'edition_year_status' => BibliographicSource::YEAR_NOT_APPLICABLE,
            'language' => 'en',
            'digital_copy_provider' => $themealdb ? self::THEMEALDB : null,
            'legacy_values' => [
                'note' => $themealdb
                    ? 'Imported into the legacy MacFood database from TheMealDB (source_name = "TheMealDB" in every record; image hosts: '.$hosts.'). The terms of use of TheMealDB for text, images and data have not been assessed. No rights decision recorded.'
                    : 'Recipes of the legacy MacFood database whose source names are not all "TheMealDB" (see source_name). Their origin has not been established. No rights decision recorded.',
                'recipes' => $count,
                'source_name' => $names,
                'license' => self::byteDistinct($rows->pluck('license')),
                'source_url_hosts' => self::hostCounts($rows->pluck('source_url')),
                'image_url_hosts' => $imageHosts,
                'image_credit' => self::byteDistinct($rows->pluck('image_credit')),
                'image_license' => self::byteDistinct($rows->pluck('image_license')),
            ],
        ]);

        $origin = $themealdb ? 'TheMealDB' : 'an unidentified source (source_name: '.implode(' | ', array_map(fn ($v) => $v ?? 'NULL', $names)).')';
        $this->createComponents($source, ComponentProfiles::components(self::LEGACY_PROFILE), [
            'original_text' => "Recipe text imported into the legacy MacFood database from {$origin}. Terms of use for the text not assessed. No rights decision recorded.",
            'editorial_additions' => "Editorial changes and descriptions (by MacFood or by {$origin}) not assessed. No rights decision recorded.",
            'illustrations' => "Recipe images: {$withImage} of {$count} records have recipes.image_url (hosts: {$hosts}). Not shown on the site today; their terms of use are not assessed. No rights decision recorded.",
            'digital_edition' => "The compiled recipe dataset of {$origin} (selection and arrangement). Terms not assessed. No rights decision recorded.",
            'metadata' => "Categories, cuisines and structured ingredient data of these records (imported with them from {$origin}). Terms not assessed. No rights decision recorded.",
        ]);

        $linked = DB::table('recipes')->update([
            'bibliographic_source_id' => $source->id,
            'origin_kind' => 'legacy_macfood',
        ]);

        return ['source_id' => $source->id, 'slug' => $source->slug, 'records' => $linked, 'origin_kind' => 'legacy_macfood',
            'identified_as' => $themealdb ? self::THEMEALDB : null, 'component_profile' => ComponentProfiles::profileOf($source->slug)];
    }

    /**
     * Components created for every archive book: those of every archive profile.
     *
     * @return list<string>
     */
    public static function archiveComponents(): array
    {
        $all = [];
        foreach (self::ARCHIVE_PROFILES as $profile) {
            $all = array_merge($all, ComponentProfiles::components($profile));
        }

        return array_values(array_intersect(RightsComponent::COMPONENTS, array_unique($all)));
    }

    /**
     * The legacy values of a group of archive records: for every legacy column
     * and for collection / source_title, the distinct values by exact bytes.
     *
     * @param  iterable<object>  $rows
     * @return array<string, list<?string>>
     */
    public static function legacyValuesOf(iterable $rows): array
    {
        $rows = collect($rows);
        $out = [];
        foreach (self::LEGACY_COLUMNS as $column) {
            $out[$column] = self::byteDistinct($rows->pluck($column));
        }
        $out['collection_variants'] = self::byteDistinct($rows->pluck('collection'));
        $out['source_title_variants'] = self::byteDistinct($rows->pluck('source_title'));

        return $out;
    }

    /**
     * Distinct values compared by exact bytes (never by the database
     * collation): null first, then strings in byte order.
     *
     * @param  iterable<mixed>  $values
     * @return list<?string>
     */
    public static function byteDistinct(iterable $values): array
    {
        $set = [];
        $hasNull = false;
        foreach ($values as $value) {
            if ($value === null) {
                $hasNull = true;

                continue;
            }
            $set['s'.$value] = true;
        }
        $strings = array_map(fn (string $key) => substr($key, 1), array_keys($set));
        sort($strings, SORT_STRING);

        return $hasNull ? array_merge([null], $strings) : $strings;
    }

    /**
     * @param  iterable<?string>  $urls
     * @return array<string, int> host => number of records
     */
    private static function hostCounts(iterable $urls): array
    {
        $out = [];
        foreach ($urls as $url) {
            if ($url === null || $url === '') {
                continue;
            }
            $host = strtolower((string) parse_url((string) $url, PHP_URL_HOST)) ?: '(no host)';
            $out[$host] = ($out[$host] ?? 0) + 1;
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /**
     * @param  list<string>  $components
     * @param  array<string, string>  $notes
     */
    private function createComponents(BibliographicSource $source, array $components, array $notes): void
    {
        foreach ($components as $name) {
            $component = RightsComponent::create([
                'source_id' => $source->id,
                'component' => $name,
                'present' => true,
                'notes' => $notes[$name] ?? null,
            ]);
            foreach (PublicationGate::requiredJurisdictions() as $jurisdiction) {
                $this->assessor->assess($component, $jurisdiction, RightsAssessment::UNDETERMINED, 'none',
                    'No rights decision has been made yet.', 'process', self::PROCESS);
            }
        }
    }

    private function createPermissions(): int
    {
        $created = 0;
        $now = now();
        foreach ([PublicationPermission::TYPE_ARCHIVE_RECIPE => 'archive_recipes', PublicationPermission::TYPE_RECIPE => 'recipes'] as $type => $table) {
            DB::table($table)->orderBy('id')->select('id')->chunk(500, function ($rows) use ($type, $now, &$created) {
                $insert = [];
                foreach ($rows as $row) {
                    $insert[] = [
                        'publishable_type' => $type, 'publishable_id' => $row->id,
                        'status' => PublicationPermission::NOT_REQUESTED,
                        'scope_web_page' => true, 'scope_listing' => true, 'scope_search' => true, 'scope_sitemap' => true, 'scope_structured_data' => true,
                        'rights_assessment_ids' => '[]', 'decided_by_type' => 'process', 'decided_by' => self::PROCESS,
                        'decided_at' => $now, 'reason' => 'Initial state (no permission requested).', 'supersedes_id' => null,
                        'created_at' => $now, 'updated_at' => $now,
                    ];
                }
                DB::table('publication_permissions')->insert($insert);
                $created += count($insert);
            });
        }

        return $created;
    }

    /**
     * Counts and SHA-256 of every pre-existing column of the three content
     * tables. Each value is hashed as its exact bytes with its length (null
     * marked separately), so a change of letter case, a trailing space or an
     * invalid UTF-8 byte changes the checksum.
     *
     * @return array<string, array{rows: int, columns: int, sha256: string}>
     */
    public function snapshot(): array
    {
        $out = [];
        foreach (self::NEW_COLUMNS as $table => $new) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $columns = array_values(array_diff(Schema::getColumnListing($table), $new));
            sort($columns);
            $hash = hash_init('sha256');
            $rows = 0;
            DB::table($table)->select($columns)->orderBy('id')->chunk(1000, function ($chunk) use ($hash, &$rows) {
                foreach ($chunk as $row) {
                    foreach ((array) $row as $value) {
                        hash_update($hash, $value === null ? 'N;' : 'S'.strlen((string) $value).':'.$value.';');
                    }
                    hash_update($hash, "\n");
                    $rows++;
                }
            });
            $out[$table] = ['rows' => $rows, 'columns' => count($columns), 'sha256' => hash_final($hash)];
        }

        return $out;
    }

    /**
     * @return array<string, array{pass: bool, value: mixed}>
     */
    private function checks(array $before, array $after, array $statusBefore = [], int $linkedSum = -1): array
    {
        $statusAfter = self::statusCounts();
        $componentsMissing = $this->missingCreatedComponents();
        $personDecisions = RightsAssessment::query()->where('decided_by_type', 'person')->count()
            + PublicationPermission::query()->where('decided_by_type', 'person')->count()
            + DB::table('bibliographic_reviews')->where('reviewer_type', 'person')->count();
        $visible = ArchiveRecipe::query()->visibleOnSite(PublicationPermission::SCOPE_WEB_PAGE)->count()
            + Recipe::query()->visibleOnSite(PublicationPermission::SCOPE_WEB_PAGE)->count();
        $archiveTotal = DB::table('archive_recipes')->count();
        $recipeTotal = DB::table('recipes')->count();
        $permissions = PublicationPermission::query()->count();

        $verified = BibliographicSource::query()->where('edition_year_verified', true)->count();
        $cleared = RightsAssessment::query()->where('status', RightsAssessment::CLEARED)->count();
        $granted = PublicationPermission::query()->where('status', PublicationPermission::GRANTED)->count();
        $unlinkedArchive = DB::table('archive_recipes')->whereNull('bibliographic_source_id')->count();
        $legacyValuesOk = $this->legacyValuesMatch();

        return [
            'row_counts_unchanged' => ['pass' => collect($before)->map(fn ($t) => $t['rows'])->all() === collect($after)->map(fn ($t) => $t['rows'])->all(), 'value' => collect($after)->map(fn ($t) => $t['rows'])->all()],
            'old_columns_checksums_unchanged' => ['pass' => collect($before)->map(fn ($t) => $t['sha256'])->all() === collect($after)->map(fn ($t) => $t['sha256'])->all(), 'value' => collect($after)->map(fn ($t) => $t['sha256'])->all()],
            'editorial_status_unchanged' => ['pass' => $statusBefore === $statusAfter, 'value' => $statusAfter],
            'every_archive_record_linked_once' => ['pass' => $linkedSum === $archiveTotal, 'value' => $linkedSum],
            'required_components_created' => ['pass' => $componentsMissing === [], 'value' => $componentsMissing],
            'no_decision_in_a_persons_name' => ['pass' => $personDecisions === 0, 'value' => $personDecisions],
            'legacy_values_match_old_columns' => ['pass' => $legacyValuesOk, 'value' => $legacyValuesOk],
            'every_archive_record_linked' => ['pass' => $unlinkedArchive === 0, 'value' => $unlinkedArchive],
            'one_permission_per_record' => ['pass' => $permissions === $archiveTotal + $recipeTotal, 'value' => $permissions],
            'edition_year_verified_is_zero' => ['pass' => $verified === 0, 'value' => $verified],
            'cleared_is_zero' => ['pass' => $cleared === 0, 'value' => $cleared],
            'granted_is_zero' => ['pass' => $granted === 0, 'value' => $granted],
            'visible_pages_is_zero' => ['pass' => $visible === 0, 'value' => $visible],
        ];
    }

    /**
     * Every legacy value stored in a source equals, byte for byte, the
     * distinct values (by exact bytes, not by collation) of the old columns of
     * its records, and every spelling of collection / source_title is kept.
     */
    public function legacyValuesMatch(): bool
    {
        foreach (BibliographicSource::query()->whereNotNull('legacy_key')->get() as $source) {
            $legacy = $source->legacy_values;
            $rows = DB::table('archive_recipes')->where('bibliographic_source_id', $source->id)
                ->select(array_merge(['id', 'collection', 'source_title'], self::LEGACY_COLUMNS))->orderBy('id')->get();
            foreach (self::legacyValuesOf($rows) as $column => $actual) {
                if (! array_key_exists($column, $legacy) || $legacy[$column] !== $actual) {
                    return false;
                }
            }
            if (($legacy['collection'] ?? null).'|'.($legacy['source_title'] ?? null) !== $source->legacy_key
                || ! in_array($legacy['collection'] ?? null, $legacy['collection_variants'], true)
                || ! in_array($legacy['source_title'] ?? null, $legacy['source_title_variants'], true)) {
                return false;
            }
        }

        foreach (BibliographicSource::query()->whereIn('slug', [self::LEGACY_SOURCE_SLUG, self::THEMEALDB_SOURCE_SLUG])->get() as $source) {
            $rows = DB::table('recipes')->where('bibliographic_source_id', $source->id)->select('source_name', 'license')->get();
            if (($source->legacy_values['source_name'] ?? null) !== self::byteDistinct($rows->pluck('source_name'))
                || ($source->legacy_values['license'] ?? null) !== self::byteDistinct($rows->pluck('license'))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Editorial status of every record, by exact value.
     *
     * @return array<string, array<string, int>>
     */
    public static function statusCounts(): array
    {
        $out = [];
        foreach (['archive_recipes', 'recipes'] as $table) {
            $counts = [];
            foreach (DB::table($table)->select('status')->orderBy('id')->cursor() as $row) {
                $key = 's'.$row->status;
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
            ksort($counts, SORT_STRING);
            $out[$table] = $counts;
        }
        if (Schema::hasColumn('archive_recipes', 'needs_review')) {
            $out['archive_recipes.needs_review'] = ['true' => DB::table('archive_recipes')->where('needs_review', true)->count()];
        }

        return $out;
    }

    /**
     * Components each source should have been given but has not.
     *
     * @return list<string>
     */
    private function missingCreatedComponents(): array
    {
        $missing = [];
        foreach (BibliographicSource::query()->orderBy('id')->get() as $source) {
            $expected = $source->legacy_key !== null ? self::archiveComponents() : ComponentProfiles::components(self::LEGACY_PROFILE);
            $have = RightsComponent::query()->where('source_id', $source->id)->where('present', true)->pluck('component')->all();
            foreach (array_diff($expected, $have) as $name) {
                $missing[] = "{$source->slug}:{$name}";
            }
        }

        return $missing;
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private static function digitalCopy(string $url): array
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = (string) parse_url($url, PHP_URL_PATH);

        return match (true) {
            str_ends_with($host, 'archive.org') => ['Internet Archive', preg_match('#/details/([^/]+)#', $path, $m) ? $m[1] : null],
            str_ends_with($host, 'gutenberg.org') => ['Project Gutenberg', preg_match('#/ebooks/(\d+)#', $path, $m) ? $m[1] : null],
            default => [$host ?: null, null],
        };
    }
}
