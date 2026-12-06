<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Order\Soap\Map;

use App\Api\Order\Soap\Map\TypeMap;
use App\Api\Order\Soap\Value\StringableDateImmutable;
use App\Api\Order\Soap\Value\StringableDateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The SoapServer typemap converters for the native XSD date/number types.
 * Request elements arrive as raw markup (xsi:nil included — the extension
 * does not strip it before dispatching to from_xml) and responses receive
 * the typed values back; the converters own the lexical round trip:
 * xsd:date "Y-m-d" <-> StringableDateImmutable, xsd:dateTime "Y-m-dTH:i:s"
 * (optional fraction/offset on input) <-> StringableDateTimeImmutable,
 * xsd:double shortest round-trip decimal <-> float. The non-finite
 * xsd:double forms (INF/-INF/NaN) decode to null like xsi:nil — the
 * built-in encoders do not convert them and a number column has no value
 * for them.
 */
final class TypeMapTest extends TestCase
{
    public function testTypemapCoversTheNativeXsdDateAndNumberTypes(): void
    {
        self::assertSame([
            [
                'type_ns' => TypeMap::XSD_NS,
                'type_name' => 'date',
                'from_xml' => [TypeMap::class, 'dateFromXml'],
                'to_xml' => [TypeMap::class, 'dateToXml'],
            ],
            [
                'type_ns' => TypeMap::XSD_NS,
                'type_name' => 'dateTime',
                'from_xml' => [TypeMap::class, 'dateTimeFromXml'],
                'to_xml' => [TypeMap::class, 'dateTimeToXml'],
            ],
            [
                'type_ns' => TypeMap::XSD_NS,
                'type_name' => 'double',
                'from_xml' => [TypeMap::class, 'doubleFromXml'],
                'to_xml' => [TypeMap::class, 'doubleToXml'],
            ],
        ], TypeMap::TYPEMAP);
    }

    public function testDateDecodesToStringableDateImmutable(): void
    {
        $value = TypeMap::dateFromXml('<delivery_time_min>2024-01-31</delivery_time_min>');

        self::assertInstanceOf(StringableDateImmutable::class, $value);
        self::assertSame('2024-01-31', $value->format('Y-m-d'));
        self::assertSame('2024-01-31', (string) $value);
    }

    public function testDateTimeDecodesFractionAndOffset(): void
    {
        $value = TypeMap::dateTimeFromXml('<pay_date_execution>2024-01-31T10:20:30.500</pay_date_execution>');

        self::assertInstanceOf(StringableDateTimeImmutable::class, $value);
        self::assertSame('2024-01-31 10:20:30.500000', $value->format('Y-m-d H:i:s.u'));
        self::assertSame('2024-01-31 10:20:30', (string) $value);

        $offset = TypeMap::dateTimeFromXml('<ship_date>2024-01-31T10:20:30+02:00</ship_date>');

        self::assertInstanceOf(StringableDateTimeImmutable::class, $offset);
        self::assertSame('+02:00', $offset->format('P'));
    }

    public function testNilElementDecodesToNull(): void
    {
        self::assertNull(TypeMap::dateFromXml('<delivery_time_min xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:nil="true"/>'));
        self::assertNull(TypeMap::dateTimeFromXml('<cancel_date xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:nil="true"/>'));
        self::assertNull(TypeMap::doubleFromXml('<delivery xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:nil="true"/>'));
    }

    public function testDoubleDecodesNumericFormsAndNullsNonFiniteOnes(): void
    {
        self::assertSame(9.5, TypeMap::doubleFromXml('<delivery>9.5</delivery>'));
        self::assertSame(1000.0, TypeMap::doubleFromXml('<cur_rate>1e3</cur_rate>'));
        self::assertNull(TypeMap::doubleFromXml('<delivery>INF</delivery>'), 'INF decodes like xsi:nil.');
        self::assertNull(TypeMap::doubleFromXml('<delivery>-INF</delivery>'));
        self::assertNull(TypeMap::doubleFromXml('<delivery>NaN</delivery>'));
    }

    public function testDoubleEncodesToXsdLexicalForm(): void
    {
        self::assertSame('<double>9.5</double>', TypeMap::doubleToXml(9.5));
        self::assertSame('<double>INF</double>', TypeMap::doubleToXml(\INF));
        self::assertSame('<double>-INF</double>', TypeMap::doubleToXml(-\INF));
        self::assertSame('<double>NaN</double>', TypeMap::doubleToXml(\NAN));
    }

    public function testDateEncodesToXsdLexicalForm(): void
    {
        $xml = TypeMap::dateToXml(new \DateTimeImmutable('2024-01-31T10:20:30'));

        self::assertSame('<date>2024-01-31</date>', $xml);
    }

    public function testDateTimeEncodesToXsdLexicalForm(): void
    {
        $xml = TypeMap::dateTimeToXml(new \DateTimeImmutable('2024-01-31T10:20:30.500'));

        self::assertSame('<dateTime>2024-01-31T10:20:30</dateTime>', $xml);
    }

    public function testEncodingRejectsNonDateValues(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        TypeMap::dateToXml('2024-01-31');
    }
}
