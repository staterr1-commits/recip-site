<?php

namespace App\Seo\Audit\Checks;

use App\Models\SeoAuditIssue as I;
use App\Seo\Audit\AuditContext;
use App\Seo\Audit\HtmlPage;
use App\Seo\Audit\LocalHttpClient;
use App\Seo\Audit\PageTarget;

/**
 * Internal link graph, as a crawler that starts on the home page sees it.
 *
 * Every followable <a> of every rendered page is resolved; links to pages
 * that were not rendered (pagination, filtered lists, anything outside the
 * inventory) are requested in-process, and pagination pages are followed in
 * turn, up to link_probe_limit requests. Then:
 *
 *  - broken_internal_link: a link leads to a 4xx/5xx answer;
 *  - internal_link_redirect: a link leads to a redirect (an extra hop);
 *  - orphan_page: an indexable page no rendered page links to;
 *  - deep_pages: indexable pages more than deep_click_depth clicks from home.
 *
 * When the request budget runs out before the graph is complete, orphans and
 * depth are reported as not_verified instead of guessed.
 */
final class InternalLinksCheck implements Check
{
    /** Paths a crawler should not be sent into (private, utility or endless). */
    private const SKIP_PREFIXES = ['/admin', '/login', '/logout', '/search', '/health', '/build/', '/images/', '/storage/', '/media/'];

    public function group(): string
    {
        return I::GROUP_LINKS;
    }

    public function run(AuditContext $context): void
    {
        $g = $this->group();
        $limit = max(0, (int) $context->setting('link_probe_limit', 6000));
        $deep = max(1, (int) $context->setting('deep_click_depth', 4));

        /** @var array<string, array{status: int, indexable: bool, inventory: bool}> $nodes */
        $nodes = [];
        /** @var array<string, list<string>> $out */
        $out = [];
        foreach ($context->pages as $page) {
            if ($page->target->kind === PageTarget::KIND_HIDDEN) {
                continue;
            }
            $url = self::normalize($page->target->url, $page->target->url);
            if ($url === null) {
                continue;
            }
            $nodes[$url] = ['status' => $page->status, 'indexable' => $page->ok() && $page->html->parsed && ! $page->html->isNoindex($page->robotsHeader), 'inventory' => true];
            if ($page->ok() && $page->html->parsed && ! self::nofollow($page->html)) {
                $out[$url] = self::targets($page->html, $url);
            }
        }

        // Follow links to pages outside the inventory (pagination first-class).
        $queue = [];
        foreach ($out as $targets) {
            foreach ($targets as $t) {
                if (! isset($nodes[$t])) {
                    $queue[$t] = true;
                }
            }
        }
        $probes = 0;
        while ($queue !== [] && $probes < $limit) {
            $url = array_key_first($queue);
            unset($queue[$url]);
            if (isset($nodes[$url])) {
                continue;
            }
            $response = $context->http->get($url);
            $probes++;
            $html = $response->ok() && str_contains(strtolower($response->contentType), 'html') ? HtmlPage::parse($response->body) : null;
            $nodes[$url] = ['status' => $response->status, 'indexable' => $html !== null && $html->parsed && ! $html->isNoindex($response->robotsHeader), 'inventory' => false];
            if ($html !== null && $html->parsed && ! self::nofollow($html) && self::expandable($url)) {
                $out[$url] = self::targets($html, $url);
                foreach ($out[$url] as $t) {
                    if (! isset($nodes[$t])) {
                        $queue[$t] = true;
                    }
                }
            }
        }
        $complete = $queue === [];

        // Broken links and redirects, one issue per target.
        $inbound = [];
        foreach ($out as $src => $targets) {
            foreach ($targets as $t) {
                if ($t === $src) {
                    continue;
                }
                $inbound[$t] ??= ['count' => 0, 'from' => []];
                $inbound[$t]['count']++;
                if (count($inbound[$t]['from']) < 5) {
                    $inbound[$t]['from'][] = $src;
                }
            }
        }
        $unchecked = 0;
        foreach ($inbound as $t => $in) {
            $status = $nodes[$t]['status'] ?? null;
            if ($status === null) {
                $unchecked++;
            } elseif ($status >= 400) {
                $context->add($g, 'broken_internal_link', $status >= 500 ? I::CRITICAL : I::WARNING, 'url', $t,
                    "{$in['count']} internal links lead to a page that answers {$status}.",
                    'Point the links at a page that exists (or stop linking it); visitors and crawlers hit a dead end.',
                    ['status' => $status, 'linked_from' => $in['from'], 'links' => $in['count']]);
            } elseif ($status >= 300) {
                $context->add($g, 'internal_link_redirect', I::INFO, 'url', $t,
                    "{$in['count']} internal links lead to a redirect ({$status}).", 'Link to the final address directly.',
                    ['status' => $status, 'linked_from' => $in['from'], 'links' => $in['count']]);
            }
        }

        if (! $complete) {
            $context->add($g, 'link_graph_incomplete', I::NOT_VERIFIED, 'summary', 'link_probe_limit',
                'The link graph was not followed to the end ('.count($queue)." pages left after {$probes} requests); orphan pages and click depth are not verified.",
                'Raise seo_ai.audit.link_probe_limit for a complete run.', ['probes' => $probes, 'left' => count($queue), 'unchecked_targets' => $unchecked]);

            return;
        }

        // Click depth from home (breadth-first over the followed links).
        $home = self::normalize(route('home'), route('home'));
        $depth = [$home => 0];
        $frontier = [$home];
        while ($frontier !== []) {
            $next = [];
            foreach ($frontier as $u) {
                foreach ($out[$u] ?? [] as $t) {
                    if (! isset($depth[$t])) {
                        $depth[$t] = $depth[$u] + 1;
                        $next[] = $t;
                    }
                }
            }
            $frontier = $next;
        }

        $histogram = [];
        $deepPages = [];
        foreach ($nodes as $url => $n) {
            if (! $n['indexable'] || ! $n['inventory']) {
                continue;
            }
            if (! isset($depth[$url])) {
                $context->add($g, 'orphan_page', I::WARNING, 'url', $url,
                    'No page reachable from the home page links to this indexable page.',
                    'Link it from its cuisine, collection or a related recipe; search engines find and weigh pages through links.',
                    ['linked_from' => $inbound[$url]['from'] ?? []]);

                continue;
            }
            $d = $depth[$url];
            $histogram[$d] = ($histogram[$d] ?? 0) + 1;
            if ($d > $deep && count($deepPages) < 20) {
                $deepPages[] = $url;
            }
        }
        ksort($histogram);
        $deepCount = array_sum(array_filter($histogram, fn ($n, $d) => $d > $deep, ARRAY_FILTER_USE_BOTH));
        if ($deepCount > 0) {
            $context->add($g, 'deep_pages', I::INFO, 'summary', 'click_depth',
                "{$deepCount} indexable pages are more than {$deep} clicks from the home page.",
                'Shorten the path: link popular recipes from hubs (cuisine, collection, themes) and keep pagination short.',
                ['histogram' => $histogram, 'examples' => $deepPages, 'probes' => $probes]);
        }
    }

    /** Resolve an href against the page it is on; null for anything that is not a page of this site. */
    public static function normalize(string $href, string $from): ?string
    {
        $href = trim($href);
        if ($href === '' || str_starts_with($href, '#') || preg_match('/^(mailto|tel|javascript|data):/i', $href) === 1) {
            return null;
        }
        $base = parse_url($from);
        if (str_starts_with($href, '//')) {
            $href = ($base['scheme'] ?? 'https').':'.$href;
        } elseif (! preg_match('#^[a-z][a-z0-9+.-]*:#i', $href)) {
            $origin = ($base['scheme'] ?? 'https').'://'.($base['host'] ?? '').(isset($base['port']) ? ':'.$base['port'] : '');
            if (! str_starts_with($href, '/')) {
                $dir = preg_replace('#/[^/]*$#', '/', $base['path'] ?? '/');
                $href = (str_starts_with($href, '?') ? ($base['path'] ?? '/') : $dir).$href;
            }
            $href = $origin.$href;
        }
        $p = parse_url($href);
        if ($p === false || ! LocalHttpClient::isLocal($href)) {
            return null;
        }
        $path = $p['path'] ?? '/';
        $path = $path === '' ? '/' : $path;
        foreach (self::SKIP_PREFIXES as $prefix) {
            if ($path === rtrim($prefix, '/') || str_starts_with($path, $prefix)) {
                return null;
            }
        }

        return strtolower($p['scheme']).'://'.strtolower($p['host']).(isset($p['port']) ? ':'.$p['port'] : '').$path.(isset($p['query']) && $p['query'] !== '' ? '?'.$p['query'] : '');
    }

    /** Pages whose links are followed further: plain paths and their pagination. */
    private static function expandable(string $url): bool
    {
        $query = (string) parse_url($url, PHP_URL_QUERY);
        if ($query === '') {
            return true;
        }
        parse_str($query, $params);

        return array_keys($params) === ['page'];
    }

    private static function nofollow(HtmlPage $html): bool
    {
        foreach ($html->robots as $value) {
            $tokens = array_map('trim', explode(',', $value));
            if (in_array('nofollow', $tokens, true) || in_array('none', $tokens, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function targets(HtmlPage $html, string $from): array
    {
        $out = [];
        foreach ($html->links as $href) {
            $u = self::normalize($href, $from);
            if ($u !== null) {
                $out[$u] = true;
            }
        }

        return array_keys($out);
    }
}
