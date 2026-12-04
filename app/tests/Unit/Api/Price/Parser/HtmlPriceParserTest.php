<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Price\Parser;

use App\Api\Price\Parser\HtmlPriceParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

final class HtmlPriceParserTest extends TestCase
{
    private HtmlPriceParser $parser;

    protected function setUp(): void
    {
        $this->parser = new HtmlPriceParser(new Crawler());
    }

    #[DataProvider('fixtureProvider')]
    public function testParsesFixture(string $fixture, float $expected): void
    {
        self::assertSame($expected, $this->parser->parse($this->fixture($fixture)));
    }

    public static function fixtureProvider(): \Generator
    {
        yield 'json-ld product offer wins over visible price' => ['product-jsonld.html', 59.99];
        yield 'itemprop meta content wins over visible price' => ['product-itemprop.html', 59.99];
        yield 'itemprop element text with nbsp' => ['product-itemprop-text.html', 59.99];
        yield 'visible euro suffix with italian thousands' => ['product-visible-eur.html', 1299.99];
        yield 'euro prefix format' => ['product-eur-prefix.html', 59.99];
        yield 'aggregate offer lowPrice' => ['product-aggregate-offer.html', 1299.0];
        yield 'malformed html falls back to visible price' => ['product-malformed.html', 59.99];
        yield 'real trim page returns unit price, not sidebar range or box price' => ['real-trim-unit-price.html', 12.5];
        yield 'real tile page returns unit price, not json-ld box price' => ['real-tile-unit-price.html', 59.99];
    }

    public function testPageWithoutPriceReturnsNull(): void
    {
        self::assertNull($this->parser->parse($this->fixture('product-no-price.html')));
    }

    public function testEmptyHtmlReturnsNull(): void
    {
        self::assertNull($this->parser->parse(''));
        self::assertNull($this->parser->parse("   \n\t "));
    }

    public function testGarbageInputReturnsNull(): void
    {
        self::assertNull($this->parser->parse('<<<>>><???'));
    }

    public function testZeroPriceIsRejected(): void
    {
        self::assertNull($this->parser->parse('<div itemprop="price">0,00 €</div>'));
    }

    public function testJsonLdTakesPrecedenceOverItemProp(): void
    {
        $html = '<meta itemprop="price" content="10.00">'
            .'<script type="application/ld+json">'
            .'{"@type":"Product","offers":{"@type":"Offer","price":"20.00"}}'
            .'</script>';

        self::assertSame(20.0, $this->parser->parse($html));
    }

    public function testPriceTagTakesPrecedenceOverJsonLdBoxPrice(): void
    {
        $html = '<script type="application/ld+json">'
            .'{"@type":"Product","offers":{"@type":"Offer","price":"107.98"}}'
            .'</script>'
            .'<span class="js-price-tag" data-measure="mq" data-price-raw="59.99">59,99 €/mq</span>';

        self::assertSame(59.99, $this->parser->parse($html));
    }

    public function testPriceTagUsesFirstOccurrenceNotDiscountTier(): void
    {
        $html = '<span class="js-price-tag" data-price-raw="59.99">59,99 €/mq</span>'
            .'<span class="js-price-tag" data-price-raw="53.99">53,99 €/mq</span>';

        self::assertSame(59.99, $this->parser->parse($html));
    }

    public function testJsonLdGraphWithArrayTypeAndNumericPrice(): void
    {
        $html = '<script type="application/ld+json">{"@graph":['
            .'{"@context":"https://schema.org"},'
            .'{"@type":["Thing"],"name":"decoy"},'
            .'{"@type":["Product","Thing"],"offers":{"price":1299}}'
            .']}</script>';

        self::assertSame(1299.0, $this->parser->parse($html));
    }

    public function testJsonLdListOfOffersUsesFirstPrice(): void
    {
        $html = '<script type="application/ld+json">{"@type":"Product","offers":['
            .'{"@type":"Offer","price":"10.00"},'
            .'{"@type":"Offer","price":"20.00"}'
            .']}</script>';

        self::assertSame(10.0, $this->parser->parse($html));
    }

    public function testInvalidJsonLdIsSkipped(): void
    {
        $html = '<script type="application/ld+json">{not json}</script>'
            .'<p>15,00 €</p>';

        self::assertSame(15.0, $this->parser->parse($html));
    }

    #[DataProvider('numericFormatProvider')]
    public function testNumericFormats(string $html, float $expected): void
    {
        self::assertSame($expected, $this->parser->parse($html));
    }

    public static function numericFormatProvider(): \Generator
    {
        yield 'italian decimal comma' => ['<p>59,99 €</p>', 59.99];
        yield 'italian thousands dot' => ['<p>1.299,99 €</p>', 1299.99];
        yield 'english format dot thousands' => ['<p>1,299.99 €</p>', 1299.99];
        yield 'english thousands comma only' => ['<p>1,299 €</p>', 1299.0];
        yield 'dot decimal' => ['<p>59.99 €</p>', 59.99];
        yield 'dot thousands integer' => ['<p>1.299 €</p>', 1299.0];
        yield 'nbsp before euro' => ['<p>59,99&nbsp;€</p>', 59.99];
        yield 'no decimals' => ['<p>59 €</p>', 59.0];
        yield 'price after article number' => ['<p>S000628660 59,99 €</p>', 59.99];
    }

    private function fixture(string $name): string
    {
        $path = __DIR__.'/../../../../Fixtures/tile_expert/'.$name;
        $content = file_get_contents($path);

        if (false === $content) {
            self::fail("Fixture not readable: $path");
        }

        return $content;
    }
}
