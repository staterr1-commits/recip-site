<?php

namespace Tests\Unit\E1;

use App\Seo\Audit\HtmlPage;
use App\Seo\Audit\TextNormalizer;
use PHPUnit\Framework\TestCase;

class TextAndHtmlTest extends TestCase
{
    public function test_l1_normalisation_ignores_case_punctuation_markup_and_spacing(): void
    {
        $this->assertSame(
            TextNormalizer::text("## Directions\n\n1. Boil it, gently!"),
            TextNormalizer::text('directions 1 boil   IT gently')
        );
        $this->assertSame('fine', TextNormalizer::text('ﬁne'), 'NFKC folds ligatures');
        $this->assertSame('', TextNormalizer::text(" -- ** \n"));
        $this->assertNotSame(TextNormalizer::text('boil it'), TextNormalizer::text('bake it'));
    }

    public function test_ingredient_lists_ignore_order_and_empty_lines(): void
    {
        $this->assertSame(
            TextNormalizer::ingredients(['2 Eggs', '', '1 cup flour.']),
            TextNormalizer::ingredients(['1 Cup Flour', '2 eggs', null])
        );
        $this->assertNotSame(TextNormalizer::ingredients(['2 eggs']), TextNormalizer::ingredients(['3 eggs']));
    }

    public function test_html_page_reads_the_seo_tags(): void
    {
        $page = HtmlPage::parse(<<<'HTML'
            <!DOCTYPE html><html><head>
            <title> Barley  soup | MacFood </title>
            <meta name="description" content="Soup.">
            <meta name="ROBOTS" content="NoIndex, follow">
            <link rel="canonical" href="http://localhost/recipes/barley-soup">
            <script type="application/ld+json">{"@type":"Recipe","name":"Барлі"}</script>
            </head><body><h1>Barley <em>soup</em></h1><h1></h1></body></html>
            HTML);

        $this->assertTrue($page->parsed);
        $this->assertSame(['Barley soup | MacFood'], $page->titles);
        $this->assertSame(['Soup.'], $page->descriptions);
        $this->assertSame(['noindex, follow'], $page->robots);
        $this->assertSame(['http://localhost/recipes/barley-soup'], $page->canonicals);
        $this->assertSame(['Barley soup', ''], $page->h1);
        $this->assertSame('Барлі', json_decode($page->jsonLd[0], true)['name']);
        $this->assertTrue($page->isNoindex());
    }

    public function test_noindex_from_header_and_none(): void
    {
        $page = HtmlPage::parse('<html><head><meta name="robots" content="index,follow"></head><body></body></html>');
        $this->assertFalse($page->isNoindex());
        $this->assertTrue($page->isNoindex('noindex'));
        $this->assertTrue(HtmlPage::parse('<html><head><meta name="robots" content="none"></head></html>')->isNoindex());
    }

    public function test_empty_body_is_not_parsed(): void
    {
        $this->assertFalse(HtmlPage::parse('')->parsed);
        $this->assertFalse(HtmlPage::parse("  \n")->parsed);
    }
}
