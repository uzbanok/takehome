<?php

declare(strict_types=1);

namespace App\Api\Order\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * GET /api/orders/search query parameters. Values arrive as raw query
 * strings and are kept as strings so that non-integer input (fractions,
 * exponents, garbage) is rejected with a validation error instead of being
 * silently coerced to an integer; the typed getters expose validated ints.
 * A missing query parameter resolves to its default, so "required" inputs
 * default to values that fail validation (empty q, …).
 */
final readonly class OrdersSearchRequest
{
    public function __construct(
        #[Assert\NotBlank(message: 'Parameter "q" is required and must not be empty.')]
        #[Assert\Regex(pattern: '/\S/', message: 'Parameter "q" must contain non-whitespace characters.')]
        public string $q = '',
        #[Assert\Type('digit')]
        #[Assert\Range(min: 1, max: 100)]
        public string $limit = '20',
        #[Assert\Type('digit')]
        #[Assert\Range(min: 0)]
        public string $offset = '0',
    ) {
    }

    public function q(): string
    {
        return $this->q;
    }

    public function limit(): int
    {
        return (int) $this->limit;
    }

    public function offset(): int
    {
        return (int) $this->offset;
    }
}
