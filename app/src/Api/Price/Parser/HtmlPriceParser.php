<?php

declare(strict_types=1);

namespace App\Api\Price\Parser;

use Symfony\Component\DomCrawler\Crawler;

/**
 * Extracts a price from a tile.expert product page.
 *
 * Strategy, most reliable source first:
 *  1. the tile.expert price tag (first element with data-price-raw, the main
 *     unit price shown on the page — €/pz or €/mq),
 *  2. JSON-LD "Product" schema (offers.price / lowPrice) — note that on real
 *     tile.expert pages offers.price is the per-box price, so it only serves
 *     as a fallback when the price tag is missing,
 *  3. microdata: any element with itemprop="price" (content attribute, then text),
 *  4. visible euro amount ("59,99 €" or "€ 59,99"), Italian number format aware.
 */
final class HtmlPriceParser implements HtmlPriceParserInterface
{
    public function __construct(private readonly Crawler $crawler)
    {
    }

    public function parse(string $html): ?float
    {
        $this->crawler->clear();
        $this->crawler->add($html);

        $price = $this->priceFromPriceTag()
            ?? $this->priceFromJsonLd()
            ?? $this->priceFromItemProp()
            ?? $this->priceFromVisibleEuroAmount();

        return null !== $price && $price > 0.0 ? $price : null;
    }

    private function priceFromPriceTag(): ?float
    {
        foreach ($this->crawler->filterXPath('//*[@data-price-raw]') as $element) {
            if (!$element instanceof \DOMElement || !$element->hasAttribute('data-price-raw')) {
                continue;
            }

            $price = self::normalizePriceValue($element->getAttribute('data-price-raw'));

            if (null !== $price) {
                return $price;
            }
        }

        return null;
    }

    private function priceFromJsonLd(): ?float
    {
        foreach ($this->crawler->filterXPath('//script[@type="application/ld+json"]') as $script) {
            $data = json_decode(trim($script->textContent), true);

            if (!is_array($data)) {
                continue;
            }

            $product = $this->findTypedNode($data, 'product');

            if (null === $product) {
                continue;
            }

            $price = $this->priceFromProductNode($product);

            if (null !== $price) {
                return $price;
            }
        }

        return null;
    }

    /**
     * @return array<mixed>|null
     */
    private function findTypedNode(mixed $node, string $type): ?array
    {
        if (!is_array($node)) {
            return null;
        }

        if ($this->hasType($node, $type)) {
            return $node;
        }

        foreach ($node as $child) {
            $found = $this->findTypedNode($child, $type);

            if (null !== $found) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $node
     */
    private function hasType(array $node, string $type): bool
    {
        $nodeType = $node['@type'] ?? null;

        if (is_string($nodeType)) {
            return strtolower($nodeType) === $type;
        }

        if (is_array($nodeType)) {
            foreach ($nodeType as $candidate) {
                if (is_string($candidate) && strtolower($candidate) === $type) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $product
     */
    private function priceFromProductNode(array $product): ?float
    {
        $offers = $product['offers'] ?? null;

        if (is_array($offers)) {
            if (array_is_list($offers)) {
                foreach ($offers as $offer) {
                    if (is_array($offer) && isset($offer['price'])) {
                        $price = self::normalizePriceValue($offer['price']);

                        if (null !== $price) {
                            return $price;
                        }
                    }
                }
            } else {
                foreach (['price', 'lowPrice'] as $field) {
                    if (isset($offers[$field])) {
                        $price = self::normalizePriceValue($offers[$field]);

                        if (null !== $price) {
                            return $price;
                        }
                    }
                }
            }
        }

        if (isset($product['price'])) {
            return self::normalizePriceValue($product['price']);
        }

        return null;
    }

    private function priceFromItemProp(): ?float
    {
        foreach ($this->crawler->filterXPath('//*[@itemprop="price"]/@content') as $attribute) {
            $price = self::parseNumericString($attribute->nodeValue ?? '');

            if (null !== $price) {
                return $price;
            }
        }

        foreach ($this->crawler->filterXPath('//*[@itemprop="price" and not(@content)]') as $element) {
            $price = self::parseNumericString($element->textContent);

            if (null !== $price) {
                return $price;
            }
        }

        return null;
    }

    private function priceFromVisibleEuroAmount(): ?float
    {
        $body = $this->crawler->filterXPath('//body');

        if (0 === $body->count()) {
            return null;
        }

        $text = $body->text(null, false);

        $patterns = [
            '/(\d[\d\.,]*\d|\d)\s*€/u',
            '/€\s*(\d[\d\.,]*\d|\d)/u',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $matches)) {
                $price = self::parseNumericString($matches[1]);

                if (null !== $price) {
                    return $price;
                }
            }
        }

        return null;
    }

    private static function normalizePriceValue(mixed $value): ?float
    {
        if (is_int($value)) {
            return (float) $value;
        }

        if (is_float($value)) {
            return $value;
        }

        if (is_string($value)) {
            return self::parseNumericString($value);
        }

        return null;
    }

    /**
     * Parses a price string in Italian ("1.299,99") or English ("1,299.99") format.
     */
    private static function parseNumericString(string $raw): ?float
    {
        $raw = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $raw = str_replace(["\u{00A0}", "\u{202F}", "\u{2009}"], '', $raw);

        if (!preg_match('/\d/', $raw)) {
            return null;
        }

        $raw = (string) preg_replace('/[^0-9\.,]/', '', $raw);

        if ('' === $raw) {
            return null;
        }

        $raw = self::normalizeSeparators($raw);

        if (!is_numeric($raw)) {
            return null;
        }

        return (float) $raw;
    }

    private static function normalizeSeparators(string $raw): string
    {
        $hasComma = str_contains($raw, ',');
        $hasDot = str_contains($raw, '.');

        if ($hasComma && $hasDot) {
            $decimalSeparator = strrpos($raw, ',') > strrpos($raw, '.') ? ',' : '.';
            $thousandsSeparator = ',' === $decimalSeparator ? '.' : ',';

            return str_replace([$thousandsSeparator, $decimalSeparator], ['', '.'], $raw);
        }

        if ($hasComma) {
            $parts = explode(',', $raw);
            $lastPart = (string) end($parts);

            return 3 !== strlen($lastPart)
                ? str_replace(',', '.', $raw)
                : str_replace(',', '', $raw);
        }

        if ($hasDot) {
            $parts = explode('.', $raw);
            $lastPart = (string) end($parts);

            if (3 === strlen($lastPart) && '' !== $parts[0] && '0' !== $parts[0]) {
                return str_replace('.', '', $raw);
            }
        }

        return $raw;
    }
}
