<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Order\Soap\Dto;

use App\Api\Order\Soap\Dto\CreateOrderRequest;
use App\Api\Order\Soap\Value\StringableDateImmutable;
use App\Api\Order\Soap\Value\StringableDateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Validator constraints on the CreateOrder DTO: mandatory fields (NotNull —
 * the decoder leaves them uninitialized when the element is missing, which
 * the validator reads as null), integer column ranges and varchar length
 * limits, violation collection without fail-fast. Lexical garbage in typed
 * elements (letters in xsd:int, malformed date lexemes etc.) never reaches
 * the DTO: the XSD schema gate rejects the request before decoding. Numeric
 * and date properties carry no constraint — the typed properties and the
 * typemap decode guarantee their shapes (the typemap decodes the
 * non-finite xsd:double forms INF/-INF/NaN to null, covered by the
 * functional and typemap tests).
 */
final class CreateOrderRequestTest extends TestCase
{
    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        $this->validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->getValidator();
    }

    public function testOnlyMandatoryFieldsYieldNoViolations(): void
    {
        $violations = $this->validator->validate($this->mandatoryRequest());

        self::assertCount(0, $violations);
    }

    public function testAllFieldsValidYieldNoViolations(): void
    {
        $request = $this->mandatoryRequest();
        $request->user_id = 42;
        $request->number = 'A-10';
        $request->status = 2147483647;
        $request->email = 'client@example.com';
        $request->delivery = 12.5;
        $request->delivery_time_min = new StringableDateImmutable('2024-01-31');
        $request->pay_date_execution = new StringableDateTimeImmutable('2024-01-31T10:20:30');
        $request->warehouse_data = str_repeat('x', 2000);
        $request->address_equal = -128;
        $request->payment_euro = 127;

        $violations = $this->validator->validate($request);

        self::assertCount(0, $violations);
    }

    public function testMissingMandatoryFieldIsReported(): void
    {
        $request = new CreateOrderRequest();
        $request->hash = 'h';
        $request->token = 't';
        $request->pay_type = 1;
        $request->locale = 'en';

        $violations = $this->validator->validate($request);

        self::assertCount(1, $violations);
        self::assertSame('name', $violations->get(0)->getPropertyPath());
        self::assertSame('This value should not be null.', $violations->get(0)->getMessage());
    }

    public function testAllMandatoryFieldsMissingAreReportedTogether(): void
    {
        $violations = $this->validator->validate(new CreateOrderRequest());

        self::assertCount(5, $violations);
        $paths = [];
        foreach ($violations as $violation) {
            $paths[] = $violation->getPropertyPath();
        }
        sort($paths);
        self::assertSame(['hash', 'locale', 'name', 'pay_type', 'token'], $paths);
    }

    public function testIntegerRangeIsEnforced(): void
    {
        $request = $this->mandatoryRequest();
        $request->user_id = 2147483648;

        $violations = $this->validator->validate($request);

        self::assertSame('This value should be between -2147483648 and 2147483647.', (string) $violations->get(0)->getMessage());
    }

    public function testIntegerRangeBoundaries(): void
    {
        $request = $this->mandatoryRequest();
        $request->user_id = -2147483648;
        $request->status = 2147483647;
        $request->discount = -32768;
        $request->delivery_type = 32767;
        $request->address_equal = -128;
        $request->payment_euro = 127;

        self::assertCount(0, $this->validator->validate($request));
    }

    public function testIntegerRangeOverflowIsReported(): void
    {
        $request = $this->mandatoryRequest();
        $request->user_id = 2147483648;
        $request->discount = -32769;
        $request->address_equal = 128;

        $violations = $this->validator->validate($request);

        self::assertCount(3, $violations);
        self::assertSame(
            ['user_id', 'discount', 'address_equal'],
            [$violations->get(0)->getPropertyPath(), $violations->get(1)->getPropertyPath(), $violations->get(2)->getPropertyPath()],
        );
    }

    public function testNegativeIntegersAreValid(): void
    {
        $request = $this->mandatoryRequest();
        $request->user_id = -42;

        self::assertCount(0, $this->validator->validate($request));
    }

    public function testDoubleTypeRule(): void
    {
        $request = $this->mandatoryRequest();
        $request->delivery = 1.5;
        $request->cur_rate = 1.0;
        $request->weight_gross = -0.5;
        $request->delivery_price_euro = 500.0;

        self::assertCount(0, $this->validator->validate($request));
    }

    public function testStringLengthRule(): void
    {
        $request = $this->mandatoryRequest();
        $request->hash = str_repeat('a', 32);

        self::assertCount(0, $this->validator->validate($request));

        $request->hash = str_repeat('a', 33);
        $request->locale = 'de-DE-u';

        $violations = $this->validator->validate($request);

        self::assertCount(2, $violations);
        self::assertSame('This value is too long. It should have 32 characters or less.', (string) $violations->get(0)->getMessage());
        self::assertSame('This value is too long. It should have 5 characters or less.', (string) $violations->get(1)->getMessage());
    }

    public function testStringLengthCountsCharactersNotBytes(): void
    {
        $request = $this->mandatoryRequest();
        $request->locale = str_repeat('é', 5);

        self::assertCount(0, $this->validator->validate($request));

        $request->locale = str_repeat('é', 6);

        self::assertCount(1, $this->validator->validate($request));
    }

    public function testDateFieldsCarryNoConstraint(): void
    {
        $request = $this->mandatoryRequest();
        $request->delivery_time_min = new StringableDateImmutable('2024-01-31');
        $request->pay_date_execution = new StringableDateTimeImmutable('2024-01-31 10:20:30.1234567');
        $request->full_payment_date = new StringableDateImmutable('2024-02-29');

        self::assertCount(0, $this->validator->validate($request));
    }

    public function testViolationsAreCollectedWithoutFailFast(): void
    {
        $request = $this->mandatoryRequest();
        $request->user_id = 2147483648;
        $request->email = str_repeat('a', 101);
        $request->discount = -32769;

        $violations = $this->validator->validate($request);

        self::assertCount(3, $violations);
        self::assertSame(['user_id', 'email', 'discount'], array_map(
            static fn ($violation) => $violation->getPropertyPath(),
            iterator_to_array($violations),
        ));
    }

    public function testOptionalFieldsAbsentRemainAbsentInRow(): void
    {
        $request = $this->mandatoryRequest();

        $row = $request->toRow();

        self::assertSame([
            'hash' => 'h',
            'token' => 't',
            'pay_type' => '1',
            'locale' => 'en',
            'name' => 'n',
        ], $row);
    }

    public function testRowNormalizesTypedValuesToStoredLexicalForms(): void
    {
        $request = $this->mandatoryRequest();
        $request->user_id = 42;
        $request->delivery = 9.5;
        $request->pay_date_execution = new StringableDateTimeImmutable('2024-01-31T10:20:30');
        $request->ship_date = new StringableDateTimeImmutable('2024-01-31 10:20:30.500');
        $request->delivery_time_min = new StringableDateImmutable('2024-01-31');

        $row = $request->toRow();

        self::assertSame('42', $row['user_id']);
        self::assertSame('9.5', $row['delivery']);
        self::assertSame('2024-01-31 10:20:30', $row['pay_date_execution']);
        self::assertSame('2024-01-31 10:20:30', $row['ship_date']);
        self::assertSame('2024-01-31', $row['delivery_time_min']);
    }

    private function mandatoryRequest(): CreateOrderRequest
    {
        $request = new CreateOrderRequest();
        $request->hash = 'h';
        $request->token = 't';
        $request->pay_type = 1;
        $request->locale = 'en';
        $request->name = 'n';

        return $request;
    }
}
