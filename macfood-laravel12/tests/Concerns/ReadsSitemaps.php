<?php

namespace Tests\Concerns;

use Illuminate\Testing\TestResponse;

/**
 * /sitemap.xml is an index of sitemap files. sitemapResponse() follows it and
 * returns one response holding the index and every listed file, so a test can
 * check "everything in the sitemap" with the usual assertions.
 */
trait ReadsSitemaps
{
    /**
     * @return list<string> URLs of the sitemap files listed in the index
     */
    protected function sitemapFiles(): array
    {
        $index = $this->get('/sitemap.xml')->assertOk()->getContent();
        preg_match_all('#<loc>([^<]+)</loc>#', $index, $m);

        return array_map(fn (string $u) => html_entity_decode($u, ENT_XML1), $m[1]);
    }

    protected function sitemapResponse(): TestResponse
    {
        $body = $this->get('/sitemap.xml')->assertOk()->getContent();
        foreach ($this->sitemapFiles() as $file) {
            $body .= "\n".$this->get(parse_url($file, PHP_URL_PATH))->assertOk()->getContent();
        }

        return TestResponse::fromBaseResponse(response($body, 200, ['Content-Type' => 'application/xml; charset=UTF-8']));
    }

    /**
     * GET a page; for /sitemap.xml the whole sitemap (index and files).
     */
    protected function getPageOrSitemap(string $uri): TestResponse
    {
        return $uri === '/sitemap.xml' ? $this->sitemapResponse() : $this->get($uri);
    }
}
