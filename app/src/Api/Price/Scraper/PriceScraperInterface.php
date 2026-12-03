<?php

declare(strict_types=1);

namespace App\Api\Price\Scraper;

interface PriceScraperInterface
{
    /**
     * Returns the product price in EUR.
     *
     * @throws ProductNotFoundException when the upstream site reports the product as missing
     * @throws ScrapingException        when the page cannot be fetched or no price can be parsed
     */
    public function fetchPrice(string $factory, string $collection, string $article): float;
}
