<?php

declare(strict_types=1);

namespace App\Api\Order\Dto;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[Assert\Callback('assertMonthRequiresYear')]
final readonly class OrdersGroupedRequest
{
    private const GROUP_BY_YEAR = 'year';
    private const GROUP_BY_MONTH = 'month';
    private const GROUP_BY_DAY = 'day';

    public function __construct(
        #[Assert\Type('int')]
        #[Assert\GreaterThanOrEqual(1)]
        public int $page = 1,
        #[Assert\Type('int')]
        #[Assert\Range(min: 1, max: 100)]
        public int $perPage = 20,
        #[Assert\Type('int')]
        #[Assert\Range(min: 1000, max: 9999)]
        public ?int $year = null,
        #[Assert\Type('int')]
        #[Assert\Range(min: 1, max: 12)]
        public ?int $month = null,
    ) {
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
