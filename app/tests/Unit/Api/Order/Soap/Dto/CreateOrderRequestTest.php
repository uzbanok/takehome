<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Order\Soap\Dto;

use App\Api\Order\Soap\Dto\CreateOrderRequest;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Contract rule set for the CreateOrder operation: mandatory fields, every
 * type rule (integer ranges, decimal/numeric, string lengths, date and
 * date-time lexical formats) and violation collection without fail-fast.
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
        $request->user_id = '42';
        $request->number = 'A-10';
        $request->status = '2147483647';
        $request->email = 'client@example.com';
        $request->delivery = '12.5';
        $request->delivery_time_min = '2024-01-31';
        $request->pay_date_execution = '2024-01-31T10:20:30';
        $request->warehouse_data = str_repeat('x', 2000);
        $request->address_equal = '-128';
        $request->payment_euro = '127';

        $violations = $this->validator->validate($request);

        self::assertCount(0, $violations);
    }

    public function testMissingMandatoryFieldIsReported(): void
    {
        $request = new CreateOrderRequest();
        $request->hash = 'h';
        $request->token = 't';
        $request->pay_type = '1';
        $request->locale = 'en';

        $violations = $this->validator->validate($request);

        self::assertCount(1, $violations);
        self::assertSame('name', $violations->get(0)->getPropertyPath());
        self::assertSame('Field "name" is required.', $violations->get(0)->getMessage());
    }

    public function testNullMandatoryFieldIsReported(): void
    {
        $request = $this->mandatoryRequest();
        $request->token = null;

        $violations = $this->validator->validate($request);

        self::assertCount(1, $violations);
        self::assertSame('token', $violations->get(0)->getPropertyPath());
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

    public function testIntegerTypeRuleRejectsGarbage(): void
    {
        $request = $this->mandatoryRequest();
        $request->user_id = 'abc';

        $violations = $this->validator->validate($request);

        self::assertSame('Field "user_id" must be an integer between -2147483648 and 2147483647.', (string) $violations->get(0)->getMessage());
    }

    public function testIntegerTypeRuleRejectsDecimalsAndEmptyStrings(): void
    {
        $request = $this->mandatoryRequest();
        $request->user_id = '1.5';
        $request->status = '';

        $violations = $this->validator->validate($request);

        self::assertCount(2, $violations);
        self::assertSame(['user_id', 'status'], [$violations->get(0)->getPropertyPath(), $violations->get(1)->getPropertyPath()]);
    }

    public function testIntegerRangeBoundaries(): void
    {
        $request = $this->mandatoryRequest();
        $request->user_id = '-2147483648';
        $request->status = '2147483647';
        $request->discount = '-32768';
        $request->pay_type = '32767';
        $request->address_equal = '-128';
        $request->payment_euro = '127';

        self::assertCount(0, $this->validator->validate($request));
    }

    public function testIntegerRangeOverflowIsReported(): void
    {
        $request = $this->mandatoryRequest();
        $request->user_id = '2147483648';
        $request->discount = '-32769';
        $request->address_equal = '128';

        $violations = $this->validator->validate($request);

        self::assertCount(3, $violations);
        self::assertSame(
            ['user_id', 'discount', 'address_equal'],
            [$violations->get(0)->getPropertyPath(), $violations->get(1)->getPropertyPath(), $violations->get(2)->getPropertyPath()],
        );
    }

    public function testNegativeIntegerLexemeIsValid(): void
    {
        $request = $this->mandatoryRequest();
        $request->user_id = '-42';

        self::assertCount(0, $this->validator->validate($request));
    }

    public function testDoubleTypeRule(): void
    {
        $request = $this->mandatoryRequest();
        $request->delivery = '1.5';
        $request->cur_rate = '1';
        $request->weight_gross = '-.5';
        $request->delivery_price_euro = '.5e3';

        self::assertCount(0, $this->validator->validate($request));

        $request->delivery = 'abc';
        $request->cur_rate = '1,5';
        $request->weight_gross = '';

        $violations = $this->validator->validate($request);

        self::assertCount(3, $violations);
        self::assertSame('Field "delivery" must be a number.', (string) $violations->get(0)->getMessage());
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
        self::assertSame('Field "hash" must be a string of at most 32 characters.', (string) $violations->get(0)->getMessage());
        self::assertSame('Field "locale" must be a string of at most 5 characters.', (string) $violations->get(1)->getMessage());
    }

    public function testStringLengthCountsCharactersNotBytes(): void
    {
        $request = $this->mandatoryRequest();
        $request->locale = str_repeat('é', 5);

        self::assertCount(0, $this->validator->validate($request));

        $request->locale = str_repeat('é', 6);

        self::assertCount(1, $this->validator->validate($request));
    }

    public function testDateTypeRule(): void
    {
        $request = $this->mandatoryRequest();
        $request->delivery_time_min = '2024-01-31';
        $request->full_payment_date = '2024-02-29';

        self::assertCount(0, $this->validator->validate($request));

        $request->delivery_time_min = '2024-02-30';
        $request->full_payment_date = '2024-13-01';

        $violations = $this->validator->validate($request);

        self::assertCount(2, $violations);
        self::assertSame('Field "delivery_time_min" must be a date in YYYY-MM-DD format.', (string) $violations->get(0)->getMessage());
    }

    public function testDateTypeRuleRejectsNonDateLexemes(): void
    {
        $request = $this->mandatoryRequest();
        $request->delivery_time_min = '31.01.2024';

        $violations = $this->validator->validate($request);

        self::assertCount(1, $violations);
    }

    public function testDateTimeTypeRule(): void
    {
        $request = $this->mandatoryRequest();
        $request->pay_date_execution = '2024-01-31 10:20:30';
        $request->ship_date = '2024-01-31T10:20:30';
        $request->cancel_date = '2024-01-31T10:20:30.500';

        self::assertCount(0, $this->validator->validate($request));

        $request->pay_date_execution = '2024-01-31 24:00:00';
        $request->ship_date = '2024-01-31 10:20';
        $request->cancel_date = '2024-04-31 00:00:00';

        $violations = $this->validator->validate($request);

        self::assertCount(3, $violations);
        self::assertSame('Field "pay_date_execution" must be a date-time in YYYY-MM-DD HH:MM:SS format.', (string) $violations->get(0)->getMessage());
    }

    public function testDateTimeFractionTooLongIsRejected(): void
    {
        $request = $this->mandatoryRequest();
        $request->pay_date_execution = '2024-01-31 10:20:30.1234567';

        self::assertCount(1, $this->validator->validate($request));
    }

    public function testViolationsAreCollectedWithoutFailFast(): void
    {
        $request = $this->mandatoryRequest();
        $request->user_id = 'abc';
        $request->email = str_repeat('a', 101);
        $request->delivery_time_min = 'not-a-date';

        $violations = $this->validator->validate($request);

        self::assertCount(3, $violations);
        self::assertSame(['user_id', 'email', 'delivery_time_min'], array_map(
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

    public function testRowNormalizesDateTimeLexicalForms(): void
    {
        $request = $this->mandatoryRequest();
        $request->pay_date_execution = '2024-01-31T10:20:30';
        $request->ship_date = '2024-01-31 10:20:30.500';
        $request->delivery_time_min = '2024-01-31';

        $row = $request->toRow();

        self::assertSame('2024-01-31 10:20:30', $row['pay_date_execution']);
        self::assertSame('2024-01-31 10:20:30', $row['ship_date']);
        self::assertSame('2024-01-31', $row['delivery_time_min']);
    }

    private function mandatoryRequest(): CreateOrderRequest
    {
        $request = new CreateOrderRequest();
        $request->hash = 'h';
        $request->token = 't';
        $request->pay_type = '1';
        $request->locale = 'en';
        $request->name = 'n';

        return $request;
    }
}
