<?php

declare(strict_types=1);

namespace App\Api\Price\Scraper;

use Psr\Cache\CacheItemPoolInterface;

/**
 * Caches scraped prices per product for one hour, so tile.expert is hit
 * at most once per hour per article.
 *
 * Scraping failures are never cached: the next request retries the fetch.
 */
final class CachedPriceScraper implements PriceScraperInterface
{
    public const TTL = 3600;

    public function __construct(
        private readonly PriceScraperInterface $inner,
        private readonly CacheItemPoolInterface $pool,
    ) {
    }

    public function fetchPrice(string $factory, string $collection, string $article): float
    {
        $item = $this->pool->getItem(self::cacheKey($factory, $collection, $article));

        if ($item->isHit()) {
            $cached = $item->get();

            if (\is_float($cached) || \is_int($cached)) {
                return (float) $cached;
            }
        }

        $price = $this->inner->fetchPrice($factory, $collection, $article);

        $item->set($price);
        $item->expiresAfter(self::TTL);
        $this->pool->save($item);

        return $price;
    }

    public static function cacheKey(string $factory, string $collection, string $article): string
    {
        return 'price_'.md5(strtolower($factory.'/'.$collection.'/'.$article));
    }
}
