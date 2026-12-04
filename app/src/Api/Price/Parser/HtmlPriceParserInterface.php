<?php

declare(strict_types=1);

namespace App\Api\Price\Parser;

/**
 * Extracts the product price (EUR) from a tile.expert product page.
 *
 * Returns null when no price can be found in the given HTML.
 */
interface HtmlPriceParserInterface
{
    public function parse(string $html): ?float;
}
