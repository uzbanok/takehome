<?php

declare(strict_types=1);

namespace App\Api\Price\Scraper;

/**
 * Thrown when tile.expert reports that the requested product does not exist.
 *
 * Maps to an HTTP 404 response at the API boundary.
 */
final class ProductNotFoundException extends ScrapingException
{
    public static function forProduct(string $factory, string $collection, string $article, int $statusCode): self
    {
        return new self(sprintf(
            'Product "%s/%s/%s" not found on tile.expert (HTTP %d).',
            $factory,
            $collection,
            $article,
            $statusCode,
        ));
    }
}
