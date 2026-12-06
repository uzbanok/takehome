<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Order\Soap\Dto;

use App\Api\Order\Soap\Dto\UpdateOrderRequest;
use App\Api\Order\Soap\Value\StringableDateImmutable;
use App\Api\Order\Soap\Value\StringableDateTimeImmutable;
use App\Tests\Fixtures\OrdersTestSchema;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Validator constraints on the UpdateOrder DTO: NotNull on every non-
 * nullable column (an uninitialized property reads as null — a skipped
 * element is impossible for a schema-valid request, the XSD gate requires
 * every element), integer column ranges and varchar length limits. An
 * explicit xsi:nil decodes to null, allowed for nullable columns only
 * (non-nillable XSD elements never reach the DTO, and null cannot be
 * assigned to non-nullable typed properties — the constraint covers direct
 * handler calls instead). Lexical garbage in typed elements never reaches
 * the DTO: the schema gate rejects the request before decoding, and the
 * typemap decodes valid date elements to StringableDateImmutable (covered by the
 * functional tests).
 */
final class UpdateOrderRequestTest extends TestCase
{
    /**
     * The NOT NULL columns in DTO declaration order (id first, then the
     * contract columns): an empty request reports exactly these.
     *
     * @var list<string>
     */
    private const NOT_NULL_COLUMNS = [
        'id',
        'hash',
        'token',
        'status',
        'vat_type',
        'delivery_type',
        'pay_type',
        'locale',
        'currency',
        'measure',
        'name',
        'step',
    ];

    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        $this->validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->getValidator();
    }

    public function testFullRequestYieldsNoViolations(): void
    {
        self::assertCount(0, $this->validator->validate($this->fullRequest()));
    }

    public function testEmptyRequestReportsEveryNotNullColumn(): void
    {
        $violations = $this->validator->validate(new UpdateOrderRequest());

        self::assertCount(\count(self::NOT_NULL_COLUMNS), $violations);
        self::assertSame(self::NOT_NULL_COLUMNS, array_map(
            static fn ($violation) => $violation->getPropertyPath(),
            iterator_to_array($violations),
        ));
    }

    /**
     * A skipped nullable column reads as null (the validator cannot tell an
     * uninitialized property from an explicit xsi:nil): the schema gate
     * rejects skipped elements before decoding, the DTO tolerates null.
     */
    public function testSkippedNullableColumnIsNotReported(): void
    {
        $request = $this->fullRequest();
        unset($request->number);

        self::assertCount(0, $this->validator->validate($request));
    }

    public function testSkippedMandatoryFieldIsReported(): void
    {
        $request = $this->fullRequest();
        unset($request->locale);

        $violations = $this->validator->validate($request);

        self::assertCount(1, $violations);
        self::assertSame('locale', $violations->get(0)->getPropertyPath());
        self::assertSame('This value should not be null.', $violations->get(0)->getMessage());
    }

    public function testIdOutsideIntRangeIsReported(): void
    {
        $request = $this->fullRequest(['id' => 2147483648]);

        $violations = $this->validator->validate($request);

        self::assertCount(1, $violations);
        self::assertSame('id', $violations->get(0)->getPropertyPath());
        self::assertSame('This value should be between -2147483648 and 2147483647.', (string) $violations->get(0)->getMessage());
    }

    public function testChangedValuesYieldNoViolations(): void
    {
        $request = $this->fullRequest([
            'email' => 'new@example.com',
            'status' => 3,
            'delivery_time_min' => new StringableDateImmutable('2024-02-29'),
            'ship_date' => new StringableDateTimeImmutable('2024-03-01T08:00:00'),
            'delivery' => 9.99,
        ]);

        self::assertCount(0, $this->validator->validate($request));
    }

    public function testBadValuesAreReportedTogether(): void
    {
        $request = $this->fullRequest([
            'status' => 2147483648,
            'email' => str_repeat('a', 101),
            'hash' => str_repeat('a', 33),
        ]);

        $violations = $this->validator->validate($request);

        self::assertCount(3, $violations);
        self::assertSame(['hash', 'status', 'email'], array_map(
            static fn ($violation) => $violation->getPropertyPath(),
            iterator_to_array($violations),
        ));
    }

    public function testExplicitNullOnNullableColumnIsAllowed(): void
    {
        $request = $this->fullRequest(['email' => null, 'delivery_time_min' => null]);

        self::assertCount(0, $this->validator->validate($request));
    }

    /**
     * Nullable-typed properties bound to NOT NULL columns; xsi:nil on
     * non-nillable XSD elements never reaches the DTO (the schema gate
     * rejects it) and a null cannot be assigned to non-nullable typed
     * properties.
     */
    public function testExplicitNullOnNotNullColumnIsRejected(): void
    {
        $request = $this->fullRequest(['status' => null, 'vat_type' => null, 'currency' => null]);

        $violations = $this->validator->validate($request);

        self::assertCount(3, $violations);
        self::assertSame('This value should not be null.', (string) $violations->get(0)->getMessage());
        self::assertSame(['status', 'vat_type', 'currency'], array_map(
            static fn ($violation) => $violation->getPropertyPath(),
            iterator_to_array($violations),
        ));
    }

    public function testPatchContainsEveryContractColumn(): void
    {
        $patch = $this->fullRequest()->toPatch();

        self::assertSame(['id', ...array_keys(OrdersTestSchema::fullRow())], array_keys($patch));
        self::assertSame('42', $patch['id'], 'id travels with the patch; the repository strips it.');
        self::assertSame('a1', $patch['hash']);
        self::assertSame('42', $patch['user_id']);
        self::assertSame('2', $patch['status']);
        self::assertSame('Order 1', $patch['name']);
    }

    public function testPatchKeepsExplicitNullsForNullableColumns(): void
    {
        $patch = $this->fullRequest(['email' => null, 'delivery_time_min' => null])->toPatch();

        self::assertNull($patch['email']);
        self::assertNull($patch['delivery_time_min']);
        self::assertSame('A-10', $patch['number']);
    }

    public function testPatchNormalizesTypedValuesToStoredLexicalForms(): void
    {
        $patch = $this->fullRequest([
            'discount' => -10,
            'delivery' => 1.5,
            'ship_date' => new StringableDateTimeImmutable('2024-03-01T08:00:00'),
            'cancel_date' => new StringableDateTimeImmutable('2024-03-01 08:00:00.250'),
        ])->toPatch();

        self::assertSame('-10', $patch['discount']);
        self::assertSame('1.5', $patch['delivery']);
        self::assertSame('2024-03-01 08:00:00', $patch['ship_date']);
        self::assertSame('2024-03-01 08:00:00', $patch['cancel_date']);
    }

    public function testIdAccessorReturnsInteger(): void
    {
        self::assertSame(42, $this->fullRequest()->id());
    }

    /**
     * A complete, valid update request: id + every contract field, cast to
     * the PHP type the WSDL decoder produces — read from the DTO property
     * types themselves.
     *
     * @param array<string, mixed> $overrides
     */
    private function fullRequest(array $overrides = []): UpdateOrderRequest
    {
        $request = new UpdateOrderRequest();
        $request->id = 42;

        foreach (OrdersTestSchema::fullRow() as $field => $value) {
            $type = (new \ReflectionProperty(UpdateOrderRequest::class, $field))->getType();
            \assert($type instanceof \ReflectionNamedType);

            $request->{$field} = match ($type->getName()) {
                'int' => (int) $value,
                'float' => (float) $value,
                StringableDateImmutable::class => new StringableDateImmutable((string) $value),
                StringableDateTimeImmutable::class => new StringableDateTimeImmutable((string) $value),
                default => (string) $value,
            };
        }

        foreach ($overrides as $field => $value) {
            $request->{$field} = $value;
        }

        return $request;
    }
}
