<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Price\Controller;

use App\Api\Price\Scraper\PriceScraperInterface;
use App\Api\Price\Scraper\ProductNotFoundException;
use App\Api\Price\Scraper\ScrapingException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PriceControllerTest extends WebTestCase
{
    private const QUERY = '?factory=marca-corona&collection=arteseta&article=k263-arteseta-camoscio-s000628660';
    private const ARTICLE = 'k263-arteseta-camoscio-s000628660';

    public function testPriceIsReturnedAsJson(): void
    {
        $client = self::createClientWithScraper(new StubPriceScraper(59.99));

        $client->request('GET', '/api/price'.self::QUERY);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertJsonStringEqualsJsonString(
            '{"price": 59.99, "factory": "marca-corona", "collection": "arteseta", "article": "'.self::ARTICLE.'"}',
            (string) $client->getResponse()->getContent(),
        );
    }

    public function testOtherProductReturnsItsOwnPrice(): void
    {
        $client = self::createClientWithScraper(new StubPriceScraper(1299.5));

        $client->request('GET', '/api/price?factory=atlas-concorde&collection=marvel&article=mvs-pro-beige-60x60');

        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonString(
            '{"price": 1299.5, "factory": "atlas-concorde", "collection": "marvel", "article": "mvs-pro-beige-60x60"}',
            (string) $client->getResponse()->getContent(),
        );
    }

    public function testMissingParamsReturn400(): void
    {
        $client = self::createClientWithScraper(new StubPriceScraper(59.99));

        $client->request('GET', '/api/price');

        self::assertResponseStatusCodeSame(400);
        $decoded = json_decode($this->errorBody($client), true);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('error', $decoded);
        self::assertIsString($decoded['error']);
        self::assertStringContainsString('factory', $decoded['error']);
        self::assertStringContainsString('collection', $decoded['error']);
        self::assertStringContainsString('article', $decoded['error']);
    }

    public function testPartiallyMissingParamsReturn400(): void
    {
        $client = self::createClientWithScraper(new StubPriceScraper(59.99));

        $client->request('GET', '/api/price?factory=marca-corona&article='.self::ARTICLE);

        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('collection', $this->errorBody($client));
    }

    #[DataProvider('malformedParamsProvider')]
    public function testMalformedParamsReturn400(string $query): void
    {
        $client = self::createClientWithScraper(new StubPriceScraper(59.99));

        $client->request('GET', '/api/price'.$query);

        self::assertResponseStatusCodeSame(400);
    }

    public static function malformedParamsProvider(): \Generator
    {
        yield 'uppercase article' => ['?factory=marca-corona&collection=arteseta&article=K263-Camoscio'];
        yield 'space in factory' => ['?factory=marca%20corona&collection=arteseta&article=k263'];
        yield 'repeated bracket param' => ['?factory[]=marca-corona&collection=arteseta&article=k263'];
        yield 'slash in collection' => ['?factory=marca-corona&collection=arteseta%2Fx&article=k263'];
        yield 'empty param' => ['?factory=&collection=arteseta&article=k263'];
    }

    public function testRepeatedScalarParamUsesLastValue(): void
    {
        $client = self::createClientWithScraper(new StubPriceScraper(59.99));

        $client->request('GET', '/api/price?factory=marca-corona&factory=other-factory&collection=arteseta&article=k263');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"factory":"other-factory"', (string) $client->getResponse()->getContent());
    }

    public function testProductNotFoundReturns404(): void
    {
        $scraper = new ThrowingPriceScraper(
            ProductNotFoundException::forProduct('marca-corona', 'arteseta', 'unknown-tile', 404),
        );
        $client = self::createClientWithScraper($scraper);

        $client->request('GET', '/api/price?factory=marca-corona&collection=arteseta&article=unknown-tile');

        self::assertResponseStatusCodeSame(404);
        self::assertJsonStringEqualsJsonString(
            '{"error": "Product \"marca-corona/arteseta/unknown-tile\" not found on tile.expert (HTTP 404)."}',
            $this->errorBody($client),
        );
    }

    public function testUpstreamFailureReturns502(): void
    {
        $client = self::createClientWithScraper(
            new ThrowingPriceScraper(new ScrapingException('Could not find a price on the tile.expert page.')),
        );

        $client->request('GET', '/api/price'.self::QUERY);

        self::assertResponseStatusCodeSame(502);
        self::assertStringContainsString('error', $this->errorBody($client));
    }

    public function testPostMethodIsNotAllowed(): void
    {
        $client = self::createClientWithScraper(new StubPriceScraper(59.99));

        $client->request('POST', '/api/price'.self::QUERY);

        self::assertResponseStatusCodeSame(405);
    }

    protected static function createClientWithScraper(PriceScraperInterface $scraper): KernelBrowser
    {
        $client = self::createClient();
        self::getContainer()->set(PriceScraperInterface::class, $scraper);

        return $client;
    }

    private function errorBody(KernelBrowser $client): string
    {
        return (string) $client->getResponse()->getContent();
    }
}

final class StubPriceScraper implements PriceScraperInterface
{
    public function __construct(private readonly float $price)
    {
    }

    public function fetchPrice(string $factory, string $collection, string $article): float
    {
        return $this->price;
    }
}

final class ThrowingPriceScraper implements PriceScraperInterface
{
    public function __construct(private readonly ScrapingException $exception)
    {
    }

    public function fetchPrice(string $factory, string $collection, string $article): never
    {
        throw $this->exception;
    }
}
