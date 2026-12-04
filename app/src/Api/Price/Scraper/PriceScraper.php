<?php

declare(strict_types=1);

namespace App\Api\Price\Scraper;

use App\Api\Price\Parser\HtmlPriceParserInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class PriceScraper implements PriceScraperInterface
{
    private const BASE_URL = 'https://tile.expert';

    /**
     * tile.expert applies bot protection (plain requests receive HTTP 403),
     * so the page is requested with a realistic browser header set.
     */
    private const BROWSER_HEADERS = [
        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8',
        'Accept-Language' => 'it-IT,it;q=0.9,en;q=0.8',
        'Referer' => 'https://tile.expert/',
        'Upgrade-Insecure-Requests' => '1',
        'Sec-Fetch-Dest' => 'document',
        'Sec-Fetch-Mode' => 'navigate',
        'Sec-Fetch-Site' => 'same-origin',
        'Sec-Fetch-User' => '?1',
    ];

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly HtmlPriceParserInterface $parser,
        private readonly string $baseUrl = self::BASE_URL,
    ) {
    }

    public function fetchPrice(string $factory, string $collection, string $article): float
    {
        $url = sprintf(
            '%s/it/tile/%s/%s/a/%s',
            rtrim($this->baseUrl, '/'),
            $factory,
            $collection,
            $article,
        );

        try {
            $response = $this->client->request('GET', $url, ['headers' => self::BROWSER_HEADERS]);
            $statusCode = $response->getStatusCode();

            if (404 === $statusCode || 410 === $statusCode) {
                throw ProductNotFoundException::forProduct($factory, $collection, $article, $statusCode);
            }

            if ($statusCode < 200 || $statusCode >= 300) {
                throw new ScrapingException(sprintf('Unexpected HTTP status %d from tile.expert.', $statusCode));
            }

            $html = $response->getContent();
        } catch (TransportExceptionInterface $e) {
            throw new ScrapingException('Could not fetch the tile.expert page.', 0, $e);
        }

        $price = $this->parser->parse($html);

        if (null === $price) {
            throw new ScrapingException('Could not find a price on the tile.expert page.');
        }

        return $price;
    }
}
