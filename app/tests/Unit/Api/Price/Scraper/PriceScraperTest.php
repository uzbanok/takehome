<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Price\Scraper;

use App\Api\Price\Parser\HtmlPriceParserInterface;
use App\Api\Price\Scraper\PriceScraper;
use App\Api\Price\Scraper\ProductNotFoundException;
use App\Api\Price\Scraper\ScrapingException;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class PriceScraperTest extends TestCase
{
    private const FACTORY = 'marca-corona';
    private const COLLECTION = 'arteseta';
    private const ARTICLE = 'k263-arteseta-camoscio-s000628660';
    private const EXPECTED_PATH = '/it/tile/marca-corona/arteseta/a/k263-arteseta-camoscio-s000628660';

    public function testHappyPathReturnsParsedPrice(): void
    {
        $recorder = new RequestRecorder();
        $scraper = $this->createScraper(
            $this->respondWith(200, '<html><body>product page</body></html>'),
            new FakePriceParser(59.99),
            $recorder,
        );

        self::assertSame(59.99, $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE));
        self::assertCount(1, $recorder->all());
    }

    public function testRequestTargetsItalianProductPage(): void
    {
        $recorder = new RequestRecorder();
        $scraper = $this->createScraper(
            $this->respondWith(200, '<html></html>'),
            new FakePriceParser(59.99),
            $recorder,
        );

        $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);

        $request = $recorder->first();
        self::assertSame('GET', $request['method']);
        self::assertSame('https://tile.expert'.self::EXPECTED_PATH, $request['url']);
    }

    public function testBaseUrlTrailingSlashIsTrimmed(): void
    {
        $recorder = new RequestRecorder();
        $scraper = $this->createScraper(
            $this->respondWith(200, '<html></html>'),
            new FakePriceParser(1.0),
            $recorder,
            baseUrl: 'https://tile.expert/',
        );

        $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);

        self::assertSame('https://tile.expert'.self::EXPECTED_PATH, $recorder->first()['url']);
    }

    public function testBrowserLikeHeadersAreSent(): void
    {
        $recorder = new RequestRecorder();
        $scraper = $this->createScraper(
            $this->respondWith(200, '<html></html>'),
            new FakePriceParser(59.99),
            $recorder,
        );

        $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);

        $headers = $recorder->first()['options']['normalized_headers'];
        self::assertArrayHasKey('user-agent', $headers);
        self::assertArrayHasKey('accept', $headers);
        self::assertArrayHasKey('accept-language', $headers);
        self::assertStringContainsString('it-IT', $headers['accept-language'][0]);
        self::assertStringContainsString('Mozilla/5.0', $headers['user-agent'][0]);
    }

    public function testUpstream404ThrowsProductNotFound(): void
    {
        $scraper = $this->createScraper(
            $this->respondWith(404, 'not found'),
            new FakePriceParser(59.99),
        );

        try {
            $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);
            self::fail('Expected ProductNotFoundException.');
        } catch (ProductNotFoundException $e) {
            self::assertStringContainsString(self::ARTICLE, $e->getMessage());
            self::assertStringContainsString('404', $e->getMessage());
        }
    }

    public function testUpstream410ThrowsProductNotFound(): void
    {
        $scraper = $this->createScraper(
            $this->respondWith(410, 'gone'),
            new FakePriceParser(59.99),
        );

        $this->expectException(ProductNotFoundException::class);
        $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);
    }

    public function testUpstream403ThrowsScrapingException(): void
    {
        $scraper = $this->createScraper(
            $this->respondWith(403, 'forbidden'),
            new FakePriceParser(59.99),
        );

        try {
            $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);
            self::fail('Expected ScrapingException.');
        } catch (ProductNotFoundException) {
            self::fail('HTTP 403 must not be treated as a missing product.');
        } catch (ScrapingException $e) {
            self::assertStringContainsString('403', $e->getMessage());
        }
    }

    public function testUpstream500ThrowsScrapingException(): void
    {
        $scraper = $this->createScraper(
            $this->respondWith(500, 'server error'),
            new FakePriceParser(59.99),
        );

        $this->expectException(ScrapingException::class);
        $this->expectExceptionMessage('500');
        $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);
    }

    public function testUpstreamRedirectStatusWithoutBodyHandlingThrowsScrapingException(): void
    {
        $scraper = $this->createScraper(
            $this->respondWith(304, ''),
            new FakePriceParser(59.99),
        );

        $this->expectException(ScrapingException::class);
        $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);
    }

    public function testTransportFailureThrowsScrapingException(): void
    {
        $scraper = $this->createScraper(function (): never {
            throw new TransportException('Connection timed out');
        }, new FakePriceParser(59.99));

        try {
            $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);
            self::fail('Expected ScrapingException.');
        } catch (ScrapingException $e) {
            self::assertSame('Could not fetch the tile.expert page.', $e->getMessage());
            self::assertInstanceOf(TransportException::class, $e->getPrevious());
        }
    }

    public function testMissingPriceOnPageThrowsScrapingException(): void
    {
        $scraper = $this->createScraper(
            $this->respondWith(200, '<html><body>no price here</body></html>'),
            new FakePriceParser(null),
        );

        $this->expectException(ScrapingException::class);
        $this->expectExceptionMessage('price');
        $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);
    }

    public function testParserReceivesResponseBody(): void
    {
        $parser = new class implements HtmlPriceParserInterface {
            public ?string $captured = null;

            public function parse(string $html): float
            {
                $this->captured = $html;

                return 59.99;
            }
        };

        $scraper = $this->createScraper(
            $this->respondWith(200, '<html><body>PRICE PAGE</body></html>'),
            $parser,
        );
        $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);

        self::assertSame('<html><body>PRICE PAGE</body></html>', $parser->captured);
    }

    private function createScraper(
        callable|MockResponse $responseFactory,
        HtmlPriceParserInterface $parser,
        ?RequestRecorder $recorder = null,
        string $baseUrl = 'https://tile.expert',
    ): PriceScraper {
        $recorder ??= new RequestRecorder();

        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($recorder, $responseFactory): ResponseInterface {
            $recorder->record($method, $url, $options);

            if ($responseFactory instanceof MockResponse) {
                return $responseFactory;
            }

            return $responseFactory($method, $url, $options);
        });

        return new PriceScraper($client, $parser, $baseUrl);
    }

    private function respondWith(int $statusCode, string $body): MockResponse
    {
        return new MockResponse($body, [
            'http_code' => $statusCode,
            'response_headers' => ['Content-Type' => 'text/html; charset=utf-8'],
        ]);
    }
}

/**
 * Collects the HTTP requests made through the MockHttpClient of a single test.
 * Each test creates its own instance, so no request state leaks between tests.
 */
final class RequestRecorder
{
    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $requests = [];

    /**
     * @param array<string, mixed> $options
     */
    public function record(string $method, string $url, array $options): void
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];
    }

    /**
     * @return array{method: string, url: string, options: array<string, mixed>}
     */
    public function first(): array
    {
        $first = $this->requests[0] ?? null;

        if (null === $first) {
            Assert::fail('No HTTP request was recorded.');
        }

        return $first;
    }

    /**
     * @return list<array{method: string, url: string, options: array<string, mixed>}>
     */
    public function all(): array
    {
        return $this->requests;
    }
}

final class FakePriceParser implements HtmlPriceParserInterface
{
    public function __construct(private readonly ?float $price)
    {
    }

    public function parse(string $html): ?float
    {
        return $this->price;
    }
}
