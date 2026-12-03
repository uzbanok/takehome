<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Price\Scraper;

use App\Api\Price\Scraper\CachedPriceScraper;
use App\Api\Price\Scraper\PriceScraperInterface;
use App\Api\Price\Scraper\ScrapingException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\CacheItem;

final class CachedPriceScraperTest extends TestCase
{
    private const FACTORY = 'marca-corona';
    private const COLLECTION = 'arteseta';
    private const ARTICLE = 'k263-arteseta-camoscio-s000628660';

    public function testFirstCallFetchesAndStoresPrice(): void
    {
        $inner = new CountingPriceScraper(59.99);
        $pool = new ArrayAdapter();
        $scraper = new CachedPriceScraper($inner, $pool);

        self::assertSame(59.99, $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE));
        self::assertSame(1, $inner->calls);

        $item = $pool->getItem(CachedPriceScraper::cacheKey(self::FACTORY, self::COLLECTION, self::ARTICLE));
        self::assertTrue($item->isHit());
        self::assertSame(59.99, $item->get());
    }

    public function testSecondCallWithinTtlServedFromCache(): void
    {
        $inner = new CountingPriceScraper(59.99);
        $scraper = new CachedPriceScraper($inner, new ArrayAdapter());

        $first = $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);
        $second = $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);

        self::assertSame(59.99, $first);
        self::assertSame(59.99, $second);
        self::assertSame(1, $inner->calls);
    }

    public function testDifferentProductsHaveSeparateCacheEntries(): void
    {
        $inner = new CountingPriceScraper(59.99);
        $scraper = new CachedPriceScraper($inner, new ArrayAdapter());

        $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);
        $scraper->fetchPrice(self::FACTORY, self::COLLECTION, 'other-article');
        $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);

        self::assertSame(2, $inner->calls);
    }

    public function testCacheKeyIgnoresCase(): void
    {
        self::assertSame(
            CachedPriceScraper::cacheKey('Marca-Corona', 'Arteseta', 'K263'),
            CachedPriceScraper::cacheKey('marca-corona', 'arteseta', 'k263'),
        );
    }

    public function testExpiryTriggersRefetch(): void
    {
        $inner = new CountingPriceScraper(59.99);
        $pool = new ArrayAdapter();
        $scraper = new CachedPriceScraper($inner, $pool);

        $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);
        self::assertSame(1, $inner->calls);

        $key = CachedPriceScraper::cacheKey(self::FACTORY, self::COLLECTION, self::ARTICLE);
        $item = $pool->getItem($key);
        $item->expiresAfter(-1);
        $pool->save($item);

        $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);
        self::assertSame(2, $inner->calls);
    }

    public function testCachedItemExpiresAfterOneHour(): void
    {
        $inner = new CountingPriceScraper(59.99);
        $pool = new ArrayAdapter();
        $scraper = new CachedPriceScraper($inner, $pool);

        $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);

        $item = $pool->getItem(CachedPriceScraper::cacheKey(self::FACTORY, self::COLLECTION, self::ARTICLE));
        $expiry = $item->getMetadata()[CacheItem::METADATA_EXPIRY] ?? null;
        self::assertIsNumeric($expiry);
        self::assertGreaterThan(0, $expiry - time());
        self::assertLessThanOrEqual(CachedPriceScraper::TTL + 1, $expiry - time());
    }

    public function testScrapingFailureIsNotCached(): void
    {
        $inner = new FailingPriceScraper();
        $scraper = new CachedPriceScraper($inner, new ArrayAdapter());

        try {
            $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);
            self::fail('Expected ScrapingException.');
        } catch (ScrapingException) {
        }

        try {
            $scraper->fetchPrice(self::FACTORY, self::COLLECTION, self::ARTICLE);
            self::fail('Expected ScrapingException on retry.');
        } catch (ScrapingException) {
        }

        self::assertSame(2, $inner->calls);
    }
}

final class CountingPriceScraper implements PriceScraperInterface
{
    public int $calls = 0;

    public function __construct(private readonly float $price)
    {
    }

    public function fetchPrice(string $factory, string $collection, string $article): float
    {
        ++$this->calls;

        return $this->price;
    }
}

final class FailingPriceScraper implements PriceScraperInterface
{
    public int $calls = 0;

    public function fetchPrice(string $factory, string $collection, string $article): float
    {
        ++$this->calls;

        throw new ScrapingException('tile.expert is down.');
    }
}
