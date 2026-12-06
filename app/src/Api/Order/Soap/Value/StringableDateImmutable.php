<?php

declare(strict_types=1);

namespace App\Api\Order\Soap\Value;

/**
 * Date-only value for the contract's DATE columns, decoded from xsd:date by
 * the SoapServer typemap. The subtype carries its own stored lexical form:
 * string-casting a StringableDateImmutable yields the MySQL "Y-m-d" form,
 * while its parent class yields the DATETIME "Y-m-d H:i:s" form.
 *
 * The time part is not part of the value: the constructor parses the input
 * and keeps only its calendar date, and every factory (createFrom*) and
 * modifier (add/sub/modify/set*) re-normalizes its result the same way, so
 * a StringableDateImmutable is always exactly midnight and date arithmetic
 * carries whole days only (adding PT25H lands on the next midnight, not
 * 01:00).
 */
final class StringableDateImmutable extends StringableDateTimeImmutable
{
    public function __toString(): string
    {
        return $this->format('Y-m-d');
    }

    public function __construct(string $datetime = 'now', ?\DateTimeZone $timezone = null)
    {
        // The parent constructor cannot re-run (immutable, no post-rewrite),
        // so parse with a plain \DateTimeImmutable first and re-enter the
        // parent with the stripped "Y-m-d" form (timezone preserved).
        $parsed = new \DateTimeImmutable($datetime, $timezone);
        parent::__construct($parsed->format('Y-m-d'), $parsed->getTimezone());
    }

    public static function createFromMutable(\DateTime $object): static
    {
        return self::fromValue($object);
    }

    public static function createFromInterface(\DateTimeInterface $object): static
    {
        return self::fromValue($object);
    }

    public static function createFromFormat(string $format, string $datetime, ?\DateTimeZone $timezone = null): static|false
    {
        $value = parent::createFromFormat($format, $datetime, $timezone);

        return false === $value ? false : self::fromValue($value);
    }

    public function add(\DateInterval $interval): static
    {
        return self::fromValue(parent::add($interval));
    }

    public function sub(\DateInterval $interval): static
    {
        return self::fromValue(parent::sub($interval));
    }

    public function modify(string $modifier): static
    {
        return self::fromValue(parent::modify($modifier));
    }

    public function setDate(int $year, int $month, int $day): static
    {
        return self::fromValue(parent::setDate($year, $month, $day));
    }

    public function setISODate(int $year, int $week, int $dayOfWeek = 1): static
    {
        return self::fromValue(parent::setISODate($year, $week, $dayOfWeek));
    }

    /**
     * The time arguments are accepted for API compatibility and stripped: a
     * date value has no time to set.
     */
    public function setTime(int $hour, int $minute, int $second = 0, int $microsecond = 0): static
    {
        return self::fromValue(parent::setTime($hour, $minute, $second, $microsecond));
    }

    public function setTimestamp(int $timestamp): static
    {
        return self::fromValue(parent::setTimestamp($timestamp));
    }

    public function setTimezone(\DateTimeZone $timezone): static
    {
        return self::fromValue(parent::setTimezone($timezone));
    }

    /**
     * The calendar date of $value, at midnight in $value's timezone.
     */
    private static function fromValue(\DateTimeInterface $value): self
    {
        return new self($value->format('Y-m-d'), $value->getTimezone());
    }
}
