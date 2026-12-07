<?php

declare(strict_types=1);

namespace App\Api\Order\Search;

/**
 * Manticore could not be used: the server is unreachable, a request timed
 * out, or it answered with an error or a malformed payload. Callers render
 * one single "search backend unavailable" behavior from it (HTTP 503).
 */
final class ManticoreUnavailable extends \RuntimeException
{
}
