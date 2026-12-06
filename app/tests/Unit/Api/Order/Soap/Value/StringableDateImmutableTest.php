<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Order\Soap\Value;

use App\Api\Order\Soap\Value\StringableDateImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The date-only invariant: however a StringableDateImmutable is constructed, re-created
 * (createFrom*) or modified (add/sub/modify/set*), it always represents its
 * calendar date at exactly midnight — so date arithmetic carries whole days
 * only and the stored lexical form is always a bare "Y-m-d".
 */
final class StringableDateImmutableTest extends TestCase
{
    public function testIsADateTimeImmutableSubtype(): void
    {
        self::assertInstanceOf(\DateTimeImmutable::class, new StringableDateImmutable('2024-01-31'));
    }

    public function testStringCastYieldsTheDateStoredForm(): void
    {
        self::assertSame('2024-01-31', (string) new StringableDateImmutable('2024-01-31'));
        self::assertSame('2024-01-31', (string) new StringableDateImmutable('2024-01-31 15:30:45'));
    }

    public function testConstructorStripsTheTimePart(): void
    {
        $value = new StringableDateImmutable('2024-01-31 15:30:45.123456');

        self::assertSame('2024-01-31', $value->format('Y-m-d'));
        self::assertSame('00:00:00.000000', $value->format('H:i:s.u'));
    }

    public function testConstructorKeepsTheTimezone(): void
    {
        $value = new StringableDateImmutable('2024-01-31', new \DateTimeZone('+02:00'));

        self::assertSame('+02:00', $value->format('P'));
        self::assertSame('2024-01-31 00:00:00.000000', $value->format('Y-m-d H:i:s.u'));
    }

    public function testAddCarriesWholeDaysOnly(): void
    {
        $value = (new StringableDateImmutable('2024-01-31'))->add(new \DateInterval('PT25H'));

        self::assertSame('2024-02-01', $value->format('Y-m-d'));
        self::assertSame('00:00:00.000000', $value->format('H:i:s.u'));
    }

    public function testSubCarriesWholeDaysOnly(): void
    {
        // 2024-03-01T00:00 - P1DT6H = 2024-02-28T18:00, normalized back to
        // midnight of the resulting date.
        $value = (new StringableDateImmutable('2024-03-01'))->sub(new \DateInterval('P1DT6H'));

        self::assertSame('2024-02-28', $value->format('Y-m-d'));
        self::assertSame('00:00:00.000000', $value->format('H:i:s.u'));
    }

    public function testModifyReNormalizes(): void
    {
        $value = (new StringableDateImmutable('2024-01-31'))->modify('+1 day noon');

        self::assertSame('2024-02-01', $value->format('Y-m-d'));
        self::assertSame('00:00:00.000000', $value->format('H:i:s.u'));
    }

    public function testSetDateAndSetISODateStayAtMidnight(): void
    {
        self::assertSame(
            '2024-02-29 00:00:00.000000',
            (new StringableDateImmutable('2024-01-31'))->setDate(2024, 2, 29)->format('Y-m-d H:i:s.u'),
        );
        self::assertSame(
            '2024-01-01 00:00:00.000000',
            (new StringableDateImmutable('2024-01-31'))->setISODate(2024, 1, 1)->format('Y-m-d H:i:s.u'),
        );
    }

    public function testSetTimeStripsTheTimeArguments(): void
    {
        $value = (new StringableDateImmutable('2024-01-31'))->setTime(15, 30, 45, 123456);

        self::assertSame('2024-01-31 00:00:00.000000', $value->format('Y-m-d H:i:s.u'));
    }

    public function testSetTimestampStripsTheTimePart(): void
    {
        // 2024-01-31T15:00:00+00:00.
        $value = (new StringableDateImmutable('2024-01-31'))->setTimestamp(1706713200);

        self::assertSame('2024-01-31', $value->format('Y-m-d'));
        self::assertSame('00:00:00.000000', $value->format('H:i:s.u'));
    }

    public function testSetTimezoneShiftsTheDateAndStaysAtMidnight(): void
    {
        $value = (new StringableDateImmutable('2024-01-31', new \DateTimeZone('+02:00')))
            ->setTimezone(new \DateTimeZone('-05:00'));

        self::assertSame('-05:00', $value->format('P'));
        self::assertSame('2024-01-30', $value->format('Y-m-d'));
        self::assertSame('00:00:00.000000', $value->format('H:i:s.u'));
    }

    public function testCreateFromFormatStripsTheTimePart(): void
    {
        $value = StringableDateImmutable::createFromFormat('Y-m-d H:i:s', '2024-01-31 15:30:45');

        self::assertInstanceOf(StringableDateImmutable::class, $value);
        self::assertSame('2024-01-31 00:00:00.000000', $value->format('Y-m-d H:i:s.u'));
    }

    public function testCreateFromFormatReturnsFalseOnGarbage(): void
    {
        self::assertFalse(StringableDateImmutable::createFromFormat('Y-m-d', 'garbage'));
    }

    public function testCreateFromInterfaceStripsTheTimePart(): void
    {
        $value = StringableDateImmutable::createFromInterface(new \DateTimeImmutable('2024-01-31T15:30:45'));

        self::assertSame('2024-01-31 00:00:00.000000', $value->format('Y-m-d H:i:s.u'));
    }

    public function testCreateFromMutableStripsTheTimePart(): void
    {
        $value = StringableDateImmutable::createFromMutable(new \DateTime('2024-01-31 15:30:45'));

        self::assertSame('2024-01-31 00:00:00.000000', $value->format('Y-m-d H:i:s.u'));
    }
}
