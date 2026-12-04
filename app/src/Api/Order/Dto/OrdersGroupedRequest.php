<?php

declare(strict_types=1);

namespace App\Api\Order\Dto;

use App\Api\Order\GroupBy;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * GET /api/orders/grouped query parameters. Values arrive as raw query
 * strings and are kept as strings so that non-integer input (fractions,
 * exponents, garbage) is rejected with a validation error instead of being
 * silently coerced to an integer; the typed getters expose validated ints.
 */
#[Assert\Callback('assertMonthRequiresYear')]
final readonly class OrdersGroupedRequest
{
    public function __construct(
        #[Assert\Type('digit')]
        #[Assert\Range(min: 1)]
        public string $page = '1',
        #[Assert\Type('digit')]
        #[Assert\Range(min: 1, max: 100)]
        public string $perPage = '20',
        #[Assert\Type('digit')]
        #[Assert\Range(min: 1980, max: 2100)]
        public ?string $year = null,
        #[Assert\Type('digit')]
        #[Assert\Range(min: 1, max: 12)]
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

    public function groupBy(): GroupBy
    {
        if (null !== $this->month) {
            return GroupBy::Day;
        }

        if (null !== $this->year) {
            return GroupBy::Month;
        }

        return GroupBy::Year;
    }

    public static function assertMonthRequiresYear(mixed $object, ExecutionContextInterface $context, mixed $payload = null): void
    {
        \assert($object instanceof self);

        if (null !== $object->month && null === $object->year) {
            $context->buildViolation('Parameter "month" requires "year".')
                ->atPath('month')
                ->addViolation();
        }
    }
}
