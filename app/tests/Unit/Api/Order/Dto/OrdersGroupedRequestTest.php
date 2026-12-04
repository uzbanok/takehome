<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Order\Dto;

use App\Api\Order\Dto\OrdersGroupedRequest;
use App\Api\Order\GroupBy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validation;

final class OrdersGroupedRequestTest extends TestCase
{
    public function testDefaultsAreApplied(): void
    {
        $request = new OrdersGroupedRequest();

        self::assertSame(1, $request->page());
        self::assertSame(20, $request->perPage());
        self::assertNull($request->year());
        self::assertNull($request->month());
        self::assertSame(GroupBy::Year, $request->groupBy());
        self::assertNoViolations($request);
    }

    public function testYearOnlyResolvesToMonthLevel(): void
    {
        $request = new OrdersGroupedRequest(year: '2026', month: null);

        self::assertSame(GroupBy::Month, $request->groupBy());
        self::assertSame(2026, $request->year());
        self::assertNoViolations($request);
    }

    public function testYearAndMonthResolveToDayLevel(): void
    {
        $request = new OrdersGroupedRequest(year: '2026', month: '3');

        self::assertSame(GroupBy::Day, $request->groupBy());
        self::assertSame(2026, $request->year());
        self::assertSame(3, $request->month());
        self::assertNoViolations($request);
    }

    #[DataProvider('boundaryValidProvider')]
    public function testBoundaryValuesAreValid(OrdersGroupedRequest $request): void
    {
        self::assertNoViolations($request);
    }

    public static function boundaryValidProvider(): \Generator
    {
        yield 'lowest page' => [new OrdersGroupedRequest(page: '1')];
        yield 'highest page, zero-padded' => [new OrdersGroupedRequest(page: '0009')];
        yield 'page beyond all data saturates to int max' => [new OrdersGroupedRequest(page: '100000000000000000001')];
        yield 'lowest perPage' => [new OrdersGroupedRequest(perPage: '1')];
        yield 'highest perPage' => [new OrdersGroupedRequest(perPage: '100')];
        yield 'lowest year' => [new OrdersGroupedRequest(year: '1980')];
        yield 'highest year' => [new OrdersGroupedRequest(year: '2100')];
        yield 'lowest month' => [new OrdersGroupedRequest(year: '2026', month: '1')];
        yield 'highest month' => [new OrdersGroupedRequest(year: '2026', month: '12')];
    }

    #[DataProvider('invalidProvider')]
    public function testInvalidRequestsAreRejected(
        OrdersGroupedRequest $request,
        string $expectedPath,
    ): void {
        $violations = $this->validate($request);

        self::assertGreaterThanOrEqual(1, $violations->count());

        $paths = [];
        foreach ($violations as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        self::assertContains($expectedPath, $paths, "Expected a violation for \"$expectedPath\".");
    }

    public static function invalidProvider(): \Generator
    {
        yield 'page zero' => [new OrdersGroupedRequest(page: '0'), 'page'];
        yield 'perPage zero' => [new OrdersGroupedRequest(perPage: '0'), 'perPage'];
        yield 'perPage above maximum' => [new OrdersGroupedRequest(perPage: '101'), 'perPage'];
        yield 'year below minimum' => [new OrdersGroupedRequest(year: '1979'), 'year'];
        yield 'year above maximum' => [new OrdersGroupedRequest(year: '2101'), 'year'];
        yield 'year four digits out of range' => [new OrdersGroupedRequest(year: '1000'), 'year'];
        yield 'month without year' => [new OrdersGroupedRequest(month: '3'), 'month'];
        yield 'month zero' => [new OrdersGroupedRequest(year: '2026', month: '0'), 'month'];
        yield 'month above maximum' => [new OrdersGroupedRequest(year: '2026', month: '13'), 'month'];

        yield 'page fraction' => [new OrdersGroupedRequest(page: '1.5'), 'page'];
        yield 'page exponent' => [new OrdersGroupedRequest(page: '1e2'), 'page'];
        yield 'page negative' => [new OrdersGroupedRequest(page: '-1'), 'page'];
        yield 'page empty' => [new OrdersGroupedRequest(page: ''), 'page'];
        yield 'page garbage' => [new OrdersGroupedRequest(page: 'abc'), 'page'];
        yield 'perPage fraction' => [new OrdersGroupedRequest(perPage: '2.5'), 'perPage'];
        yield 'perPage garbage' => [new OrdersGroupedRequest(perPage: 'abc'), 'perPage'];
        yield 'year fraction' => [new OrdersGroupedRequest(year: '20.26'), 'year'];
        yield 'year negative' => [new OrdersGroupedRequest(year: '-2026'), 'year'];
        yield 'year garbage' => [new OrdersGroupedRequest(year: 'abc'), 'year'];
        yield 'month fraction' => [new OrdersGroupedRequest(year: '2026', month: '1.5'), 'month'];
        yield 'month garbage' => [new OrdersGroupedRequest(year: '2026', month: 'abc'), 'month'];
    }

    private function validate(OrdersGroupedRequest $request): ConstraintViolationListInterface
    {
        $validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->getValidator();

        return $validator->validate($request);
    }

    private function assertNoViolations(OrdersGroupedRequest $request): void
    {
        $violations = $this->validate($request);

        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = $violation->getPropertyPath().': '.$violation->getMessage();
        }

        self::assertSame([], $messages, 'Expected no violations.');
    }
}
