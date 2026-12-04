<?php

declare(strict_types=1);

namespace App\Api\Order\Dto;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * GET /api/orders/grouped query parameters. Values arrive as raw query
 * strings and are kept as strings so that non-integer input (fractions,
 * exponents, garbage) is rejected with a validation error instead of being
 * silently coerced to an integer; the typed getters expose validated ints.
 */
#[Assert\Callback('assertValidParameters')]
final readonly class OrdersGroupedRequest
{
    private const GROUP_BY_YEAR = 'year';
    private const GROUP_BY_MONTH = 'month';
    private const GROUP_BY_DAY = 'day';

    private const INTEGER_PATTERN = '/^\d+$/';

    public function __construct(
        #[Assert\Type('string')]
        #[Assert\Regex(pattern: self::INTEGER_PATTERN, message: 'Parameter "page" must be a positive integer.')]
        public string $page = '1',
        #[Assert\Type('string')]
        #[Assert\Regex(pattern: self::INTEGER_PATTERN, message: 'Parameter "perPage" must be a positive integer.')]
        public string $perPage = '20',
        #[Assert\Type('string')]
        #[Assert\Regex(pattern: self::INTEGER_PATTERN, message: 'Parameter "year" must be a positive integer.')]
        public ?string $year = null,
        #[Assert\Type('string')]
        #[Assert\Regex(pattern: self::INTEGER_PATTERN, message: 'Parameter "month" must be a positive integer.')]
        public ?string $month = null,
    ) {
    }

    public function page(): int
    {
        return (int) $this->page;
    }

    public function perPage(): int
    {
        return (int) $this->perPage;
    }

    public function year(): ?int
    {
        return null !== $this->year ? (int) $this->year : null;
    }

    public function month(): ?int
    {
        return null !== $this->month ? (int) $this->month : null;
    }

    public function groupBy(): string
    {
        if (null !== $this->month) {
            return self::GROUP_BY_DAY;
        }

        if (null !== $this->year) {
            return self::GROUP_BY_MONTH;
        }

        return self::GROUP_BY_YEAR;
    }

    public static function assertValidParameters(mixed $object, ExecutionContextInterface $context, mixed $payload = null): void
    {
        \assert($object instanceof self);

        if ($object->outOfRange($object->page, 1)) {
            $context->buildViolation('Parameter "page" must be a positive integer.')
                ->atPath('page')
                ->addViolation();
        }

        if ($object->outOfRange($object->perPage, 1, 100)) {
            $context->buildViolation('Parameter "perPage" must be between 1 and 100.')
                ->atPath('perPage')
                ->addViolation();
        }

        if (null !== $object->year && $object->outOfRange($object->year, 1000, 9999)) {
            $context->buildViolation('Parameter "year" must be a 4-digit year.')
                ->atPath('year')
                ->addViolation();
        }

        if (null !== $object->month) {
            if ($object->outOfRange($object->month, 1, 12)) {
                $context->buildViolation('Parameter "month" must be between 1 and 12.')
                    ->atPath('month')
                    ->addViolation();
            }

            if (null === $object->year) {
                $context->buildViolation('Parameter "month" requires "year".')
                    ->atPath('month')
                    ->addViolation();
            }
        }
    }

    private function outOfRange(string $value, int $min, ?int $max = null): bool
    {
        $number = (int) $value;

        return $number < $min || (null !== $max && $number > $max);
    }
}
