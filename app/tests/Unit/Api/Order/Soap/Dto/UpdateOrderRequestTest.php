<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Order\Soap\Dto;

use App\Api\Order\Soap\Dto\UpdateOrderRequest;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Contract rule set for the UpdateOrder operation plus the patch semantics
 * driven by property presence: omitted fields stay uninitialized and are
 * neither validated nor patched; an explicit nil decodes to null and is only
 * allowed for nullable columns.
 */
final class UpdateOrderRequestTest extends TestCase
{
    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        $this->validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->getValidator();
    }

    public function testProvidedIdOnlyYieldsNoViolations(): void
    {
        $request = new UpdateOrderRequest();
        $request->id = '42';

        self::assertCount(0, $this->validator->validate($request));
    }

    public function testMissingIdIsReported(): void
    {
        $violations = $this->validator->validate(new UpdateOrderRequest());

        self::assertCount(1, $violations);
        self::assertSame('id', $violations->get(0)->getPropertyPath());
    }

    public function testNullIdIsReported(): void
    {
        $request = new UpdateOrderRequest();
        $request->id = null;

        $violations = $this->validator->validate($request);

        self::assertCount(1, $violations);
        self::assertSame('id', $violations->get(0)->getPropertyPath());
    }

    public function testGarbageIdIsReported(): void
    {
        $request = new UpdateOrderRequest();
        $request->id = 'abc';

        $violations = $this->validator->validate($request);

        self::assertCount(1, $violations);
        self::assertSame('id', $violations->get(0)->getPropertyPath());
    }

    public function testIdOutsideIntRangeIsReported(): void
    {
        $request = new UpdateOrderRequest();
        $request->id = '2147483648';

        $violations = $this->validator->validate($request);

        self::assertCount(1, $violations);
        self::assertSame('id', $violations->get(0)->getPropertyPath());
    }

    public function testProvidedValidPatchYieldsNoViolations(): void
    {
        $request = new UpdateOrderRequest();
        $request->id = '42';
        $request->email = 'new@example.com';
        $request->status = '2';
        $request->delivery_time_min = '2024-02-29';
        $request->ship_date = '2024-03-01T08:00:00';
        $request->delivery = '9.99';

        self::assertCount(0, $this->validator->validate($request));
    }

    public function testProvidedBadPatchValuesAreReported(): void
    {
        $request = new UpdateOrderRequest();
        $request->id = '42';
        $request->status = 'abc';
        $request->email = str_repeat('a', 101);
        $request->ship_date = '2024-03-01 08:00';

        $violations = $this->validator->validate($request);

        self::assertCount(3, $violations);
        self::assertSame(['status', 'email', 'ship_date'], array_map(
            static fn ($violation) => $violation->getPropertyPath(),
            iterator_to_array($violations),
        ));
    }

    public function testExplicitNullOnNullableColumnIsAllowed(): void
    {
        $request = new UpdateOrderRequest();
        $request->id = '42';
        $request->email = null;
        $request->delivery_time_min = null;

        self::assertCount(0, $this->validator->validate($request));
    }

    public function testExplicitNullOnNotNullColumnIsRejected(): void
    {
        $request = new UpdateOrderRequest();
        $request->id = '42';
        $request->status = null;
        $request->currency = null;
        $request->name = null;

        $violations = $this->validator->validate($request);

        self::assertCount(3, $violations);
        self::assertSame('Field "status" cannot be null.', (string) $violations->get(0)->getMessage());
        self::assertSame('Field "currency" cannot be null.', (string) $violations->get(1)->getMessage());
        self::assertSame('Field "name" cannot be null.', (string) $violations->get(2)->getMessage());
    }

    public function testPresenceDistinguishesOmittedFromExplicitNull(): void
    {
        $request = new UpdateOrderRequest();
        $request->id = '42';
        $request->email = null;

        self::assertTrue($request->isProvided('id'));
        self::assertTrue($request->isProvided('email'));
        self::assertFalse($request->isProvided('status'));
        self::assertFalse($request->isProvided('name'));
    }

    public function testPatchContainsOnlyProvidedFields(): void
    {
        $request = new UpdateOrderRequest();
        $request->id = '42';
        $request->email = 'new@example.com';
        $request->status = '2';

        $patch = $request->toPatch();

        self::assertSame(['status' => '2', 'email' => 'new@example.com'], $patch);
    }

    public function testPatchKeepsExplicitNullsForNullableColumns(): void
    {
        $request = new UpdateOrderRequest();
        $request->id = '42';
        $request->email = null;
        $request->status = '3';

        $patch = $request->toPatch();

        self::assertSame(['status' => '3', 'email' => null], $patch);
    }

    public function testPatchNormalizesDateTimeLexicalForms(): void
    {
        $request = new UpdateOrderRequest();
        $request->id = '42';
        $request->ship_date = '2024-03-01T08:00:00';
        $request->cancel_date = '2024-03-01 08:00:00.250';

        $patch = $request->toPatch();

        self::assertSame('2024-03-01 08:00:00', $patch['ship_date']);
        self::assertSame('2024-03-01 08:00:00', $patch['cancel_date']);
    }

    public function testIdAccessorCastsToInteger(): void
    {
        $request = new UpdateOrderRequest();
        $request->id = '42';

        self::assertSame(42, $request->id());
    }
}
