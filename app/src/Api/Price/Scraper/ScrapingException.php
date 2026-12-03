<?php

declare(strict_types=1);

namespace App\Api\Price\Scraper;

/**
 * Thrown when the upstream tile.expert page cannot be fetched or parsed.
 *
 * Maps to an HTTP 502 response at the API boundary; the subclass
 * ProductNotFoundException maps to 404.
 */
class ScrapingException extends \RuntimeException
{
}
