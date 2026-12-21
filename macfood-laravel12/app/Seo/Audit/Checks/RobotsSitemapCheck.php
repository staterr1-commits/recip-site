<?php

namespace App\Seo\Audit\Checks;

use App\Models\ArchiveRecipe;
use App\Models\Category;
use App\Models\Cuisine;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use App\Models\SeoAuditIssue as I;
use App\Seo\Audit\AuditContext;
use App\Seo\Audit\LocalHttpClient;
use DOMDocument;
use DOMElement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Group 2: robots.txt and the sitemap, rendered locally. robots.txt must
 * answer and name the sitemap; every sitemap file must be valid XML; no URL
 * may repeat; every listed record must be allowed by the publication gate
 * (web_page and sitemap); records the gate allows should be listed.
 */
final class RobotsSitemapCheck implements Check
{
    private const SITEMAP_NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    private const MAX_URLS = 50000;

    private const MAX_BYTES = 52428800;

    public function group(): string
    {
        return I::GROUP_ROBOTS_SITEMAP;
    }

    public function run(AuditContext $context): void
    {
        $disallow = $this->robots($context);
        $urls = $this->sitemap($context);
        if ($urls === null) {
            return;
        }
        $this->sitemapUrls($context, $urls, $disallow);
    }

    /**
     * @return list<string> Disallow rules for all user agents
     */
    private function robots(AuditContext $context): array
    {
        $g = $this->group();
        $url = route('robots');
        $context->pagesChecked++;
        $response = $context->http->get($url);
        if (! $response->ok()) {
            $context->add($g, 'robots_unavailable', I::CRITICAL, 'url', $url, "robots.txt answered HTTP {$response->status}.", 'Serve robots.txt with HTTP 200.');

            return [];
        }
        if (! str_starts_with(strtolower($response->contentType), 'text/plain')) {
            $context->add($g, 'robots_content_type', I::WARNING, 'url', $url, "robots.txt is served as \"{$response->contentType}\".", 'Serve robots.txt as text/plain.');
        }

        $disallow = $sitemaps = $agents = [];
        $inRules = false;
        foreach (preg_split('/\r\n|\r|\n/', $response->body) as $line) {
            $line = trim(preg_replace('/#.*/', '', $line) ?? '');
            if (! str_contains($line, ':')) {
                continue;
            }
            [$field, $value] = array_map('trim', explode(':', $line, 2));
            $field = strtolower($field);
            if ($field === 'user-agent') {
                if ($inRules) {
                    $agents = [];
                    $inRules = false;
                }
                $agents[] = strtolower($value);
            } elseif ($field === 'disallow' || $field === 'allow') {
                $inRules = true;
                if ($field === 'disallow' && $value !== '' && in_array('*', $agents, true)) {
                    $disallow[] = $value;
                }
            } elseif ($field === 'sitemap') {
                $sitemaps[] = $value;
            }
        }

        if (in_array('/', $disallow, true)) {
            $context->add($g, 'robots_blocks_site', I::CRITICAL, 'url', $url, 'robots.txt disallows the whole site for all user agents.', 'Remove "Disallow: /".');
        }
        if ($sitemaps === []) {
            $context->add($g, 'robots_sitemap_missing', I::WARNING, 'url', $url, 'robots.txt does not name a sitemap.', 'Add "Sitemap: '.route('sitemap').'".');
        }
        foreach ($sitemaps as $sitemap) {
            if (! LocalHttpClient::isLocal($sitemap)) {
                $context->add($g, 'robots_sitemap_not_local', I::WARNING, 'url', $url, "robots.txt names a sitemap outside this site: {$sitemap}", 'Name the sitemap of this site with an absolute URL.');
            } elseif ($sitemap !== route('sitemap')) {
                $context->add($g, 'robots_sitemap_unexpected', I::INFO, 'url', $url, "robots.txt names {$sitemap}, not ".route('sitemap').'.', 'Check that the named sitemap is the intended one.');
            }
        }

        return $disallow;
    }

    /**
     * @return list<string>|null every URL listed in the sitemap files, null when the sitemap is unusable
     */
    private function sitemap(AuditContext $context): ?array
    {
        $g = $this->group();
        $indexUrl = route('sitemap');
        $root = $this->fetchXml($context, $indexUrl);
        if ($root === null) {
            return null;
        }

        $files = [$indexUrl => $root];
        if ($root->localName === 'sitemapindex') {
            $files = [];
            foreach ($this->locs($root, 'sitemap') as $fileUrl) {
                if (! LocalHttpClient::isLocal($fileUrl)) {
                    $context->add($g, 'sitemap_file_not_local', I::CRITICAL, 'url', $fileUrl,
                        'The sitemap index lists a file outside this site; it was not fetched (no external requests).', 'List only sitemap files of this site.');
                    $context->add($g, 'sitemap_file_not_checked', I::NOT_VERIFIED, 'url', $fileUrl, 'The contents of this sitemap file were not checked.', 'Serve the file from this site.');

                    continue;
                }
                $file = $this->fetchXml($context, $fileUrl);
                if ($file !== null) {
                    $files[$fileUrl] = $file;
                }
            }
        }

        $urls = [];
        foreach ($files as $fileUrl => $file) {
            if ($file->localName !== 'urlset') {
                $context->add($g, 'sitemap_unexpected_root', I::CRITICAL, 'url', $fileUrl, "Root element <{$file->localName}> where <urlset> is expected.", 'Use the sitemap protocol (urlset).');

                continue;
            }
            $locs = $this->locs($file, 'url');
            if (count($locs) > self::MAX_URLS) {
                $context->add($g, 'sitemap_too_many_urls', I::CRITICAL, 'url', $fileUrl, count($locs).' URLs in one file (at most 50,000).', 'Split the sitemap file.');
            }
            array_push($urls, ...$locs);
        }

        return $urls;
    }

    private function fetchXml(AuditContext $context, string $url): ?DOMElement
    {
        $g = $this->group();
        $context->pagesChecked++;
        $response = $context->http->get($url);
        if (! $response->ok()) {
            $context->add($g, 'sitemap_unavailable', I::CRITICAL, 'url', $url, "The sitemap answered HTTP {$response->status}.", 'Serve every sitemap file with HTTP 200.');

            return null;
        }
        if (strlen($response->body) > self::MAX_BYTES) {
            $context->add($g, 'sitemap_too_large', I::CRITICAL, 'url', $url, 'The sitemap file is larger than 50 MB.', 'Split the sitemap file.');
        }

        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $dom->loadXML($response->body, LIBXML_NONET);
            $error = libxml_get_last_error();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (! $loaded || $dom->documentElement === null) {
            $context->add($g, 'sitemap_invalid_xml', I::CRITICAL, 'url', $url,
                'The sitemap is not well-formed XML'.($error ? ': '.trim($error->message) : '.'), 'Fix the sitemap output.');

            return null;
        }
        if ($dom->documentElement->namespaceURI !== self::SITEMAP_NS) {
            $context->add($g, 'sitemap_namespace', I::WARNING, 'url', $url, 'The sitemap does not use the namespace '.self::SITEMAP_NS.'.', 'Declare the sitemap protocol namespace.');
        }

        return $dom->documentElement;
    }

    /**
     * @return list<string>
     */
    private function locs(DOMElement $root, string $entry): array
    {
        $locs = [];
        foreach ($root->childNodes as $node) {
            if ($node instanceof DOMElement && $node->localName === $entry) {
                foreach ($node->childNodes as $child) {
                    if ($child instanceof DOMElement && $child->localName === 'loc') {
                        $locs[] = trim($child->textContent);
                    }
                }
            }
        }

        return $locs;
    }

    /**
     * @param  list<string>  $urls
     * @param  list<string>  $disallow
     */
    private function sitemapUrls(AuditContext $context, array $urls, array $disallow): void
    {
        $g = $this->group();
        $gate = $context->gate;
        $recipeType = PublicationPermission::TYPE_RECIPE;
        $archiveType = PublicationPermission::TYPE_ARCHIVE_RECIPE;

        foreach (array_count_values($urls) as $url => $count) {
            if ($count > 1) {
                $context->add($g, 'sitemap_duplicate_url', I::WARNING, 'url', (string) $url, "The URL is listed {$count} times in the sitemap.", 'List every URL once.', ['count' => $count]);
            }
        }

        $recipes = Recipe::query()->pluck('id', 'slug')->all();
        $archive = [];
        foreach (ArchiveRecipe::query()->toBase()->select(['id', 'collection', 'source_slug'])->cursor() as $row) {
            $archive[$row->collection.'/'.$row->source_slug] = (int) $row->id;
        }
        // A listing page belongs in the sitemap only when it holds a record the
        // gate allows both in the sitemap and in listings (as SeoController builds it).
        $terms = ['category' => [], 'cuisine' => []];
        $termsListed = ['category' => [], 'cuisine' => []];
        foreach (array_chunk($gate->ids($recipeType, PublicationPermission::SCOPE_LISTING), 1000) as $ids) {
            foreach (Recipe::query()->whereIn('id', $ids)->get(['id', 'category_id', 'cuisine_id']) as $r) {
                foreach (['category' => $r->category_id, 'cuisine' => $r->cuisine_id] as $kind => $termId) {
                    if ($termId === null) {
                        continue; // a recipe without this taxonomy lists no taxonomy page
                    }
                    $termId = (int) $termId;
                    $termsListed[$kind][$termId] = true;
                    if ($gate->allows($recipeType, (int) $r->id, PublicationPermission::SCOPE_SITEMAP)) {
                        $terms[$kind][$termId] = true;
                    }
                }
            }
        }
        $collections = $collectionsListed = [];
        foreach (array_chunk($gate->ids($archiveType, PublicationPermission::SCOPE_LISTING), 1000) as $ids) {
            foreach (ArchiveRecipe::query()->whereIn('id', $ids)->get(['id', 'collection']) as $a) {
                // SeoController lists only collections whose name is a valid URL part.
                if (preg_match('/^[a-z0-9-]+$/', (string) $a->collection) !== 1) {
                    continue;
                }
                $collectionsListed[(string) $a->collection] = true;
                if ($gate->allows($archiveType, (int) $a->id, PublicationPermission::SCOPE_SITEMAP)) {
                    $collections[(string) $a->collection] = true;
                }
            }
        }

        $seen = [$recipeType => [], $archiveType => []];
        foreach (array_keys(array_count_values($urls)) as $url) {
            $url = (string) $url;
            if (! LocalHttpClient::isLocal($url)) {
                $context->add($g, 'sitemap_url_not_local', I::CRITICAL, 'url', $url, 'The sitemap lists a URL outside this site.', 'List only URLs of this site.');

                continue;
            }
            $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');
            foreach ($disallow as $rule) {
                if ($this->ruleMatches($rule, $path)) {
                    $context->add($g, 'sitemap_url_disallowed', I::WARNING, 'url', $url, "The URL is in the sitemap but disallowed by robots.txt ({$rule}).", 'Remove it from the sitemap or allow it in robots.txt.');
                    break;
                }
            }

            try {
                $route = Route::getRoutes()->match(Request::create($url, 'GET'));
            } catch (HttpException) {
                $route = null;
            }
            if ($route === null || $route->getName() === null) {
                $context->add($g, 'sitemap_url_unknown', I::CRITICAL, 'url', $url, 'The sitemap lists a URL that matches no page of the site.', 'Remove the URL from the sitemap.');

                continue;
            }

            switch ($route->getName()) {
                case 'recipes.show':
                    $id = $recipes[(string) $route->parameter('recipe')] ?? null;
                    $this->listedRecord($context, $url, $recipeType, $id, $seen);
                    break;
                case 'archive-recipes.show':
                    $id = $archive[$route->parameter('collection').'/'.$route->parameter('slug')] ?? null;
                    $this->listedRecord($context, $url, $archiveType, $id, $seen);
                    break;
                case 'categories.show':
                case 'cuisines.show':
                    $kind = $route->getName() === 'categories.show' ? 'category' : 'cuisine';
                    $model = $kind === 'category' ? Category::class : Cuisine::class;
                    $termId = $model::query()->where('slug', (string) $route->parameter($kind))->value('id');
                    if ($termId === null) {
                        $context->add($g, 'sitemap_url_unknown', I::CRITICAL, 'url', $url, "The sitemap lists a {$kind} that does not exist.", 'Remove the URL from the sitemap.');
                        break;
                    }
                    $termId = (int) $termId;
                    $this->listedListing($context, $url, 'the '.$kind, isset($terms[$kind][$termId]), isset($termsListed[$kind][$termId]));
                    break;
                case 'archive-recipes.collection':
                    $collection = (string) $route->parameter('collection');
                    $this->listedListing($context, $url, 'the collection', isset($collections[$collection]), isset($collectionsListed[$collection]));
                    break;
                case 'archive-recipes.index':
                    $this->listedListing($context, $url, 'the historical recipes index', $collections !== [], $collectionsListed !== []);
                    break;
                case 'search':
                case 'contact':
                    $context->add($g, 'sitemap_non_content_url', I::WARNING, 'url', $url, 'The sitemap lists a page that is not meant for search results.', 'Remove it from the sitemap.');
                    break;
            }
        }

        $unaddressable = array_fill_keys($context->unaddressable, true);
        foreach ([$recipeType, $archiveType] as $type) {
            foreach ($gate->ids($type, PublicationPermission::SCOPE_SITEMAP) as $id) {
                // A record without a usable URL is already reported as page_url_not_built.
                // SeoController leaves such archive records out of the sitemap; a recipe
                // with an empty slug makes the recipes sitemap file fail instead, which
                // is reported as sitemap_unavailable.
                if ($gate->indexable($type, $id) && ! isset($seen[$type][$id]) && ! isset($unaddressable[$type.':'.$id])) {
                    $context->add($g, 'sitemap_missing_record', I::WARNING, 'entity', $type.':'.$id,
                        'The gate allows this record in the sitemap, but the sitemap does not list it.', 'Check the sitemap generation.');
                }
            }
        }
    }

    /**
     * @param  array<string, array<int, true>>  $seen
     */
    private function listedRecord(AuditContext $context, string $url, string $type, ?int $id, array &$seen): void
    {
        if ($id === null) {
            $context->add($this->group(), 'sitemap_url_unknown', I::CRITICAL, 'url', $url, 'The sitemap lists a recipe URL that matches no record.', 'Remove the URL from the sitemap.');

            return;
        }
        $seen[$type][$id] = true;
        if (! $context->gate->indexable($type, $id)) {
            $context->add($this->group(), 'sitemap_gate_forbidden', I::CRITICAL, 'entity', $type.':'.$id,
                'The sitemap lists a record the publication gate does not allow (web_page and sitemap scopes).',
                'Remove it from the sitemap: list only what the gate allows.', ['url' => $url]);
        }
    }

    /**
     * A listing in the sitemap must hold a record the gate allows in the
     * sitemap and in listings. Without any listed record the page is empty
     * (404 or noindex): critical. With listed records of which none may be in
     * the sitemap: warning.
     */
    private function listedListing(AuditContext $context, string $url, string $what, bool $allowed, bool $hasListed): void
    {
        if ($allowed) {
            return;
        }
        $context->add($this->group(), 'sitemap_empty_listing', $hasListed ? I::WARNING : I::CRITICAL, 'url', $url,
            $hasListed
                ? "The sitemap lists {$what}, but none of its records is allowed in the sitemap by the publication gate."
                : "The sitemap lists {$what}, but it has no record the publication gate allows in listings (empty page).",
            'List a listing page only when it holds a record the gate allows in the sitemap and in listings.');
    }

    private function ruleMatches(string $rule, string $path): bool
    {
        $anchored = str_ends_with($rule, '$');
        $pattern = '#^'.str_replace('\*', '.*', preg_quote(rtrim($rule, '$'), '#')).($anchored ? '$' : '').'#';

        return preg_match($pattern, $path) === 1;
    }
}
