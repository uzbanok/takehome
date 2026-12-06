<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Order\Soap\Value;

use App\Api\Order\Soap\Value\StringableDateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The stringable dateTime value: string-casting yields exactly the MySQL
 * DATETIME stored lexical form the orders table stores ("Y-m-d H:i:s") —
 * the mapping the request DTOs apply to their dateTime columns.
 */
final class StringableDateTimeImmutableTest extends TestCase
{
    public function testStringCastYieldsTheDatetimeStoredForm(): void
    {
        self::assertSame(
            '2024-01-31 10:20:30',
            (string) new StringableDateTimeImmutable('2024-01-31T10:20:30.123456+02:00'),
        );
    }

    public function testIsADateTimeImmutableSubtype(): void
    {
        self::assertInstanceOf(\DateTimeImmutable::class, new StringableDateTimeImmutable('2024-01-31 10:20:30'));
    }
}
