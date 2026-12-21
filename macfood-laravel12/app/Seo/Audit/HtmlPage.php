<?php

namespace App\Seo\Audit;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * The SEO-relevant parts of an HTML document, read with DOMDocument (no
 * network access, external entities never loaded).
 */
final class HtmlPage
{
    /** @var list<string> */
    public array $titles = [];

    /** @var list<string> */
    public array $descriptions = [];

    /** @var list<string> */
    public array $robots = [];

    /** @var list<string> */
    public array $canonicals = [];

    /** @var list<string> */
    public array $h1 = [];

    /** @var list<string> raw text of every application/ld+json script */
    public array $jsonLd = [];

    private function __construct(public readonly bool $parsed) {}

    public static function parse(string $html): self
    {
        if (trim($html) === '') {
            return new self(false);
        }

        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (! $loaded || $dom->documentElement === null) {
            return new self(false);
        }

        $page = new self(true);
        $xpath = new DOMXPath($dom);
        $text = fn (DOMElement $e) => trim(preg_replace('/\s+/u', ' ', $e->textContent) ?? '');

        foreach ($xpath->query('//title') as $e) {
            $page->titles[] = $text($e);
        }
        foreach ($xpath->query('//meta[@name]') as $e) {
            $name = strtolower(trim($e->getAttribute('name')));
            if ($name === 'description') {
                $page->descriptions[] = trim($e->getAttribute('content'));
            } elseif ($name === 'robots') {
                $page->robots[] = strtolower(trim($e->getAttribute('content')));
            }
        }
        foreach ($xpath->query('//link[@rel]') as $e) {
            if (in_array('canonical', preg_split('/\s+/', strtolower(trim($e->getAttribute('rel')))) ?: [], true)) {
                $page->canonicals[] = trim($e->getAttribute('href'));
            }
        }
        foreach ($xpath->query('//h1') as $e) {
            $page->h1[] = $text($e);
        }
        foreach ($xpath->query('//script[@type]') as $e) {
            if (strtolower(trim($e->getAttribute('type'))) === 'application/ld+json') {
                $page->jsonLd[] = (string) $e->textContent;
            }
        }

        return $page;
    }

    /**
     * True when a robots meta tag or the X-Robots-Tag header says noindex.
     */
    public function isNoindex(string $robotsHeader = ''): bool
    {
        foreach ([...$this->robots, strtolower($robotsHeader)] as $value) {
            $tokens = array_map('trim', explode(',', $value));
            if (in_array('noindex', $tokens, true) || in_array('none', $tokens, true)) {
                return true;
            }
        }

        return false;
    }
}
