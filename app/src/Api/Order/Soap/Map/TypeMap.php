<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Map;

use App\Api\Order\Soap\Value\StringableDateImmutable;
use App\Api\Order\Soap\Value\StringableDateTimeImmutable;

/**
 * SoapServer typemap for the native XSD types, registered via the
 * "typemap" server option (entries are keyed by XSD namespace + type name
 * and replace the built-in encoders for both directions):
 *
 *   - `from_xml` receives the request element's markup as a string (the
 *     schema gate guarantees a valid lexical form before decoding) and its
 *     return value is assigned to the classmap target property;
 *   - `to_xml` receives the response property value itself (null properties
 *     never reach it — the extension serializes them as xsi:nil) and must
 *     return the element markup, so stored values serialize back into the
 *     XSD lexical forms (date "Y-m-d", dateTime "Y-m-dTH:i:s").
 *
 * xsd:date decodes to StringableDateImmutable (the DATE-column value type),
 * xsd:dateTime to StringableDateTimeImmutable (an explicit xsi:nil decodes
 * to null).
 * xsd:double is decoded by this typemap as well: numeric
 * lexical forms decode to float, while the INF/-INF/NaN forms xsd:double
 * admits decode to null — the built-in encoders do not convert them (they
 * reach the classmap as strings and cannot enter a typed ?float property),
 * and a number column has no meaningful value for them, so they are treated
 * exactly like xsi:nil: omitted on create, cleared on update. Response
 * doubles serialize back to their XSD lexical forms (shortest round-trip
 * decimal, INF/-INF/NaN included).
 */
final class TypeMap
{
    public const XSD_NS = 'http://www.w3.org/2001/XMLSchema';

    private const XSI_NS = 'http://www.w3.org/2001/XMLSchema-instance';

    /**
     * @var list<array{type_ns: string, type_name: string, from_xml: callable, to_xml: callable}>
     */
    public const TYPEMAP = [
        [
            'type_ns' => self::XSD_NS,
            'type_name' => 'date',
            'from_xml' => [self::class, 'dateFromXml'],
            'to_xml' => [self::class, 'dateToXml'],
        ],
        [
            'type_ns' => self::XSD_NS,
            'type_name' => 'dateTime',
            'from_xml' => [self::class, 'dateTimeFromXml'],
            'to_xml' => [self::class, 'dateTimeToXml'],
        ],
        [
            'type_ns' => self::XSD_NS,
            'type_name' => 'double',
            'from_xml' => [self::class, 'doubleFromXml'],
            'to_xml' => [self::class, 'doubleToXml'],
        ],
    ];

    public static function dateFromXml(string $xml): ?StringableDateImmutable
    {
        $value = self::lexicalValue($xml);

        return null === $value ? null : new StringableDateImmutable($value);
    }

    public static function dateTimeFromXml(string $xml): ?StringableDateTimeImmutable
    {
        $value = self::lexicalValue($xml);

        return null === $value ? null : new StringableDateTimeImmutable($value);
    }

    public static function dateToXml(mixed $value): string
    {
        return sprintf('<date>%s</date>', self::dateTime($value)->format('Y-m-d'));
    }

    public static function dateTimeToXml(mixed $value): string
    {
        return sprintf('<dateTime>%s</dateTime>', self::dateTime($value)->format('Y-m-d\TH:i:s'));
    }

    public static function doubleFromXml(string $xml): ?float
    {
        $value = self::lexicalValue($xml);

        if (null === $value) {
            return null;
        }

        // The non-finite lexical forms xsd:double admits carry no value for
        // a number column: they decode like xsi:nil.
        return \in_array($value, ['INF', '-INF', 'NaN'], true) ? null : (float) $value;
    }

    public static function doubleToXml(mixed $value): string
    {
        return sprintf('<double>%s</double>', self::lexicalDouble($value));
    }

    /**
     * The element's lexical value, or null for an explicit xsi:nil element.
     */
    private static function lexicalValue(string $xml): ?string
    {
        $document = new \DOMDocument();

        if (!$document->loadXML($xml, LIBXML_NONET) || !$document->documentElement instanceof \DOMElement) {
            throw new \RuntimeException(sprintf('The SOAP value "%s" is not a single XML element.', $xml));
        }

        $nil = $document->documentElement->getAttributeNS(self::XSI_NS, 'nil');

        if ('true' === $nil || '1' === $nil) {
            return null;
        }

        return $document->documentElement->textContent;
    }

    private static function dateTime(mixed $value): \DateTimeImmutable
    {
        if (!$value instanceof \DateTimeInterface) {
            throw new \InvalidArgumentException(sprintf('Expected a DateTimeImmutable value, got %s.', get_debug_type($value)));
        }

        return \DateTimeImmutable::createFromInterface($value);
    }

    /**
     * The XSD lexical form of a number: INF/-INF/NaN verbatim, everything
     * else in its shortest round-trip decimal form (what PHP writes for a
     * float, like the built-in encoder does).
     */
    private static function lexicalDouble(mixed $value): string
    {
        if (\is_float($value)) {
            return match (true) {
                \is_nan($value) => 'NaN',
                \INF === $value => 'INF',
                -\INF === $value => '-INF',
                default => (string) $value,
            };
        }

        if (\is_int($value)) {
            return (string) $value;
        }

        throw new \InvalidArgumentException(sprintf('Expected a float value, got %s.', get_debug_type($value)));
    }
}
